<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Pedidos con la llave del Portal (servidor a servidor, 2026-11-26). Firma y numero de un solo uso primero (PortalKeys);
 * despues quien pide (PortalSubject) y la operacion del panel con ese alcance; siempre una fila en portal_requests.
 */
final class PortalKeyGate
{
    public function __construct(private Database $db, private RateLimiter $limiter) {}

    public static function usesKey(Request $r): bool { return str_starts_with($r->header('authorization'), 'Bearer ' . PortalKeys::TOKEN_PREFIX); }

    public static function validAccount(string $account): bool { return (bool) preg_match('/^(keeper|portal):[A-Za-z0-9_-]{1,64}$/D', $account); }

    /** Cuenta del Portal que hizo el pedido (keeper:<id> o portal:<id>): solo para el registro, pero obligatoria. */
    public function account(Request $r): string
    {
        $account = $r->header(PortalSignature::ACCOUNT);
        if (!self::validAccount($account)) { throw new ApiError(422, 'validation_failed', [], 'portal_account_invalid'); }
        return $account;
    }

    /**
     * Pedido de datos con la llave. $run recibe el autenticador para Application::admin (misma operacion del panel).
     * Firma y numero en su propia transaccion (quedan gastados aunque el pedido falle); siempre una fila en el registro.
     */
    public function keyed(Request $r, callable $run): array
    {
        try { $key = $this->db->transaction(fn () => (new PortalKeys($this->db))->authenticate($r)); }
        catch (ApiError $e) { error_log('keeper portal_key_rejected reason=' . (PortalSignature::$lastReason ?? $e->errorCode)); throw $e; }
        $subject = null; $target = null;
        try {
            $this->account($r);
            [$subject, $target] = $this->db->transaction(fn (): array => [PortalSubject::resolve($this->db, $key, $r), PortalSubject::target($this->db, $key['tenant_id'], $r)]);
            $response = $run(fn (): array => $this->context($r, $key, $subject, $target));
            PortalRequestLog::write($this->db, $key, $subject, $r, $target, (int) ($response['status'] ?? 200), null);
            return $response;
        } catch (ApiError $e) {
            PortalRequestLog::write($this->db, $key, $subject, $r, $target, $e->status, $e);
            throw $e;
        }
    }

    /** Contexto de la operacion: empresa de la llave, actor 'integration', alcance de quien pide. */
    private function context(Request $r, array $key, ?PortalSubject $subject, ?string $target): array
    {
        $tenant = $key['tenant_id'];
        $routeTenant = str_starts_with($r->route, '/tenants/{id}') ? Util::bin($r->resourceId) : null;
        $headerTenant = $r->header('x-tenant-id') !== '' ? Util::bin($r->header('x-tenant-id')) : null;
        if (($routeTenant ?? $tenant) !== $tenant || ($headerTenant ?? $tenant) !== $tenant) { throw new ApiError(404, 'resource_not_found'); }
        if ($subject === null) { throw new ApiError(403, 'permission_denied', [], 'subject_required'); }
        $subject->check($this->db, $r, $target);
        // Limite por llave + quien pide (decision 2026-11-26): 120/min, rafaga 30, como el de una cuenta; el de la empresa no cambia.
        $this->limiter->take([['portal-key', bin2hex($tenant . $key['id'] . $subject->kind . $subject->id), Config::number('PORTAL_KEY_RATE', 120), Config::number('PORTAL_KEY_BURST', 30)],
            ['tenant', 'admin:' . bin2hex($tenant), Config::number('ADMIN_TENANT_RATE', 600), Config::number('ADMIN_TENANT_BURST', 100)]]);
        $t = $this->db->one('SELECT * FROM tenants WHERE tenant_id=?' . ($r->method === 'GET' ? '' : ' FOR UPDATE'), [$tenant]);
        if (!$t || $t['deleted_at'] !== null) { throw new ApiError(404, 'resource_not_found'); }
        if ($t['archived_at'] !== null && $r->method !== 'GET') { throw new ApiError(409, 'invalid_transition', [], 'tenant_archived'); }
        // admin_id = id de la llave: algunas rutas arman cursores con el; no hay cuenta del panel detras.
        return ['tenant_id' => $tenant, 'admin_tenant_id' => $tenant, 'admin_id' => $key['id'], 'user_id' => $subject->kind === 'person' ? $subject->id : null, 'group_id' => null,
            'platform' => false, 'actor_type' => 'integration', 'integration_id' => $key['id'], 'principal_id' => $key['principal_id'], 'timezone' => $t['timezone'],
            'auth_revision' => (int) $t['auth_version'], 'session_id' => null, 'reauthenticated_at' => null, 'channel' => 'portal', 'portal_subject' => $subject];
    }

