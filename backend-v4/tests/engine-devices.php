<?php
declare(strict_types=1);
use Keeper\{AccessScope,AdminAuth,Database,EngineHealthWorker,Portal,Util,Validator};

// Motor (fase 3, plan 2026-11-25): equipos. Reasignar sin cortar el equipo, lista, por aprobar y quien lo ha tenido.
function engineReassignTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $platform = sharedPlatform($db); $tid = Util::id($t); $h = ['x-tenant-id' => $tid];
    $key = keypair(); $token = enroll($db, $o['bl1'], $key); policy($db, $token); $id = $token['device_id']; $bin = Util::bin($id);
    $version = fn (): string => '"' . $db->one('SELECT version FROM devices WHERE tenant_id=? AND id=?', [$t, $bin])['version'] . '"';
    $keys = fn (): int => (int) $db->one('SELECT COUNT(*) n FROM device_keys WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL', [$t, $bin])['n'];
    expect(adminRequest($platform, 'POST', "/devices/$id/commands", ['type' => 'refresh_policy', 'reason' => 'antes', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)], $h + ['idempotency-key' => Util::uuid()]), 202, 'order for the former person');
    expect(request('GET', '/client/policy', null, $key, $token['access_token']), 200, 'policy before the change');
    expect(adminRequest($platform, 'POST', "/devices/$id/assignment", ['user_id' => Util::id($o['bl2']['id']), 'reason' => 'Cambio de equipo'], $h + ['idempotency-key' => Util::uuid(), 'if-match' => $version()]), 200, 'reassign');
    expect(request('GET', '/client/policy', null, $key, $token['access_token']), 401, 'the former session is closed');
    check($keys() === 1, 'the key of the device stays');
    // La llave identifica al equipo, no a la persona: con ella entra de nuevo, ya a nombre de la nueva.
    $again = authLockRelogin($token, $key);
    $s = $db->one('SELECT s.user_id,a.user_id assigned,a.reason FROM device_sessions s JOIN device_assignments a ON a.tenant_id=s.tenant_id AND a.id=s.assignment_id WHERE s.tenant_id=? AND s.device_id=? AND s.revoked_at IS NULL', [$t, $bin]);
    check($s['user_id'] === $o['bl2']['id'] && $s['assigned'] === $o['bl2']['id'] && $s['reason'] === 'Cambio de equipo', 'the new session belongs to the new person');
    expect(request('GET', '/client/policy', null, $key, $again['access_token']), 200, 'the device reads its policy again');
    check($db->one("SELECT status FROM device_command WHERE tenant_id=? AND device_id=? AND reason='antes'", [$t, $bin])['status'] === 'cancelled', 'orders for the former person are cancelled');
    check((int) $db->one('SELECT COUNT(*) n FROM device_assignments WHERE tenant_id=? AND device_id=? AND ends_at IS NULL', [$t, $bin])['n'] === 1, 'one current assignment');
    // Revocar si quita la llave: ese equipo no vuelve a entrar.
    expect(adminRequest($platform, 'PATCH', "/devices/$id", ['status' => 'revoked'], $h + ['if-match' => $version()]), 200, 'revoke');
    check($keys() === 0, 'revoking removes the key');
    expect(request('GET', '/client/policy', null, $key, $again['access_token']), 401, 'a revoked device is out');
    echo 'PASS engine reassign (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineDeviceTests(Database $db): void
{
    engineReassignTests($db);
}
