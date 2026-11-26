<?php
declare(strict_types=1);
use Keeper\{Database,Util,Validator};

// Equipos entregados (plan 2026-11-26): en AZC el equipo viejo se formatea y se entrega a otra persona.

/** bl1 tiene PC-HO (serie SN-HO-1) inscrito y conectado. Cedulas: bl1 6060606060, bl2 7070707070. */
function handoverFixture(Database $db): array
{
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $h = ['x-tenant-id' => $tid];
    $secret = 'kek_' . Util::b64(random_bytes(32)); $db->run('INSERT INTO enrollment_keys (tenant_id,id,key_hash,hint) VALUES (?,?,?,?)', [$t, Util::bin(Util::uuid()), hash('sha256', $secret, true), substr($secret, 4, 6)]);
    $db->run("INSERT INTO user_external_refs (tenant_id,user_id,source,external_ref) VALUES (?,?,'document','6060606060'),(?,?,'document','7070707070')", [$t, $o['bl1']['id'], $t, $o['bl2']['id']]);
    $first = keypair(); $ask = expect(intakeAsk($secret, $first, 'SN-HO-1', 'PC-HO'), 200, 'first request');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask['request_id']}/approve", ['person' => '6060606060', 'asset_code' => null], $h), 200, 'approve the first');
    $old = intakeLogin(expect(intakeAsk($secret, $first, 'SN-HO-1', 'PC-HO'), 200, 'first poll')['enrollment_ticket'], $first, 'PC-HO'); policy($db, $old);
    $device = Util::bin($old['device_id']);
    $db->run("UPDATE devices SET specs='{\"serial_number\":\"SN-HO-1\"}' WHERE tenant_id=? AND id=?", [$t, $device]);
    return compact('o', 't', 'tid', 'platform', 'h', 'secret', 'first', 'old', 'device');
}

