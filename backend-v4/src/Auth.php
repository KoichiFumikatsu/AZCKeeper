<?php
declare(strict_types=1);
namespace Keeper;

final class Auth
{
    public function __construct(private Database $db, private Signature $signature, private RateLimiter $limiter) {}
    public function admin(): AdminAuth { return new AdminAuth($this->db, $this->limiter); }
    public function external(): ExternalAuth { return new ExternalAuth($this->db, $this->limiter); }

    /**
     * Bloqueos de la autenticacion de un equipo (2026-10-19, flota K3 -> v4). Orden fijo, el mismo en challenge, login y
     * en cada peticion autenticada de /v1/client/*:
     *   1. tenants (compartido)  2. users (compartido)  3. devices (exclusivo, por PK)
     *   4. filas del propio equipo: enrollments del ticket, device_sessions del token, device_keys (exclusivo)
     * Antes una sola sentencia "devices JOIN tenants JOIN users ... FOR UPDATE" tomaba la fila del cliente en exclusivo en
     * cada envio: serializaba todos los equipos de un cliente y chocaba con el calculo de productividad, que tiene tenants
     * en compartido (llave foranea de episode_daily) y espera devices (deadlock 1213). Ahora:
     *  - Dos envios del mismo cliente o de la misma persona no se esperan entre si (compartido con compartido).
     *  - El calculo toma tenants en compartido y luego devices (llave foranea): mismo orden que aqui, sin ciclo.
     *  - Una revocacion (UPDATE de tenants/users: auth_version, status) pide la fila en exclusivo: espera a que terminen los
     *    envios en curso, y un envio que llega despues espera a que la revocacion confirme y la ve. Por eso es LOCK IN SHARE
     *    MODE y no una lectura sin bloqueo: sin el, una suspension del cliente podia confirmar mientras un envio autenticado
     *    con la version vieja seguia escribiendo (la revocacion del cliente no toca devices ni device_sessions).
     *  - devices sigue en exclusivo: baja, reasignacion, revocacion del equipo y rotacion de claves bloquean esa fila antes
     *    de tocar asignaciones, claves, sesiones o enrolamientos (AdminApi::row + closeDevice, login con ticket), asi que lo
     *    que se lee con el equipo bloqueado es lo confirmado y no cambia hasta el commit.
     * MariaDB no tiene FOR UPDATE OF tabla: por eso son sentencias separadas.
     *
     * @return ?array la fila de devices bloqueada, o null si el cliente, la persona o el equipo no estan activos o el equipo
     *                ya no es de esa persona.
     */
    private function lockDevice(string $tenant, string $user, string $device): ?array
    {
        if (!$this->lockOwner($tenant, $user)) { return null; }
        $d = $this->db->one('SELECT * FROM devices WHERE tenant_id=? AND id=? FOR UPDATE', [$tenant, $device]);
        return $d && $d['status'] === 'active' && $d['user_id'] === $user ? $d : null;
    }

    /** Pasos 1 y 2 de lockDevice(): cliente y persona activos, en modo compartido. */
    private function lockOwner(string $tenant, string $user): bool
    {
        return $this->db->one('SELECT tenant_id FROM tenants WHERE tenant_id=? AND status=\'active\' LOCK IN SHARE MODE', [$tenant]) !== null
            && $this->db->one('SELECT id FROM users WHERE tenant_id=? AND id=? AND status=\'active\' LOCK IN SHARE MODE', [$tenant, $user]) !== null;
    }

    private function identity(object $body): array
    {
        $identity = isset($body->enrollment_ticket) ? $this->ticketIdentity(hash('sha256', $body->enrollment_ticket, true)) : $this->deviceIdentity(Util::bin($body->device_id));
        $this->limiter->bootstrap($identity);
        if (!$identity) { throw new ApiError(401, 'invalid_credentials'); }
        return $identity;
    }

    /** Ticket de enrolamiento: lectura sin bloqueo para saber cliente, persona y equipo; bloqueos en orden; relectura. */
    private function ticketIdentity(string $hash): ?array
    {
        $rows = $this->db->run('SELECT tenant_id,user_id,device_id FROM enrollments WHERE ticket_hash=? LIMIT 2', [$hash])->fetchAll();
        if (count($rows) !== 1) { return null; }
        [$tenant, $user, $device] = [$rows[0]['tenant_id'], $rows[0]['user_id'], $rows[0]['device_id']];
        if (!$this->lockOwner($tenant, $user)) { return null; }
        // Equipo pre-creado (modelo B): su fila antes que la del enrolamiento, como en closeDevice. login() valida su estado.
        if ($device !== null) { $this->db->one('SELECT id FROM devices WHERE tenant_id=? AND id=? FOR UPDATE', [$tenant, $device]); }
        $rows = $this->db->run('SELECT * FROM enrollments WHERE ticket_hash=? AND status=\'pending\' AND expires_at>UTC_TIMESTAMP(6) LIMIT 2 FOR UPDATE', [$hash])->fetchAll();
        if (count($rows) !== 1) { return null; }
        $e = $rows[0];
        return $e['tenant_id'] === $tenant && $e['user_id'] === $user && $e['device_id'] === $device ? $e : null;
    }

