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