function engineHandoverEvaluateTests(Database $db): void
{
    $before = $GLOBALS['checks']; ['o' => $o, 't' => $t, 'secret' => $secret] = handoverFixture($db);
    $row = fn (string $host): array => $db->one('SELECT alert,match_kind,suggested_user_id,status FROM enrollment_requests WHERE tenant_id=? AND hostname=?', [$t, $host]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-SIN'), 200, 'no document');
    $r = $row('PC-SIN'); check($r['alert'] === 'serial_already_enrolled' && $r['match_kind'] === 'none' && $r['suggested_user_id'] === $o['bl1']['id'], 'no document: the owner, as before');
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-SUYA', '6060606060'), 200, 'owner document');
    $r = $row('PC-SUYA'); check($r['alert'] === 'serial_already_enrolled' && $r['match_kind'] === 'document' && $r['suggested_user_id'] === $o['bl1']['id'], 'the owner document confirms it is hers');
    $db->run('INSERT INTO enrollment_settings (tenant_id,self_identify_auto_confirm) VALUES (?,TRUE) ON DUPLICATE KEY UPDATE self_identify_auto_confirm=TRUE', [$t]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'another person document');
    $r = $row('PC-ENTREGADO'); check($r['alert'] === 'serial_handed_over' && $r['match_kind'] === 'document' && $r['suggested_user_id'] === $o['bl2']['id'] && $r['status'] === 'pending', 'another person document: handed over, suggested to whoever wrote it, never approved alone');
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-RARA', '1112223334'), 200, 'unknown document');
    $r = $row('PC-RARA'); check($r['alert'] === 'serial_already_enrolled' && $r['suggested_user_id'] === $o['bl1']['id'], 'a document of nobody: the owner, as before');
    echo 'PASS engine handover evaluate (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineHandoverListTests(Database $db): void
{
    $before = $GLOBALS['checks']; ['t' => $t, 'tid' => $tid, 'platform' => $platform, 'secret' => $secret, 'device' => $device] = handoverFixture($db);
    $get = fn (): array => expect(adminRequest($platform, 'GET', "/engine/enrollment-requests?tenant_id=$tid"), 200, 'engine requests');
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t, $device]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'handed over');
    $x = $get(); (new Validator())->named('EngineRequestPage', json_decode(Util::json($x))); $r = $x['data'][0];
    check($r['alert'] === 'serial_handed_over' && $r['suggested_user_name'] === 'bl2' && $r['same_device']['user']['name'] === 'bl1' && $r['recovers'] === false && ($r['moves_device'] ?? null) === true, 'handed over: approving moves the old device ' . Util::json($r));
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$t, $device]);
    check($get()['data'][0]['moves_device'] === false, 'the old one still connects: another computer, nothing moves');
    $db->run("UPDATE enrollment_requests SET status='rejected' WHERE tenant_id=? AND hostname='PC-ENTREGADO'", [$t]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-SUYA', '6060606060'), 200, 'the owner');
    $r = $get()['data'][0]; check($r['recovers'] === true && $r['moves_device'] === false && $r['match_kind'] === 'document', 'the owner: recovered, nothing moves');
    echo 'PASS engine handover list (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineHandoverApproveTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    ['o' => $o, 't' => $t, 'platform' => $platform, 'h' => $h, 'secret' => $secret, 'first' => $first, 'old' => $old, 'device' => $device] = handoverFixture($db);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t, $device]);
    // Formatearon el equipo de bl1 y se lo entregaron a bl2, que escribio su cedula al instalar.
    $pair = keypair(); $ask = expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'handed over');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask['request_id']}/approve", ['person' => null, 'asset_code' => null], $h), 200, 'approve the suggested person');
    check($db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$t, $device])['user_id'] === $o['bl2']['id'], 'the old device is now of bl2');
    $hist = $db->run('SELECT user_id,ends_at IS NULL abierta,reason FROM device_assignments WHERE tenant_id=? AND device_id=? ORDER BY starts_at,ends_at IS NULL', [$t, $device])->fetchAll();
    check(count($hist) === 2 && $hist[0]['user_id'] === $o['bl1']['id'] && !$hist[0]['abierta'] && $hist[1]['user_id'] === $o['bl2']['id'] && $hist[1]['abierta'] && $hist[1]['reason'] === 'Entregado: alta de PC-ENTREGADO', 'what came before stays with bl1');
    check((bool) $db->one("SELECT 1 FROM audit_log WHERE tenant_id=? AND action='approveEnrollmentRequest' AND resource_type='device' AND resource_id=?", [$t, $device]), 'the move is audited');
    $new = intakeLogin(expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO'), 200, 'approved poll')['enrollment_ticket'], $pair, 'PC-ENTREGADO');
    $serie = fn (string $s): int => (int) $db->one("SELECT COUNT(*) n FROM devices WHERE tenant_id=? AND status='active' AND JSON_UNQUOTE(JSON_EXTRACT(specs,'$.serial_number'))=?", [$t, $s])['n'];
    check($new['device_id'] === $old['device_id'] && $serie('SN-HO-1') === 1, 'recovered: the same device, not a second one');
    check((int) $db->one('SELECT COUNT(*) n FROM device_keys WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL', [$t, $device])['n'] === 1, 'one live key');
    expect(request('GET', '/client/policy', null, $first, $old['access_token']), 401, 'the formatted installation is out');
    expect(request('POST', '/client/sync', ['protocol_version' => 1, 'sequence' => 1, 'policy_version' => null, 'release_id' => null], $pair, $new['access_token'], Util::uuid()), 200, 'the new one sends data');
    $a = expect(adminRequest($platform, 'GET', '/devices/' . $old['device_id'] . '/assignments', null, $h), 200, 'history')['data'];
    check($a[0]['user']['name'] === 'bl2' && $a[0]['origin'] === 'handover' && $a[1]['user']['name'] === 'bl1', 'the history says it was handed over ' . Util::json($a));
    // Sin cedula y con «Otra persona» al aprobar: tambien pasa.
    ['o' => $o2, 't' => $t2, 'h' => $h2, 'secret' => $s2, 'device' => $d2] = handoverFixture($db);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t2, $d2]);
    $ask2 = expect(intakeAsk($s2, keypair(), 'SN-HO-1', 'PC-SIN'), 200, 'no document');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask2['request_id']}/approve", ['person' => '7070707070', 'asset_code' => null], $h2), 200, 'approve another person');
    check($db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$t2, $d2])['user_id'] === $o2['bl2']['id'], 'approved to another person: the old device moves too');
    // El viejo sigue conectandose: es otro computador y no se toca (quedan dos, como hoy).
    ['o' => $o3, 't' => $t3, 'h' => $h3, 'secret' => $s3, 'device' => $d3] = handoverFixture($db);
    $pair3 = keypair(); $ask3 = expect(intakeAsk($s3, $pair3, 'SN-HO-1', 'PC-OTRO', '7070707070'), 200, 'same serial, live old');
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$t3, $d3]);
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask3['request_id']}/approve", ['person' => null, 'asset_code' => null], $h3), 200, 'approve with a live old one');
    $third = intakeLogin(expect(intakeAsk($s3, $pair3, 'SN-HO-1', 'PC-OTRO'), 200, 'poll')['enrollment_ticket'], $pair3, 'PC-OTRO');
    check($db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$t3, $d3])['user_id'] === $o3['bl1']['id'] && Util::bin($third['device_id']) !== $d3, 'a live old one is not moved: a new device');
    echo 'PASS engine handover approve (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineHandoverPolicyTests(Database $db): void
{
    $before = $GLOBALS['checks']; ['t' => $t, 'platform' => $platform, 'h' => $h, 'secret' => $secret, 'device' => $device] = handoverFixture($db);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t, $device]);
    $pair = keypair(); $ask = expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'handed over');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask['request_id']}/approve", ['person' => null, 'asset_code' => null], $h), 200, 'approve');
    $db->run('DELETE FROM admin_policy_recompiles WHERE tenant_id=?', [$t]);
    intakeLogin(expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO'), 200, 'poll')['enrollment_ticket'], $pair, 'PC-ENTREGADO');
    // policy() de la prueba deja una politica falsa ('smoke'): una compilada de verdad, o el pendiente si fallo, prueban que se recompilo.
    $compiled = (bool) $db->one("SELECT 1 FROM effective_policies WHERE tenant_id=? AND device_id=? AND compiler_version<>'smoke'", [$t, $device]);
    $pending = (bool) $db->one('SELECT 1 FROM admin_policy_recompiles WHERE tenant_id=?', [$t]);
    check($compiled || $pending, 'a recovered device gets the policy of its new person at login ' . json_encode([$compiled, $pending]));
    echo 'PASS engine handover policy (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
