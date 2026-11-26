<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Llave del Portal (servidor a servidor, decision de Koichi 2026-11-26). Una integracion de tipo 'portal' por llave, con
 * su principal 'integration' para la auditoria. El Portal manda el token (Bearer pk1.<token>) y firma cada pedido con el
 * secreto (PortalSignature). Keeper guarda el hash del token y el secreto cifrado. Se crean, listan y revocan solo desde
 * config/portal-key.php, en el servidor.
 */
final class PortalKeys
{
    public const TOKEN_PREFIX = 'pk1.';
    /** Vigencia de una llave en dias. Limite puesto por el plan 2026-11-26: se rota creando otra antes de que venza. */
    public const DAYS = 365;
    private const AAD = 'keeper.portal_key';

    public function __construct(private Database $db) {}

    /** Token y secreto salen solo aqui, una vez. */
    public function create(string $tenant, string $name): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) { throw new \InvalidArgumentException('name 1..120'); }
        if (!$this->db->one("SELECT tenant_id FROM tenants WHERE tenant_id=? AND status='active' AND deleted_at IS NULL", [$tenant])) { throw new \InvalidArgumentException('tenant_not_found'); }
        $id = Util::bin(Util::uuid()); $token = Util::b64(random_bytes(32)); $secret = random_bytes(32);
        return $this->db->transaction(function () use ($tenant, $name, $id, $token, $secret): array {
            $this->db->run("INSERT INTO integrations (tenant_id,id,name,auth_type,created_at,expires_at) VALUES (?,?,?,'portal',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL ? DAY)", [$tenant, $id, $name, self::DAYS]);
            $this->db->run("INSERT INTO principals (tenant_id,id,kind,integration_id) VALUES (?,?,'integration',?)", [$tenant, Util::bin(Util::uuid()), $id]);
            $this->db->run('INSERT INTO portal_keys (tenant_id,id,token_hash,secret_ciphertext,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6))', [$tenant, $id, hash('sha256', $token, true), self::seal($secret)]);
            $expires = $this->db->one('SELECT expires_at FROM integrations WHERE tenant_id=? AND id=?', [$tenant, $id])['expires_at'];
            return ['id' => Util::id($id), 'token' => self::TOKEN_PREFIX . $token, 'secret' => Util::b64($secret), 'expires_at' => Util::time($expires)];
        });
    }

    /** Llaves de la empresa, sin token ni secreto. */
    public function list(string $tenant): array
    {
        $time = static fn (?string $v): ?string => $v === null ? null : Util::time($v);
        return array_map(static fn (array $k): array => ['id' => Util::id($k['id']), 'name' => $k['name'], 'created_at' => $time($k['created_at']), 'expires_at' => $time($k['expires_at']),
            'last_used_at' => $time($k['last_used_at']), 'revoked_at' => $time($k['revoked_at'])],
            $this->db->run('SELECT k.id,i.name,k.created_at,i.expires_at,k.last_used_at,k.revoked_at FROM portal_keys k JOIN integrations i ON i.tenant_id=k.tenant_id AND i.id=k.id WHERE k.tenant_id=? ORDER BY k.created_at DESC,k.id', [$tenant])->fetchAll());
    }

    /** true si habia una llave activa con ese id. */
    public function revoke(string $tenant, string $id): bool
    {
        return $this->db->transaction(function () use ($tenant, $id): bool {
            $n = $this->db->run('UPDATE portal_keys SET revoked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=? AND revoked_at IS NULL', [$tenant, $id])->rowCount();
            if ($n === 1) { $this->db->run("UPDATE integrations SET active=FALSE,revoked_at=COALESCE(revoked_at,UTC_TIMESTAMP(6)),auth_version=auth_version+1 WHERE tenant_id=? AND id=? AND auth_type='portal'", [$tenant, $id]); }
            return $n === 1;
        });
    }

    /**
     * Pedido firmado con una llave vigente: su fila (empresa, principal, zona). Gasta el numero de un solo uso; el que lo
     * llama lo hace en su propia transaccion para que quede gastado aunque el pedido falle. Una vez por minuto y llave:
     * last_used_at, numeros vencidos y registro de mas de 90 dias (decision 2026-11-26), 1.000 filas como maximo.
     */
    public function authenticate(Request $r): array
    {
        PortalSignature::$lastReason = null;
        if (!preg_match('~^Bearer pk1\.([A-Za-z0-9_-]{43})$~D', $r->header('authorization'), $m)) { throw new ApiError(401, 'session_expired'); }
        $p = PortalSignature::params($r);
        $k = $this->db->one("SELECT k.tenant_id,k.id,k.secret_ciphertext,(k.last_used_at IS NULL OR k.last_used_at<UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE) touch_due,i.name,p.id principal_id,t.timezone
            FROM portal_keys k JOIN integrations i ON i.tenant_id=k.tenant_id AND i.id=k.id AND i.auth_type='portal'
            JOIN principals p ON p.tenant_id=k.tenant_id AND p.integration_id=k.id AND p.kind='integration'
            JOIN tenants t ON t.tenant_id=k.tenant_id
            WHERE k.token_hash=? AND k.revoked_at IS NULL AND i.active=TRUE AND i.expires_at>UTC_TIMESTAMP(6) AND t.status='active' AND t.deleted_at IS NULL", [hash('sha256', $m[1], true)]);
        if (!$k || !hash_equals(Util::id($k['id']), $p['keyid'])) { PortalSignature::$lastReason = 'unknown_key'; throw new ApiError(401, 'invalid_signature'); }
        PortalSignature::verify($r, $p, self::open($k['secret_ciphertext']));
        try {
            $this->db->run('INSERT INTO portal_key_nonces (tenant_id,key_id,nonce_hash,expires_at) VALUES (?,?,?,UTC_TIMESTAMP(6)+INTERVAL 120 SECOND)', [$k['tenant_id'], $k['id'], hash('sha256', $p['nonce'], true)]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) { PortalSignature::$lastReason = 'replayed'; throw new ApiError(401, 'replayed_proof'); }
            throw $e;
        }
        if ($k['touch_due']) {
            $this->db->run('UPDATE portal_keys SET last_used_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$k['tenant_id'], $k['id']]);
            $this->db->run('DELETE FROM portal_key_nonces WHERE tenant_id=? AND key_id=? AND expires_at<UTC_TIMESTAMP(6) LIMIT 1000', [$k['tenant_id'], $k['id']]);
            $this->db->run('DELETE FROM portal_requests WHERE tenant_id=? AND at<UTC_TIMESTAMP(6)-INTERVAL 90 DAY LIMIT 1000', [$k['tenant_id']]);
        }
        unset($k['secret_ciphertext'], $k['touch_due']);
        return $k;
    }

    public static function seal(string $secret): string
    {
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', Config::key(), OPENSSL_RAW_DATA, $iv, $tag, self::AAD, 16);
        return $iv . $tag . $cipher;
    }

    public static function open(string $sealed): string
    {
        $plain = openssl_decrypt(substr($sealed, 28), 'aes-256-gcm', Config::key(), OPENSSL_RAW_DATA, substr($sealed, 0, 12), substr($sealed, 12, 16), self::AAD);
        if ($plain === false || strlen($plain) !== 32) { throw new \RuntimeException('portal key secret unreadable'); }
        return $plain;
    }
}
