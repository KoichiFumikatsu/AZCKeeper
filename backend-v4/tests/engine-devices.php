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

function engineDeviceListTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db);
    $names = ['zafra', 'bl1', 'bl2', 'juan', 'ag808', 'agTorre', 'jur808', 'coord2'];
    $dev = []; foreach ($names as $k) { $dev[$k] = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$k]['id']])['id']; }
    $seen = fn (string $k, ?string $ago) => $db->run('UPDATE devices SET last_seen_at=' . ($ago === null ? 'NULL' : "UTC_TIMESTAMP(6)-INTERVAL $ago") . ' WHERE tenant_id=? AND id=?', [$t, $dev[$k]]);
    foreach ($names as $k) { $seen($k, '1 MINUTE'); }
    $seen('bl1', '285 SECOND'); $seen('bl2', '315 SECOND'); $seen('juan', '8 DAY'); $seen('ag808', null); $seen('agTorre', '3 DAY');
    $get = fn (string $path): array => adminRequest($platform, 'GET', $path);
    $list = fn (string $q = ''): array => expect($get("/engine/devices?tenant_id=$tid$q"), 200, 'engine devices' . $q);
    $by = fn (array $page): array => array_column($page['data'], null, 'hostname');
    // Sin ninguna vuelta de salud: sin fallas y sin hora de calculo.
    $x = $list(); (new Validator())->named('EngineDevicePage', json_decode(Util::json($x)));
    check($x['calculated_at'] === null && !array_filter($x['data'], fn ($d) => $d['failures'] !== []) && $x['failed'] === [], 'never calculated: no failures');
    check(array_map(fn ($d) => $d['state'], $by($x)) == ['PC-zafra' => 'online', 'PC-bl1' => 'online', 'PC-bl2' => 'recent', 'PC-juan' => 'silent', 'PC-ag808' => 'silent', 'PC-agTorre' => 'recent', 'PC-jur808' => 'online', 'PC-coord2' => 'online'], 'three states ' . json_encode(array_map(fn ($d) => $d['state'], $by($x))));
    check($x['counts'] === ['total' => 8, 'online' => 4, 'day' => 5, 'silent' => 2, 'rolled_back' => 0, 'lost' => 0, 'paused' => 0, 'pending_requests' => 0] && $x['silent_days'] === 7, 'counts ' . json_encode($x['counts']));
    $db->run('INSERT INTO panel_settings (tenant_id,install_coverage_heartbeat_days) VALUES (?,2) ON DUPLICATE KEY UPDATE install_coverage_heartbeat_days=2', [$t]);
    $y = $list(); check($by($y)['PC-agTorre']['state'] === 'silent' && $y['counts']['silent'] === 3 && $y['silent_days'] === 2, 'the days come from the panel settings');
    $db->run('UPDATE panel_settings SET install_coverage_heartbeat_days=7 WHERE tenant_id=?', [$t]);
    // Fallas propias y comunes: comun es mas de la mitad de los equipos activos de la empresa.
    $fail = fn (string $module, array $keys, string $reason = 'x') => array_map(fn ($k) => $db->run("INSERT INTO module_health_devices (tenant_id,module,device_id,state,reason,amount) VALUES (?,?,?,'failing',?,3)", [$t, $module, $dev[$k], $reason]), $keys);
    $db->run("INSERT INTO module_health (tenant_id,module,state,steps,failures,facts,calculated_at) VALUES (?,'web','ok','[]','[]','{}',UTC_TIMESTAMP(6)-INTERVAL 4 MINUTE)", [$t]);
    $fail('actividad', ['zafra', 'bl1', 'bl2', 'juan', 'ag808']); $fail('sesion', ['zafra', 'bl1', 'bl2', 'juan']); $fail('actualizaciones', ['jur808'], 'release_rolled_back'); $fail('usb', ['bl1']);
    $db->run("INSERT INTO module_health_devices (tenant_id,module,device_id,state,reason) VALUES (?,'web',?,'off','disabled')", [$t, $dev['coord2']]);
    $x = $list(); $f = fn (string $k): array => array_map(fn ($z) => [$z['common'], $z['reason'], $z['amount']], array_column($by($x)["PC-$k"]['failures'], null, 'module'));
    check($f('bl1') == ['actividad' => [true, 'x', 3], 'sesion' => [false, 'x', 3], 'usb' => [false, 'x', 3]] && $f('coord2') === [] && $f('ag808') === ['actividad' => [true, 'x', 3]], 'common only over half ' . json_encode($f('bl1')));
    check($x['calculated_at'] !== null && $x['counts']['rolled_back'] === 1 && array_column($list('&filter=rolled_back')['data'], 'hostname') === ['PC-jur808'], 'rolled back devices');
    // Perdido, version pausada, ubicacion de la ultima politica, placa y equipos revocados.
    $db->run("UPDATE devices SET lost_at=UTC_TIMESTAMP(6),lost_by=(SELECT id FROM principals WHERE tenant_id=? LIMIT 1),lost_reason='Taxi',asset_code='ACT_0077' WHERE tenant_id=? AND id=?", [$t, $t, $dev['coord2']]);
    $db->run("UPDATE devices SET release_ring='pausado',release_pause_reason='Prueba' WHERE tenant_id=? AND id=?", [$t, $dev['agTorre']]);
    $doc = fn (string $k, int $v, bool $on) => $db->run("INSERT INTO effective_policies (tenant_id,device_id,policy_version,compiler_version,composition_hash,document,content_hash) VALUES (?,?,?,'smoke',?,?,?)", [$t, $dev[$k], $v, random_bytes(32), Util::json($on ? ['location_tracking' => true] : ['rules' => []]), random_bytes(32)]);
    $doc('coord2', 1, true); $doc('bl1', 1, true); $doc('bl1', 2, false); $doc('zafra', 1, false);
    $x = $list(); $d = $by($x);
    check($d['PC-coord2']['lost_reason'] === 'Taxi' && $d['PC-coord2']['lost_at'] !== null && $d['PC-coord2']['location_on'] === true && $d['PC-bl1']['location_on'] === false && $d['PC-juan']['location_on'] === false && $d['PC-agTorre']['release_pause_reason'] === 'Prueba', 'lost, paused and location of the last policy');
    check(array_column($list('&filter=lost')['data'], 'hostname') === ['PC-coord2'] && array_column($list('&filter=paused')['data'], 'hostname') === ['PC-agTorre'] && array_column($list('&filter=silent')['data'], 'hostname') === ['PC-ag808', 'PC-juan'], 'filters');
    check(array_column($x['data'], 'hostname') === ['PC-coord2', 'PC-ag808', 'PC-juan', 'PC-bl1', 'PC-bl2', 'PC-jur808', 'PC-zafra', 'PC-agTorre'], 'lost, silent, own failures, the rest ' . json_encode(array_column($x['data'], 'hostname')));
    check($list('&filter=lost')['counts'] === $x['counts'] && $list('&filter=lost')['versions'] === $x['versions'] && $x['versions'] === [['version' => '4.0', 'devices' => 8]], 'a filter does not change the counts');
    check(array_column($list('&q=act_0077')['data'], 'hostname') === ['PC-coord2'] && array_column($list('&q=' . rawurlencode('agTorre'))['data'], 'hostname') === ['PC-agTorre'] && $list('&q=' . rawurlencode('%'))['data'] === [] && $list('&q=' . rawurlencode('C_bl'))['data'] === [] && $list('&q=bl1')['counts']['total'] === 1, 'search by name, code and person, literal');
    check(array_column($list('&device_id=' . Util::id($dev['bl1']))['data'], 'hostname') === ['PC-bl1'] && $list('&device_id=' . Util::uuid())['data'] === [], 'one device');
    $db->run("UPDATE devices SET status='revoked' WHERE tenant_id=? AND id=?", [$t, $dev['zafra']]); check(!isset($by($list())['PC-zafra']) && $list()['counts']['total'] === 7, 'a revoked device is out'); $db->run("UPDATE devices SET status='active' WHERE tenant_id=? AND id=?", [$t, $dev['zafra']]);
    // Paginas sin repetir; firma; empresa; permisos.
    $ids = []; $cursor = ''; do { $z = $list('&limit=3' . ($cursor === '' ? '' : '&cursor=' . rawurlencode($cursor))); array_push($ids, ...array_column($z['data'], 'id')); $cursor = $z['next_cursor'] ?? ''; } while ($cursor !== '');
    check($ids === array_column($x['data'], 'id') && $get("/engine/devices?tenant_id=$tid&limit=51")[0] === 422 && $get("/engine/devices?tenant_id=$tid&filter=otro")[0] === 422, 'pages neither repeat nor lose');
    $other = accessOrg($db); $oid = Util::id($other['tenant']);
    check($list('&firm_id=' . Util::id($o['base']['firm_id']))['counts']['total'] === 8 && $get("/engine/devices?tenant_id=$tid&firm_id=" . Util::id($other['base']['firm_id']))[0] === 404, 'firm of the company only');
    check($get('/engine/devices?firm_id=' . Util::id($o['base']['firm_id']))[0] === 422 && $get('/engine/devices?device_id=' . Util::id($dev['bl1']))[0] === 422 && $get('/engine/devices?tenant_id=' . Util::uuid())[0] === 404 && $get('/engine/devices?tenant_id=' . AdminAuth::PLATFORM)[0] === 404, 'firm or device need a company; unknown company 404');
    $all = expect($get('/engine/devices?q=PC-bl1'), 200, 'all companies'); $two = array_values(array_filter($all['data'], fn ($z) => in_array($z['tenant_id'], [$tid, $oid], true)));
    check(count($two) === 2 && count(array_unique(array_column($two, 'tenant_id'))) === 2, 'several companies, each with its own');
    accessResetPreloginQuota(); $client = accessAccount($db, $o, 'ag808', ['equipos.ver', 'equipos.enrolar', 'usuarios.ver'], AccessScope::all());
    check(adminRequest($client, 'GET', '/engine/devices')[0] === 403 && !Portal::allowed('GET', '/engine/devices'), 'a client account cannot read it, nor the Portal');
    echo 'PASS engine devices (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Solicitudes por aprobar, y el camino que nadie habia probado: reinstalar un equipo y recuperarlo al aprobar. */
function engineRequestTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $h = ['x-tenant-id' => $tid];
    $secret = 'kek_' . Util::b64(random_bytes(32)); $db->run('INSERT INTO enrollment_keys (tenant_id,id,key_hash,hint) VALUES (?,?,?,?)', [$t, Util::bin(Util::uuid()), hash('sha256', $secret, true), substr($secret, 4, 6)]);
    $db->run("INSERT INTO user_external_refs (tenant_id,user_id,source,external_ref) VALUES (?,?,'document','5040302010')", [$t, $o['bl1']['id']]);
    $get = fn (string $q = ''): array => expect(adminRequest($platform, 'GET', "/engine/enrollment-requests?tenant_id=$tid$q"), 200, 'engine requests' . $q);
    check($get()['data'] === [] && $get()['counts'] === ['pending' => 0, 'approved' => 0, 'rejected' => 0], 'nothing to approve');
    // Primera inscripcion del equipo.
    $first = keypair(); $ask = expect(intakeAsk($secret, $first, 'sn-re-1', 'PC-RE'), 200, 'first request'); check($ask['status'] === 'pending', 'waits for a decision');
    $x = $get(); (new Validator())->named('EngineRequestPage', json_decode(Util::json($x))); $r = $x['data'][0];
    check(count($x['data']) === 1 && $r['tenant_id'] === $tid && $r['alert'] === null && $r['same_device'] === null && $r['recovers'] === false && $r['hostname'] === 'PC-RE' && $x['counts']['pending'] === 1, 'a new device');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask['request_id']}/approve", ['person' => '5040302010', 'asset_code' => null], $h), 200, 'approve');
    check($get()['data'] === [] && array_column($get('&status=approved')['data'], 'id') === [$ask['request_id']], 'approved waits for the device');
    $old = intakeLogin(expect(intakeAsk($secret, $first, 'sn-re-1', 'PC-RE'), 200, 'approved poll')['enrollment_ticket'], $first, 'PC-RE'); $device = Util::bin($old['device_id']); policy($db, $old);
    $db->run("UPDATE devices SET specs='{\"serial_number\":\"SN-RE-1\"}' WHERE tenant_id=? AND id=?", [$t, $device]);
    expect(request('GET', '/client/policy', null, $first, $old['access_token']), 200, 'the first installation works');
    // Se reinstala: llave nueva, misma serie.
    $again = keypair(); $ask2 = expect(intakeAsk($secret, $again, 'SN-RE-1', 'PC-RE'), 200, 'reinstalled request'); check($ask2['status'] === 'pending', 'a known serial is never approved alone');
    $r = $get()['data'][0];
    check($r['alert'] === 'serial_already_enrolled' && $r['recovers'] === true && $r['same_device']['id'] === Util::id($device) && $r['same_device']['user']['name'] === 'bl1' && $r['suggested_user_name'] === 'bl1', 'the same device of the same person is recovered');
    // Con otro equipo activo de la misma serie y persona no se sabe cual es: no se recupera.
    $db->run("UPDATE devices SET specs='{\"serial_number\":\"SN-RE-1\"}' WHERE tenant_id=? AND user_id=? AND hostname='PC-bl1'", [$t, $o['bl1']['id']]); check($get()['data'][0]['recovers'] === false, 'two active devices with that serial: not recovered');
    $db->run("UPDATE devices SET specs=NULL WHERE tenant_id=? AND user_id=? AND hostname='PC-bl1'", [$t, $o['bl1']['id']]);
    $db->run('UPDATE devices SET user_id=? WHERE tenant_id=? AND id=?', [$o['bl2']['id'], $t, $device]); $r = $get()['data'][0]; check($r['recovers'] === false && $r['same_device']['user']['name'] === 'bl2', 'now it belongs to another person: not recovered'); $db->run('UPDATE devices SET user_id=? WHERE tenant_id=? AND id=?', [$o['bl1']['id'], $t, $device]);
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask2['request_id']}/approve", ['person' => null, 'asset_code' => null], $h), 200, 'approve with the suggested person');
    $new = intakeLogin(expect(intakeAsk($secret, $again, 'SN-RE-1', 'PC-RE'), 200, 'approved again')['enrollment_ticket'], $again, 'PC-RE');
    check($new['device_id'] === $old['device_id'] && (int) $db->one("SELECT COUNT(*) n FROM devices WHERE tenant_id=? AND user_id=? AND status='active' AND hostname='PC-RE'", [$t, $o['bl1']['id']])['n'] === 1, 'the same device, not a second one');
    check((int) $db->one('SELECT COUNT(*) n FROM device_keys WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL', [$t, $device])['n'] === 1 && (bool) $db->one("SELECT 1 FROM audit_log WHERE tenant_id=? AND action='device.key_recovered' AND resource_id=?", [$t, $device]), 'one key, and it is audited');
    expect(request('GET', '/client/policy', null, $first, $old['access_token']), 401, 'the old installation is out');
    expect(request('GET', '/client/policy', null, $again, $new['access_token']), 200, 'the new one works');
    expect(request('POST', '/client/sync', ['protocol_version' => 1, 'sequence' => 1, 'policy_version' => null, 'release_id' => null], $again, $new['access_token'], Util::uuid()), 200, 'and sends data');
    // Rechazadas, alertas, orden y otra empresa.
    $late = expect(intakeAsk($secret, keypair(), 'SN-NO', 'PC-NO', '9988776655'), 200, 'unknown document'); $no = $get()['data'][0];
    check($no['alert'] === 'document_not_found' && $no['claimed_document'] === '9988776655' && $no['recovers'] === false, 'the document is only in this list');
    expect(intakeAsk($secret, keypair(), 'SN-B', 'PC-B'), 200, 'another'); $db->run("UPDATE enrollment_requests SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND hostname='PC-B'", [$t]);
    check(array_column($get()['data'], 'hostname') === ['PC-B', 'PC-NO'] && array_column($get('&limit=1')['data'], 'hostname') === ['PC-B'] && $get('&limit=1')['next_cursor'] !== null, 'the one that waits the longest goes first');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$late['request_id']}/reject", null, $h), 200, 'reject');
    check(array_column($get('&status=rejected')['data'], 'hostname') === ['PC-NO'] && $get()['counts'] === ['pending' => 1, 'approved' => 0, 'rejected' => 1], 'rejected');
    $devices = expect(adminRequest($platform, 'GET', "/engine/devices?tenant_id=$tid"), 200, 'devices'); check($devices['counts']['pending_requests'] === 1 && !str_contains(Util::json($devices), '9988776655'), 'the list of devices counts them, without documents');
    $other = accessOrg($db); check(expect(adminRequest($platform, 'GET', '/engine/enrollment-requests?tenant_id=' . Util::id($other['tenant'])), 200, 'other company')['data'] === [], 'each company its own');
    accessResetPreloginQuota(); $client = accessAccount($db, $o, 'ag808', ['equipos.ver', 'equipos.enrolar'], AccessScope::all());
    check(adminRequest($client, 'GET', '/engine/enrollment-requests')[0] === 403 && !Portal::allowed('GET', '/engine/enrollment-requests') && adminRequest($platform, 'GET', '/engine/enrollment-requests?status=enrolled')[0] === 422, 'client account and Portal out');
    echo 'PASS engine requests (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineAssignmentHistoryTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $h = ['x-tenant-id' => $tid];
    $token = enroll($db, $o['bl1'], keypair()); $id = $token['device_id'];
    $assign = fn (string $k, string $reason) => expect(adminRequest($platform, 'POST', "/devices/$id/assignment", ['user_id' => Util::id($o[$k]['id']), 'reason' => $reason], $h + ['idempotency-key' => Util::uuid(), 'if-match' => '"' . $db->one('SELECT version FROM devices WHERE tenant_id=? AND id=?', [$t, Util::bin($id)])['version'] . '"']), 200, 'assign');
    $long = rtrim(str_repeat('Motivo largo. ', 30)); $assign('juan', $long); $assign('coord2', 'Devuelto');
    $x = expect(adminRequest($platform, 'GET', "/devices/$id/assignments", null, $h), 200, 'history'); (new Validator())->named('DeviceAssignmentList', json_decode(Util::json($x)));
    check(array_map(fn ($a) => [$a['user']['name'], $a['origin'], $a['ends_at'] === null], $x['data']) === [['coord2', 'panel', true], ['juan', 'panel', false], ['bl1', 'enrollment', false]] && $x['data'][1]['reason'] === $long && $x['data'][1]['starts_at'] === $x['data'][2]['ends_at'], 'newest first, whole reason ' . json_encode(array_map(fn ($a) => [$a['user']['name'], $a['origin']], $x['data'])));
    $other = accessOrg($db); check(adminRequest($platform, 'GET', "/devices/$id/assignments", null, ['x-tenant-id' => Util::id($other['tenant'])])[0] === 404 && adminRequest($platform, 'GET', '/devices/' . Util::uuid() . '/assignments', null, $h)[0] === 404, 'another company: 404');
    accessResetPreloginQuota(); $client = accessAccount($db, $o, 'ag808', ['equipos.ver'], AccessScope::all());
    check(adminRequest($client, 'GET', "/devices/$id/assignments")[0] === 403 && !Portal::allowed('GET', '/devices/{id}/assignments'), 'client account and Portal out');
    $n = fn (): int => (int) $db->one('SELECT COUNT(*) n FROM audit_log WHERE tenant_id=?', [$t])['n']; $was = $n(); adminRequest($platform, 'GET', "/devices/$id/assignments", null, $h); check($n() === $was, 'reading writes nothing');
    echo 'PASS engine assignment history (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineDeviceTests(Database $db): void
{
    engineReassignTests($db); engineDeviceListTests($db); engineRequestTests($db); engineAssignmentHistoryTests($db);
    engineHandoverEvaluateTests($db); engineHandoverListTests($db); engineHandoverApproveTests($db); engineHandoverPolicyTests($db);
}
