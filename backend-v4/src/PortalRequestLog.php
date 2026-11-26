<?php
declare(strict_types=1);
namespace Keeper;

/** Registro de pedidos con la llave del Portal (punto 3 del pedido de Koichi, 2026-11-26): uno por fila, entregado o negado con su motivo. */
final class PortalRequestLog
{
    /** Dentro de la transaccion del que llama. */
    public static function insert(Database $db, array $key, ?PortalSubject $s, Request $r, ?string $target, int $status, ?ApiError $e): void
    {
        $account = $r->header(PortalSignature::ACCOUNT);
        $db->run('INSERT INTO portal_requests (tenant_id,id,key_id,at,subject_kind,subject_id,portal_account,operation,target_user_id,outcome,reason,http_status,request_id) VALUES (?,?,?,UTC_TIMESTAMP(6),?,?,?,?,?,?,?,?,?)',
            [$key['tenant_id'], Util::bin(Util::uuid()), $key['id'], $s?->kind, $s?->id, PortalKeyGate::validAccount($account) ? $account : null,
             substr((string) ($r->operation['operationId'] ?? ''), 0, 64), $target, $e === null ? 'delivered' : 'denied', $e === null ? null : substr($e->detail ?? $e->errorCode, 0, 64), $status, Util::bin($r->requestId)]);
    }

    /** En su propia transaccion, despues del pedido. Nunca tapa la respuesta ni el error. */
    public static function write(Database $db, array $key, ?PortalSubject $s, Request $r, ?string $target, int $status, ?ApiError $e): void
    {
        try { $db->transaction(fn () => self::insert($db, $key, $s, $r, $target, $status, $e)); }
        catch (\Throwable $x) { error_log('keeper portal_request_log_failed=' . get_class($x)); }
    }
}
