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
}