    private function deviceIdentity(string $id): ?array
    {
        $rows = $this->db->run('SELECT tenant_id,user_id FROM devices WHERE id=? LIMIT 2', [$id])->fetchAll();
        return count($rows) === 1 ? $this->lockDevice($rows[0]['tenant_id'], $rows[0]['user_id'], $id) : null;
    }

    public function challenge(Request $r): array
    {
        return $this->db->transaction(function () use ($r): array {
            $i = $this->identity($r->body);
            $field = isset($r->body->enrollment_ticket) ? 'enrollment_id' : 'device_id';
            $count = $this->db->one("SELECT COUNT(*) n FROM device_challenges WHERE tenant_id=? AND $field=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP(6)", [$i['tenant_id'], $i['id']]);
            if ((int) $count['n'] >= Config::number('CHALLENGE_OUTSTANDING', 20)) { throw new ApiError(429, 'rate_limited', ['Retry-After' => '60']); }
            $nonce = Util::b64(random_bytes(32));
            $this->db->run("INSERT INTO device_challenges (tenant_id,id,$field,nonce_hash,created_at,expires_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 60 SECOND)", [$i['tenant_id'], Util::bin(Util::uuid()), $i['id'], hash('sha256', $nonce, true)]);
            return ['nonce' => $nonce, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)];
        });
    }

    public function login(Request $r): array
    {
        if ($r->header('authorization') !== '') { throw new ApiError(400, 'ambiguous_credentials'); }
        $changed = null;
        $token = $this->db->transaction(function () use ($r, &$changed): array {
            $i = $this->identity($r->body);
            $ticket = isset($r->body->enrollment_ticket);
            $thumb = Signature::thumbprint($r->body->public_key);
            if ($ticket) {
                if (!hash_equals($i['public_key_thumbprint'], $thumb)) { throw new ApiError(401, 'invalid_signature'); }
            } else {
                $key = $this->db->one('SELECT * FROM device_keys WHERE tenant_id=? AND device_id=? AND thumbprint=? AND revoked_at IS NULL FOR UPDATE', [$i['tenant_id'], $i['id'], $thumb]);
                if (!$key) { throw new ApiError(401, 'invalid_signature'); }
            }
            $nonce = $this->signature->verify($r, $r->body->public_key);
            $field = $ticket ? 'enrollment_id' : 'device_id';
            $q = $this->db->run("UPDATE device_challenges SET consumed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND $field=? AND nonce_hash=? AND consumed_at IS NULL AND expires_at>UTC_TIMESTAMP(6)", [$i['tenant_id'], $i['id'], hash('sha256', $nonce, true)]);
            if ($q->rowCount() !== 1) { throw new ApiError(401, 'replayed_proof'); }
            $tenant = $i['tenant_id'];
            if ($ticket) {
                $device = $i['device_id'] ?? Util::bin(Util::uuid());
                if ($i['device_id'] === null) {
                    $this->db->run('INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities) VALUES (?,?,?,?,?,\'unknown\',\'unknown\',0,\'[]\')', [$tenant, $device, $i['user_id'], $r->body->hostname, $r->body->agent_version]);
                    $this->db->run('INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,UTC_TIMESTAMP(6),\'enrollment\')', [$tenant, Util::bin(Util::uuid()), $device, $i['user_id']]);
                    $this->db->run('INSERT INTO principals (tenant_id,id,kind,device_id) VALUES (?,?,\'device\',?)', [$tenant, Util::bin(Util::uuid()), $device]);
                } else {
                    $d = $this->db->one('SELECT * FROM devices WHERE tenant_id=? AND id=? FOR UPDATE', [$tenant, $device]);
                    if (!$d || $d['status'] !== 'active' || $d['user_id'] !== $i['user_id']) { throw new ApiError(409, 'assignment_conflict'); }
                    $this->db->run('UPDATE devices SET auth_version=auth_version+1 WHERE tenant_id=? AND id=?', [$tenant, $device]);
                    $this->db->run('UPDATE device_keys SET revoked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL', [$tenant, $device]);
                    $this->db->run('UPDATE device_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL', [$tenant, $device]);
                }
                if ($this->db->one('SELECT id FROM device_keys WHERE tenant_id=? AND thumbprint=?', [$tenant, $thumb])) { throw new ApiError(409, 'invalid_transition'); }
                $keyId = Util::bin(Util::uuid());
                $this->db->run('INSERT INTO device_keys (tenant_id,id,device_id,thumbprint,jwk_x,jwk_y) VALUES (?,?,?,?,?,?)', [$tenant, $keyId, $device, $thumb, Util::unb64($r->body->public_key->x), Util::unb64($r->body->public_key->y)]);
                $this->db->run('UPDATE enrollments SET status=\'consumed\',consumed_at=UTC_TIMESTAMP(6),device_id=? WHERE tenant_id=? AND id=?', [$device, $tenant, $i['id']]);
                $this->db->run('INSERT INTO device_sync_state (tenant_id,device_id,enrollment_id,updated_at) VALUES (?,?,?,UTC_TIMESTAMP(6))', [$tenant, $device, $i['id']]);
            } else { $device = $i['id']; $keyId = $key['id']; }
            // Si el agente cambio de version, su politica puede cambiar (p. ej. la captura de 4.0.15): se recompila tras el commit.
            $previous = $this->db->one('SELECT agent_version FROM devices WHERE tenant_id=? AND id=?', [$tenant, $device])['agent_version'] ?? null;
            $this->db->run('UPDATE devices SET hostname=?,agent_version=?,last_seen_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$r->body->hostname, $r->body->agent_version, $tenant, $device]);
            // Un equipo recuperado puede haber cambiado de persona (entregado, DeviceIntake::handOver): su politica se recompila.
            if (($previous !== null && $previous !== $r->body->agent_version) || ($ticket && $i['device_id'] !== null)) { $changed = [$tenant, $device]; }
            $c = $this->deviceContext($tenant, $i['user_id'], $device, $keyId);
            $token = $this->issue($c);
            $action = $ticket ? ($i['device_id'] === null ? 'device.enrolled' : 'device.key_recovered') : 'device.login';
            (new Audit($this->db))->record($c, $r, $action, 'device', $device, ['session']);
            // Alta por solicitud (clave de alta de la empresa): marca la solicitud y el esperado, guarda la placa y
            // encola el renombre del equipo. Un ticket emitido desde el panel no tiene solicitud y no hace nada.
            if ($ticket && ($request = DeviceIntake::onEnrolled($this->db, $tenant, $i['id'], $device)) !== null) {
                (new Audit($this->db))->record($c, $r, 'enrollment_request.enrolled', 'enrollment_request', $request, ['device_id', 'asset_code']);
            }
            return $token;
        });
        if ($changed !== null) { $this->recompileDevice(...$changed); }
        return $token;
    }

    // Recompila solo este equipo en el acto: un agente que vuelve a 4.0.14 no puede leer la politica con captura.
    // recompile() abre su propia transaccion, por eso va despues del commit. Si falla, queda pendiente para el cron
    // y el login no falla.
    private function recompileDevice(string $tenant, string $device): void
    {
        try { (new PolicyCompiler($this->db))->recompile(Util::id($device), Util::id($tenant)); }
        catch (\Throwable $e) {
            error_log('keeper: login_recompile_deferred failure=' . get_class($e));
            try { PersonPlans::markRecompile($this->db, $tenant); }
            catch (\Throwable $e) { error_log('keeper: login_recompile_mark_failed failure=' . get_class($e)); }
        }
    }

    /** Contexto del equipo: bloqueos de lockDevice() y luego el resto sin bloqueo (ver lockDevice). */
    private function deviceContext(string $tenant, string $user, string $device, string $key): array
    {
        if (!$this->lockDevice($tenant, $user, $device)) { throw new ApiError(401, 'invalid_credentials'); }
        return $this->context($tenant, $device, $key);
    }

    /** Lectura sin bloqueo; quien llama ya tiene los bloqueos de lockDevice() en esta transaccion. */
    private function context(string $tenant, string $device, string $key): array
    {
        $c = $this->db->one('SELECT d.tenant_id,d.id device_id,d.user_id,d.auth_version device_auth_version,d.agent_version,d.release_ring,d.specs,t.auth_version tenant_auth_version,t.timezone,u.auth_version user_auth_version,a.id assignment_id,a.starts_at assignment_start,a.ends_at assignment_end,k.id key_id,k.jwk_x,k.jwk_y,k.thumbprint,p.id principal_id,e.id enrollment_id FROM devices d JOIN tenants t ON t.tenant_id=d.tenant_id JOIN users u ON u.tenant_id=d.tenant_id AND u.id=d.user_id JOIN device_assignments a ON a.tenant_id=d.tenant_id AND a.device_id=d.id AND a.user_id=d.user_id AND a.starts_at<=UTC_TIMESTAMP(6) AND (a.ends_at IS NULL OR a.ends_at>UTC_TIMESTAMP(6)) JOIN device_keys k ON k.tenant_id=d.tenant_id AND k.device_id=d.id AND k.id=? AND k.revoked_at IS NULL JOIN principals p ON p.tenant_id=d.tenant_id AND p.device_id=d.id AND p.kind=\'device\' JOIN enrollments e ON e.tenant_id=d.tenant_id AND e.device_id=d.id AND e.public_key_thumbprint=k.thumbprint AND e.status=\'consumed\' WHERE d.tenant_id=? AND d.id=? AND d.status=\'active\' AND t.status=\'active\' AND u.status=\'active\'', [$key, $tenant, $device]);
        if (!$c) { throw new ApiError(401, 'invalid_credentials'); }
        return $c;
    }

    public function authenticate(Request $r, bool $proof = true): array
    {
        if (!preg_match('/^Bearer ([A-Za-z0-9_-]{43,512})$/D', $r->header('authorization'), $m)) { throw new ApiError(401, 'invalid_credentials'); }
        $hash = hash('sha256', $m[1], true);
        $session = function (bool $lock) use ($hash): array {
            $rows = $this->db->run('SELECT *,expires_at<=UTC_TIMESTAMP(6) expired,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(6),expires_at) remaining FROM device_sessions WHERE token_hash=? LIMIT 2' . ($lock ? ' FOR UPDATE' : ''), [$hash])->fetchAll();
            if (count($rows) !== 1 || $rows[0]['revoked_at'] !== null) { throw new ApiError(401, 'invalid_credentials'); }
            if ($rows[0]['expired']) { throw new ApiError(401, 'token_expired'); }
            return $rows[0];
        };
        // La sesion primero sin bloqueo (para saber cliente, persona y equipo), luego los bloqueos en el orden de lockDevice y
        // la sesion bloqueada: una revocacion de la sesion confirmada entre medias se ve en la relectura.
        $s = $session(false);
        if (!$this->lockDevice($s['tenant_id'], $s['user_id'], $s['device_id'])) { throw new ApiError(401, 'invalid_credentials'); }
        $s = $session(true);
        $c = $this->context($s['tenant_id'], $s['device_id'], $s['key_id']);
        foreach (['user_id', 'assignment_id', 'device_auth_version', 'user_auth_version', 'tenant_auth_version'] as $field) {
            if ($c[$field] !== $s[$field]) { throw new ApiError(401, 'invalid_credentials'); }
        }
        $c['session_remaining'] = (int) $s['remaining'];
        if ($proof) {
            $jwk = (object) ['kty' => 'EC', 'crv' => 'P-256', 'x' => Util::b64($c['jwk_x']), 'y' => Util::b64($c['jwk_y'])];
            $nonce = $this->signature->verify($r, $jwk);
            try {
                $this->db->run('INSERT INTO device_signature_nonces (tenant_id,key_id,nonce_hash,created_at,expires_at) VALUES (?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 120 SECOND)', [$c['tenant_id'], $c['key_id'], hash('sha256', $nonce, true)]);
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? 0) === 1062) { throw new ApiError(401, 'replayed_proof'); }
                throw $e;
            }
        }
        return $c;
    }

    public function issue(array $c): array
    {
        $token = Util::b64(random_bytes(32));
        $this->db->run('INSERT INTO device_sessions (tenant_id,id,device_id,user_id,assignment_id,key_id,token_hash,device_auth_version,user_auth_version,tenant_auth_version,created_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 1 HOUR)', [$c['tenant_id'], Util::bin(Util::uuid()), $c['device_id'], $c['user_id'], $c['assignment_id'], $c['key_id'], hash('sha256', $token, true), $c['device_auth_version'], $c['user_auth_version'], $c['tenant_auth_version']]);
        return ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 3600, 'device_id' => Util::id($c['device_id']), 'tenant_id' => Util::id($c['tenant_id'])];
    }
}