    /** GET /portal/v1/firms: id de Keeper, nombre y numero de One de cada firma. Sin nombre de quien pide. */
    public function firms(Request $r): array
    {
        try { $key = (new PortalKeys($this->db))->authenticate($r); }
        catch (ApiError $e) { error_log('keeper portal_key_rejected reason=' . (PortalSignature::$lastReason ?? $e->errorCode)); throw $e; }
        $this->account($r);
        if ($r->header(PortalSignature::SUBJECT) !== '') { throw new ApiError(422, 'validation_failed', [], 'subject_not_allowed'); }
        $this->limiter->take([['portal-key', bin2hex($key['tenant_id'] . $key['id']), Config::number('PORTAL_KEY_RATE', 120), Config::number('PORTAL_KEY_BURST', 30)]]);
        $rows = $this->db->run("SELECT id,name FROM org_units WHERE tenant_id=? AND kind='firm' AND deleted_at IS NULL ORDER BY name,id", [$key['tenant_id']])->fetchAll();
        $data = array_map(fn (array $o): array => ['id' => Util::id($o['id']), 'name' => $o['name'], 'external_id' => DataSources::externalId($this->db, $key['tenant_id'], 'firmas', 'org_unit', $o['id'])], $rows);
        PortalRequestLog::insert($this->db, $key, null, $r, null, 200, null);
        return AdminApi::response(['data' => $data], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * GET /portal/v1/people/by-one (pedido del Portal 2026-11-30): id de Keeper, area y si esta activa, por el numero de One
     * (entity_links de la fuente duena de 'personas'). Sin nombre de quien pide, como /firms. Encontrada o no, queda en el
     * registro; el 404 se escribe despues del rollback de la peticion (Application::afterRollback).
     */
    public function lookup(Request $r): array
    {
        try { $key = (new PortalKeys($this->db))->authenticate($r); }
        catch (ApiError $e) { error_log('keeper portal_key_rejected reason=' . (PortalSignature::$lastReason ?? $e->errorCode)); throw $e; }
        $this->account($r);
        if ($r->header(PortalSignature::SUBJECT) !== '') { throw new ApiError(422, 'validation_failed', [], 'subject_not_allowed'); }
        $this->limiter->take([['portal-key', bin2hex($key['tenant_id'] . $key['id']), Config::number('PORTAL_KEY_RATE', 120), Config::number('PORTAL_KEY_BURST', 30)]]);
        $row = $this->db->one("SELECT u.id,u.status,a.id area_id,a.name area_name,a.placeholder FROM entity_links l
            JOIN data_domain_owners o ON o.tenant_id=l.tenant_id AND o.domain='personas' AND o.source_id=l.source_id
            JOIN users u ON u.tenant_id=l.tenant_id AND u.id=l.entity_id
            JOIN org_units a ON a.tenant_id=u.tenant_id AND a.id=u.area_id
            WHERE l.tenant_id=? AND l.entity_type='user' AND l.external_id=?", [$key['tenant_id'], $_GET['one_id']]);
        if (!$row) {
            $e = new ApiError(404, 'resource_not_found');
            $e->afterRollback = fn () => PortalRequestLog::insert($this->db, $key, null, $r, null, 404, $e);
            throw $e;
        }
        PortalRequestLog::insert($this->db, $key, null, $r, $row['id'], 200, null);
        return AdminApi::response(['id' => Util::id($row['id']), 'area' => $row['placeholder'] ? null : ['id' => Util::id($row['area_id']), 'name' => $row['area_name']],
            'active' => $row['status'] === 'active'], 200, ['Cache-Control' => 'no-store']);
    }
}
