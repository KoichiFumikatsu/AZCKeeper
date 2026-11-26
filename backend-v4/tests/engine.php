<?php
declare(strict_types=1);
use Keeper\{AccessScope,AdminAuth,Database,Portal,Util,Validator};

// Motor (fase 1, plan 2026-11-25): lecturas de varias empresas, alcance y entrega de una persona, y como cuenta cada ventana.
function engineContractTests(): void
{
    $before = $GLOBALS['checks'];
    $v = new Validator(); $marked = [];
    foreach ($v->contract['paths'] as $path => $ops) {
        foreach ($ops as $method => $op) { if (is_array($op) && ($op['x-multi-tenant'] ?? false)) { $marked[$op['operationId']] = [$method, $path]; } }
    }
    check(isset($marked['getSupervisorOverview']), 'Supervisor is multi tenant by mark, not by name');
    foreach ($marked as $op => [$method, $path]) {
        check($method === 'get', "$op: a multi tenant operation only reads");
        if (str_starts_with($path, '/engine/')) {
            $o = $v->contract['paths'][$path]['get'];
            check(($o['x-platform-only'] ?? false) === true && $o['security'] === [['adminSession' => []]] && !Portal::allowed('GET', $path), "$op: platform only, never by the Portal");
        }
    }
    echo 'PASS engine contract (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineCompaniesTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db);
    // ag808 sin contacto desde antier, jur808 sin equipo, juan inactivo.
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND user_id=?', [$t, $o['ag808']['id']]);
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND user_id=?", [$t, $o['jur808']['id']]);
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, $o['juan']['id']]);
    $n = fn (string $sql): int => (int) $db->one($sql, [$t])['n'];
    $people = $n("SELECT COUNT(*) n FROM users WHERE tenant_id=? AND status='active'");
    $with = $n("SELECT COUNT(DISTINCT u.id) n FROM users u JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active' WHERE u.tenant_id=? AND u.status='active'");
    $zero = $n("SELECT COUNT(DISTINCT u.id) n FROM users u JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active' AND d.last_seen_at>=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE u.tenant_id=? AND u.status='active'");
    $read = fn (): array => expect(adminRequest($platform, 'GET', '/engine/companies'), 200, 'companies of the platform');
    $body = $read(); $mine = array_column($body['data'], null, 'id')[$tid] ?? null;
    check($mine !== null && $mine['people'] === $people && $mine['people_with_device'] === $with && $mine['sending_today'] === $zero && $with > 2 && $zero < $with && $with < $people,
        'people, with device and sending today ' . json_encode([$mine, $people, $with, $zero]));
    check($mine['companies'] === 2 && $mine['timezone'] === 'America/Bogota' && $mine['today'] === (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d'), 'internal companies and local day');
    check(in_array(Util::id($o['base']['firm_id']), array_column($mine['firms'], 'id'), true), 'firms of the company');
    check(!isset(array_column($body['data'], null, 'id')[AdminAuth::PLATFORM]) && $body['failed'] === [], 'the platform tenant is not a company');
    $db->run('UPDATE org_units SET active=FALSE WHERE tenant_id=? AND id=?', [$t, $o['bl']]);
    check(array_column($read()['data'], null, 'id')[$tid]['companies'] === 1, 'an inactive unit is not counted');
    $db->run('UPDATE tenants SET archived_at=UTC_TIMESTAMP(6) WHERE tenant_id=?', [$t]);
    check(!isset(array_column($read()['data'], null, 'id')[$tid]), 'an archived company is not listed');
    $db->run('UPDATE tenants SET archived_at=NULL WHERE tenant_id=?', [$t]);
    accessResetPreloginQuota();
    $client = accessAccount($db, $o, 'zafra', ['usuarios.ver', 'equipos.ver', 'reportes.ver'], AccessScope::all());
    check(adminRequest($client, 'GET', '/engine/companies')[0] === 403, 'a client account cannot read the engine');
    check(request('GET', '/engine/companies')[0] === 401, 'nor without a session');
    echo 'PASS engine companies (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function enginePeopleTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $admin = ['tenant' => $t] + $platform;
    $zone = new DateTimeZone('America/Bogota'); $today = (new DateTimeImmutable('now', $zone))->format('Y-m-d'); $next = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND user_id=?', [$t, $o['ag808']['id']]);
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND user_id=?", [$t, $o['jur808']['id']]);
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,'PC-viejo','4.0','test','test',1024,'[]',UTC_TIMESTAMP(6)-INTERVAL 5 DAY)", [$t, Util::bin(Util::uuid()), $o['zafra']['id']]);
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,'PC-nunca','4.0','test','test',1024,'[]',NULL)", [$t, Util::bin(Util::uuid()), $o['zafra']['id']]);
    // Uso de hoy de bl1; los demas, sin datos.
    $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $o['bl1']['id']])['id'];
    $db->run("INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through,window_active_seconds,unproductive_seconds,unclassified_seconds,sample_count)
        VALUES (?,?,?,?,3600,60,1800,28800,0,NULL,'engine-test','America/Bogota',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),3600,0,0,10)", [$t, $today, $o['bl1']['id'], $ua]);
    $device = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o['bl1']['id']])['id'];
    $db->run("INSERT INTO device_hardening_status (tenant_id,device_id,state,last_step,detail,reported_at) VALUES (?,?,'hardened','step_7','ok',UTC_TIMESTAMP(6))", [$t, $device]);

    $list = fn (string $q = ''): array => expect(adminRequest($platform, 'GET', "/engine/people?tenant_id=$tid$q"), 200, "people $q");
    $all = $list(); $by = array_column($all['data'], null, 'display_name');
    check([$by['ag808']['state'], $by['jur808']['state'], $by['bl1']['state']] === ['silent', 'no_device', 'sending'] && $by['jur808']['device'] === null && $by['jur808']['devices'] === 0, 'states ' . json_encode(array_column($all['data'], 'state', 'display_name')));
    check($by['zafra']['devices'] === 3 && $by['zafra']['device']['hostname'] === 'PC-zafra', 'one row per person, with the device seen last ' . json_encode($by['zafra']['device']));
    $active = (int) $db->one("SELECT COUNT(*) n FROM users WHERE tenant_id=? AND status='active'", [$t])['n'];
    check($all['counts']['total'] === $active && count($all['data']) === $active && array_sum(array_diff_key($all['counts'], ['after_hours' => 1])) === 2 * $active && $all['next_cursor'] === null && $all['failed'] === [], 'every active person once ' . json_encode($all['counts']));
    $states = array_column($all['data'], 'state'); $order = ['silent' => 0, 'no_device' => 1, 'sending' => 2]; $sorted = $states; usort($sorted, fn ($a, $b) => $order[$a] <=> $order[$b]);
    check($states === $sorted, 'those that do not send go first');
    foreach (['sending', 'silent', 'no_device'] as $state) { $x = $list("&state=$state"); check(count($x['data']) === $all['counts'][$state] && $x['counts'] === $all['counts'], "filter $state keeps the counts"); }
    // Uso de hoy: el mismo numero que la ficha; sin datos no es cero.
    check($by['bl1']['today']['reported'] === true && $by['bl1']['today']['active_seconds'] === 3600 && $by['bl1']['hardening'] === ['state' => 'hardened', 'last_step' => 7] && $by['ag808']['hardening'] === null, 'use of today and hardening ' . json_encode($by['bl1']));
    check($by['ag808']['today'] === ['day' => $today, 'reported' => false, 'active_seconds' => null, 'productivity_percent' => null], 'no data is not zero ' . json_encode($by['ag808']['today']));
    foreach ($all['data'] as $p) {
        $totals = expect(adminRequest($admin, 'GET', "/users/{$p['id']}/activity?from=$today&to=$next"), 200, 'activity of today')['totals'];
        // La jornada transcurrida avanza entre las dos lecturas: se admite ese segundo.
        check(abs(($p['today']['productivity_percent'] ?? -1) - ($totals['productivity_percent'] ?? -1)) <= 0.02 && ($p['today']['active_seconds'] ?? 0) === $totals['active_seconds'], 'same numbers as the person page: ' . $p['display_name']);
    }
    // Fuera de horario ayer: el mismo tiempo de la ficha (tambien en festivo), marcado desde una hora; hoy no cuenta.
    $y = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
    $ayer = function (string $k, ?int $after, int $work, int $expected, string $day) use ($db, $t, $o): void {
        $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $o[$k]['id']])['id'];
        $db->run("INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through,window_active_seconds,unproductive_seconds,unclassified_seconds,sample_count,work_hours_active_seconds,lunch_active_seconds,after_hours_active_seconds)
            VALUES (?,?,?,?,9000,0,0,?,0,NULL,'engine-test','America/Bogota',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),9000,0,0,10,?,?,?) ON DUPLICATE KEY UPDATE after_hours_active_seconds=VALUES(after_hours_active_seconds)", [$t, $day, $o[$k]['id'], $ua, $expected, $after === null ? null : $work, $after === null ? null : 0, $after]);
    };
    $ayer('bl2', 3600, 5400, 28800, $y); $ayer('zafra', 3599, 5400, 28800, $y); $ayer('juan', null, 0, 28800, $y); $ayer('bl1', 9000, 0, 28800, $today);
    $cal = Util::bin(Util::uuid()); $db->run("INSERT INTO holiday_calendars (tenant_id,id,name,country_code,is_default,active) VALUES (?,?,'Prueba','CO',FALSE,TRUE)", [$t, $cal]); $db->run("INSERT INTO holidays (tenant_id,id,day,name,calendar_id) VALUES (?,?,?,'Festivo',?)", [$t, Util::bin(Util::uuid()), $y, $cal]);
    $db->run('UPDATE users SET holiday_calendar_id=? WHERE tenant_id=? AND id=?', [$cal, $t, $o['coord2']['id']]); $ayer('coord2', 600, 3300, 0, $y);
    $x = $list(); $ah = array_map(fn ($p) => [$p['after_hours']['seconds'], $p['after_hours']['marked']], array_column($x['data'], null, 'display_name'));
    check($ah['bl2'] === [3600, true] && $ah['zafra'] === [3599, false] && $ah['juan'] === [null, false] && $ah['bl1'] === [null, false] && $ah['coord2'] === [3900, true] && $x['data'][0]['after_hours']['day'] === $y, 'after hours of yesterday, marked from one hour ' . json_encode($ah));
    foreach (['bl2', 'zafra', 'juan', 'coord2'] as $k) { check(expect(adminRequest($admin, 'GET', '/users/' . Util::id($o[$k]['id']) . "/activity?from=$y&to=$today"), 200, 'activity of yesterday')['totals']['after_hours_active_seconds'] === $ah[$k][0], "same after hours as the person page: $k"); }
    // El uso de hoy se mide hasta este segundo (ActivityCalendar corta lo esperado en la hora actual), asi que cambia entre dos lecturas: aqui no se compara.
    $sinHoy = fn (array $d): array => array_map(fn (array $p): array => array_diff_key($p, ['today' => 1]), $d);
    $f = $list('&after_hours=true'); check($x['counts']['after_hours'] === 2 && array_column($f['data'], 'display_name') === ['bl2', 'coord2'] && $f['counts'] === $x['counts'] && $sinHoy($list('&after_hours=false')['data']) === $sinHoy($x['data']), 'filter after hours keeps the counts');
    // Busqueda por persona y por equipo, con comodines literales.
    check(array_column($list('&q=PC-bl1')['data'], 'display_name') === ['bl1'] && array_column($list('&q=BL2')['data'], 'display_name') === ['bl2'], 'search by device and by name');
    check($list('&q=' . rawurlencode('%'))['data'] === [] && $list('&q=' . rawurlencode('_'))['data'] === [] && $list('&q=' . rawurlencode('='))['data'] === [], 'wildcards are literal');
    check($list('&q=PC-viejo')['data'][0]['device']['hostname'] === 'PC-zafra', 'search by any device, shown with the newest one');
    // Firma y persona: exigen empresa, y deben ser de ella.
    $get = fn (string $path): array => adminRequest($platform, 'GET', $path);
    check($get('/engine/people?firm_id=' . Util::id($o['base']['firm_id']))[0] === 422 && $get('/engine/people?user_id=' . Util::id($o['bl1']['id']))[0] === 422, 'firm or person without company: 422');
    $other = secondTenant($db);
    check($get("/engine/people?tenant_id=$tid&firm_id=" . Util::id($other['firm_id']))[0] === 404 && $get("/engine/people?tenant_id=" . AdminAuth::PLATFORM)[0] === 404 && $get('/engine/people?tenant_id=' . Util::uuid())[0] === 404, 'firm or company that is not: 404');
    check($list('&user_id=' . Util::id($other['id']))['data'] === [], 'a person of another company is not found');
    $one = $list('&user_id=' . Util::id($o['bl1']['id']))['data'];
    check(count($one) === 1 && $one[0]['site']['name'] === 'Tequendama' && $one[0]['company']['name'] === 'BilingueLaw' && $one[0]['area']['name'] === 'Agentes de servicio' && $one[0]['firm']['id'] === Util::id($o['base']['firm_id']), 'one person with its place');
    check(count($list('&firm_id=' . Util::id($o['base']['firm_id']))['data']) === $active, 'filter by firm');
    // Paginas: no repiten ni pierden a nadie, aunque la ultima persona mostrada deje de estar activa; el cursor es de esos filtros.
    $a = $list('&limit=3'); $seen = array_column($a['data'], 'id');
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, Util::bin($seen[2])]);
    for ($cursor = $a['next_cursor']; $cursor !== null; $cursor = $x['next_cursor']) { $x = $list('&limit=3&cursor=' . rawurlencode($cursor)); array_push($seen, ...array_column($x['data'], 'id')); }
    sort($seen); $ids = array_column($all['data'], 'id'); sort($ids);
    check($seen === $ids, 'pages neither repeat nor lose anybody');
    check($get("/engine/people?tenant_id=$tid&limit=3&state=sending&cursor=" . rawurlencode($a['next_cursor']))[0] === 404 && $get("/engine/people?tenant_id=$tid&limit=51")[0] === 422, 'cursor of other filters rejected, 50 at most');
    // Todas las empresas a la vez, y solo para la plataforma.
    $tenants = []; for ($cursor = ''; $cursor !== null; $cursor = $x['next_cursor']) { $x = expect($get('/engine/people' . ($cursor === '' ? '' : '?cursor=' . rawurlencode($cursor))), 200, 'all companies'); foreach ($x['data'] as $p) { $tenants[$p['tenant_id']] = true; } }
    check(isset($tenants[$tid], $tenants[Util::id($other['tenant_id'])]) && !isset($tenants[AdminAuth::PLATFORM]), 'several companies in one list');
    accessResetPreloginQuota();
    check(adminRequest(accessAccount($db, $o, 'bl1', ['usuarios.ver'], AccessScope::all()), 'GET', '/engine/people')[0] === 403, 'client account: 403');
    echo 'PASS engine people (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineFunctionsTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $platform = ['tenant' => $t] + sharedPlatform($db);
    $device = fn (string $key) => $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$key]['id']])['id'];
    $rule = fn (string $kind, string $effect, array $targets) => ['id' => Util::uuid(), 'kind' => $kind, 'effect' => $effect, 'targets' => $targets, 'schedule_id' => null, 'priority' => 0];
    $policy = fn (string $name, string $type, string $target, array $rules) => expect(adminRequest($platform, 'POST', '/policies', ['name' => $name, 'target_type' => $type, 'target_id' => Util::id($target), 'enabled' => true, 'rules' => $rules]), 201, $name);
    $report = fn (string $key, array $controls, string $ago = '1 HOUR') => $db->run("INSERT INTO security_reports (tenant_id,device_id,event_id,observed_at,report_hash,controls) VALUES (?,?,?,UTC_TIMESTAMP(6)-INTERVAL $ago,?,?)", [$t, $device($key), Util::bin(Util::uuid()), random_bytes(32),
        Util::json(array_map(fn ($id, $x) => ['control_id' => $id, 'state' => $x[0], 'error_code' => $x[1] ?? null], array_keys($controls), $controls))]);
    $read = fn (string $key): array => expect(adminRequest($platform, 'GET', '/users/' . Util::id($o[$key]['id']) . '/functions'), 200, "functions of $key");
    $of = fn (string $key): array => array_map(fn ($x) => [$x['state'], $x['decided_by'], $x['reason']], array_column($read($key)['functions'], null, 'code'));
    $detail = fn (string $key, string $code): array => array_column($read($key)['functions'], null, 'code')[$code]['detail'];
    $sent = fn (string $key) => $db->run('UPDATE devices SET policy_version=COALESCE((SELECT MAX(policy_version) FROM effective_policies e WHERE e.tenant_id=devices.tenant_id AND e.device_id=devices.id),0) WHERE tenant_id=? AND user_id=?', [$t, $o[$key]['id']]);

    $policy('Bloqueo general', 'tenant', $t, [$rule('web', 'deny', ['facebook.com', 'youtube.com']), $rule('installation', 'deny', ['*'])]);
    $policy('Sede sin USB', 'site', $o['med'], [$rule('usb', 'deny', ['*'])]);
    $policy('Juan ve Facebook', 'user', $o['juan']['id'], [$rule('web', 'allow', ['facebook.com'])]);
    $all = ['WebEnforcer' => ['applied'], 'UsbEnforcer' => ['applied'], 'DownloadEnforcer' => ['applied'], 'InstallEnforcer' => ['unknown', 'audit_not_blocking'], 'LocalAccountHardening' => ['unknown', 'waiting_panel'], 'Location' => ['unknown', 'disabled']];
    foreach (['juan', 'ag808', 'bl1', 'zafra', 'coord2'] as $key) { $report($key, $all); (new Keeper\PolicyCompiler($db))->recompile(Util::id($device($key)), Util::id($t)); $sent($key); }
    $f = $of('juan');
    check(array_keys($f) === Keeper\PersonFunctions::SHOWN, 'every function of the page, in order');
    check($f['productividad'] === ['working', 'plan', 'ok'] && $f['web'] === ['working', 'rule', 'applied'] && $f['usb'] === ['inactive', 'nobody', 'no_rule'] && $f['instalaciones'] === ['partial', 'keeper', 'only_warns'], 'juan ' . json_encode($f));
    check($detail('juan', 'web') === ['rule_scope' => 'tenant', 'blocked' => 1, 'allowed' => 1], 'company rule, one exception ' . json_encode($detail('juan', 'web')));
    check($of('ag808')['usb'] === ['working', 'rule', 'applied'] && $detail('ag808', 'usb') === ['rule_scope' => 'site', 'rule_target' => 'Medellín 808', 'blocked' => 1, 'allowed' => 0], 'site rule, with its name');
    check($f['endurecimiento'] === ['inactive', 'admin', 'waiting_order'] && $f['ubicacion'] === ['inactive', 'nobody', 'no_rule'] && $f['puertas'] === ['partial', 'source', 'no_pass'] && $f['ausencias'] === ['failing', 'source', 'none_received'], 'hardening, location, doors and absences');
    // Regla nueva que el equipo no tiene; control fallido y no soportado; el ultimo reporte manda sobre uno viejo.
    $policy('Otra', 'site', $o['med'], [$rule('download', 'deny', ['*'])]);
    (new Keeper\PolicyCompiler($db))->recompile(Util::id($device('ag808')), Util::id($t));
    check($of('ag808')['descargas'] === ['partial', 'agent', 'rule_pending'], 'rule not yet received by the device');
    $report('ag808', ['UsbEnforcer' => ['failed', 'X'], 'WebEnforcer' => ['unsupported']] + $all, '10 MINUTE'); $report('ag808', $all, '3 HOUR');
    $f = $of('ag808');
    check($f['usb'] === ['failing', 'windows', 'control_failed'] && $f['web'] === ['failing', 'windows', 'control_unsupported'], 'newest report wins ' . json_encode([$f['usb'], $f['web']]));
    check($of('jur808')['web'] === ['partial', 'agent', 'no_report'] && $of('jur808')['ubicacion'] === ['inactive', 'agent', 'no_report'], 'device without reports');
    $report('jur808', array_diff_key($all, ['Location' => 1]));
    check($of('jur808')['ubicacion'] === ['inactive', 'agent', 'agent_old'], 'agent without location');
    // Endurecimiento: el paso llega como texto.
    foreach ([['hardened', 'step_7', ['working', 'admin', 'done'], 7], ['pending', 'step_4', ['partial', 'admin', 'in_progress'], 4], ['recovery_required', 'step_3', ['failing', 'windows', 'recovery_required'], 3], ['none', 'step_0', ['inactive', 'admin', 'waiting_order'], 0]] as [$state, $step, $expected, $n]) {
        $db->run('INSERT INTO device_hardening_status (tenant_id,device_id,state,last_step,detail,reported_at) VALUES (?,?,?,?,NULL,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE state=VALUES(state),last_step=VALUES(last_step)', [$t, $device('bl1'), $state, $step]);
        check($of('bl1')['endurecimiento'] === $expected && $detail('bl1', 'endurecimiento') === ['last_step' => $n], "hardening $state");
    }
    $db->run("UPDATE device_hardening_status SET state='hardened',last_step='step_7' WHERE tenant_id=? AND device_id=?", [$t, $device('bl1')]);
    $report('bl1', ['LocalAccountHardening' => ['unknown', 'pending_logoff']] + $all, '1 MINUTE');
    check($of('bl1')['endurecimiento'] === ['partial', 'person', 'pending_logoff'], 'hardened but the person has not signed out');
    // Puerta y ausencia.
    $door = Util::bin(Util::uuid());
    $db->run("INSERT INTO doors (tenant_id,id,site_id,name,source_ref) VALUES (?,?,?,'Puerta','engine-door')", [$t, $door, $o['teq']]);
    $db->run("INSERT INTO check_ins (tenant_id,id,event_id,source_identity,user_id,door_id,site_id,source,direction,occurred_at,body_hash) VALUES (?,?,?,'engine',?,?,?,'door','in','2026-11-20 13:00:00',?)", [$t, Util::bin(Util::uuid()), Util::bin(Util::uuid()), $o['juan']['id'], $door, $o['teq'], random_bytes(32)]);
    $db->run("INSERT INTO absences (tenant_id,id,user_id,kind,starts_at,ends_at) VALUES (?,?,?,'permiso','2026-11-20','2026-11-21')", [$t, Util::bin(Util::uuid()), $o['bl2']['id']]);
    check($of('juan')['puertas'] === ['working', 'source', 'ok'] && str_starts_with($detail('juan', 'puertas')['last_at'], '2026-11-20T13:00:00') && $of('juan')['ausencias'] === ['working', 'source', 'ok'], 'door pass and absences received');
    // Equipo callado, sin equipo, excluida, fuera del plan y sin contratar: el orden de lo que corta.
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 3 DAY WHERE tenant_id=? AND user_id=?', [$t, $o['zafra']['id']]);
    check($of('zafra')['productividad'] === ['partial', 'agent', 'silent'] && isset($detail('zafra', 'productividad')['last_at']), 'silent device');
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND user_id=?", [$t, $o['bl2']['id']]);
    $f = $of('bl2');
    check($f['productividad'] === ['inactive', 'agent', 'no_device'] && $f['web'] === ['inactive', 'agent', 'no_device'] && $f['puertas'] === ['partial', 'source', 'no_pass'], 'without device; doors do not depend on it');
    $db->run("UPDATE users SET monitoring_override='excluded' WHERE tenant_id=? AND id=?", [$t, $o['coord2']['id']]);
    check($of('coord2')['productividad'] === ['inactive', 'person', 'not_monitored'] && $read('coord2')['monitoring'] === 'excluded', 'not monitored');
    $pt = Util::bin(AdminAuth::PLATFORM); $plan = Util::bin(Util::uuid()); $name = 'Motor ' . substr(Util::uuid(), 0, 8);
    $db->run('INSERT INTO person_plans (tenant_id,id,name) VALUES (?,?,?)', [$pt, $plan, $name]);
    $db->run("INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,'productividad')", [$pt, $plan]);
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$pt, $plan, $t, $o['coord2']['id']]);
    check($of('coord2')['web'] === ['inactive', 'plan', 'not_in_plan'] && $detail('coord2', 'web') === ['plan_name' => $name] && $read('coord2')['plan']['name'] === $name, 'not in the plan, before monitoring');
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='web'", [$t]);
    check($of('coord2')['web'] === ['inactive', 'client', 'not_contracted'], 'not contracted, before the plan');
    // Datos de la persona.
    $db->run("UPDATE schedules SET lunch_start_local='12:30:00',lunch_end_local='13:30:00' WHERE tenant_id=? AND id=?", [$t, $o['base']['schedule_id']]);
    $p = $read('ag808');
    check($p['boss'] === ['id' => Util::id($o['coord2']['id']), 'name' => 'coord2'] && $read('coord2')['boss'] === null, 'boss');
    check($p['schedule']['days'] === [1, 2, 3, 4, 5, 6, 7] && [$p['schedule']['start_local'], $p['schedule']['end_local'], $p['schedule']['lunch_start_local'], $p['schedule']['lunch_end_local'], $p['schedule']['margin_minutes']] === ['08:00', '17:00', '12:30', '13:30', 15], 'schedule ' . json_encode($p['schedule']));
    $db->run("INSERT INTO punctuality_margins (tenant_id,from_day,minutes) VALUES (?,'2026-01-01',7)", [$t]);
    check($read('ag808')['schedule']['margin_minutes'] === 7, 'margin of the company');
    // Permisos: otra empresa, cuenta de cliente y sin sesion. Nada de esto escribe.
    $other = secondTenant($db);
    check(adminRequest($platform, 'GET', '/users/' . Util::id($other['id']) . '/functions')[0] === 404, 'person of another company: 404');
    accessResetPreloginQuota();
    check(adminRequest(accessAccount($db, $o, 'bl1', ['usuarios.ver', 'reglas.ver'], AccessScope::all()), 'GET', '/users/' . Util::id($o['juan']['id']) . '/functions')[0] === 403 && !Portal::allowed('GET', '/users/{id}/functions'), 'client account: 403, and not in the Portal');
    $db->run('INSERT INTO admin_policy_recompiles (tenant_id) VALUES (?) ON DUPLICATE KEY UPDATE revision=revision+1', [$t]);
    $read('juan');
    check((bool) $db->one('SELECT 1 x FROM admin_policy_recompiles WHERE tenant_id=?', [$t]), 'reading does not compile pending rules');
    $db->run('DELETE FROM admin_policy_recompiles WHERE tenant_id=?', [$t]);
    $db->run('UPDATE person_plans SET active=FALSE WHERE tenant_id=? AND id=?', [$pt, $plan]);
    echo 'PASS engine functions (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineDeliveryTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $platform = ['tenant' => $t] + sharedPlatform($db);
    $read = fn (string $key): array => expect(adminRequest($platform, 'GET', '/users/' . Util::id($o[$key]['id']) . '/delivery'), 200, "delivery of $key")['data'];
    $of = fn (string $key): array => array_map(fn ($x) => [$x['state'], $x['reason']], array_column($read($key), null, 'code'));
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND user_id=?", [$t, $o['jur808']['id']]);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 3 DAY WHERE tenant_id=? AND user_id=?', [$t, $o['ag808']['id']]);
    foreach (['bl1', 'jur808', 'ag808'] as $key) {
        foreach ($read($key) as $x) {
            check($x['state'] === 'not_delivered' ? $x['route'] === null : Portal::allowed('GET', $x['route']), "$key: the row matches the list of the Portal: " . $x['code']);
        }
    }
    $f = $of('bl1');
    check($f['activity'] === ['delivered', 'every_10_min'] && $f['device'] === ['delivered', 'now'] && $f['security'] === ['no_data', 'no_report'] && $f['doors'] === ['no_data', 'no_pass'] && $f['absences'] === ['missing', 'none_received'] && $f['plan'] === ['delivered', 'now'], 'sending ' . json_encode($f));
    check($of('ag808')['activity'] === ['no_data', 'silent'] && $of('ag808')['device'] === ['delivered', 'now'], 'silent: no data, the device is still delivered');
    check($of('jur808')['activity'] === ['no_data', 'no_device'] && $of('jur808')['device'] === ['not_delivered', 'no_device'] && $of('jur808')['security'] === ['no_data', 'no_device'], 'without device');
    $device = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o['bl1']['id']])['id'];
    $db->run("INSERT INTO security_reports (tenant_id,device_id,event_id,observed_at,report_hash,controls) VALUES (?,?,?,UTC_TIMESTAMP(6),?,'[]')", [$t, $device, Util::bin(Util::uuid()), random_bytes(32)]);
    $db->run("INSERT INTO absences (tenant_id,id,user_id,kind,starts_at,ends_at) VALUES (?,?,?,'permiso','2026-11-20','2026-11-21')", [$t, Util::bin(Util::uuid()), $o['bl2']['id']]);
    check($of('bl1')['security'] === ['delivered', 'hourly'] && $of('bl1')['absences'] === ['delivered', 'now'], 'with report and absences');
    // Lo que dice «se entrega» es lo mismo que recibe una cuenta del Portal, campo por campo.
    accessResetPreloginQuota();
    $a = accessAccount($db, $o, 'zafra', ['usuarios.ver', 'reportes.ver', 'equipos.ver'], AccessScope::all());
    $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$t, $o['zafra']['id']]);
    $token = expect(portalLogin($a['email'], $a['password']), 200, 'portal login')['access_token'];
    $path = '/users/' . Util::id($o['bl1']['id']) . '/activity?from=2026-09-10&to=2026-09-11';
    $panel = expect(adminRequest($platform, 'GET', $path), 200, 'panel activity'); $portal = expect(portalRequest('GET', $path, null, $token), 200, 'portal activity');
    check($panel['totals'] === $portal['totals'] && $panel['data'] === $portal['data'] && $panel['totals']['active_seconds'] > 0, 'the Portal receives the same numbers');
    $other = secondTenant($db);
    check(adminRequest($platform, 'GET', '/users/' . Util::id($other['id']) . '/delivery')[0] === 404 && adminRequest($a, 'GET', '/users/' . Util::id($o['bl1']['id']) . '/delivery')[0] === 403, 'another company 404, client account 403');
    echo 'PASS engine delivery (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineWindowClassesTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = ['tenant' => $t] + sharedPlatform($db); $person = $o['ag808']; $uid = Util::id($person['id']);
    $zone = new DateTimeZone('America/Bogota'); $utc = new DateTimeZone('UTC');
    $day = (new DateTimeImmutable('yesterday', $zone))->format('Y-m-d'); $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    foreach (['chrome' => 'productive', 'brave' => 'unproductive', 'site:Gestión Ágil' => 'neutral', 'Wave' => 'productive', 'zoom' => 'unproductive'] as $k => $c) { expect(adminRequest($platform, 'PUT', '/app-classification', ['key' => $k, 'category' => $c]), 200, "classify $k"); }
    expect(adminRequest($platform, 'POST', '/app-classification/overrides', ['key' => 'Wave', 'category' => 'unproductive', 'area_id' => Util::id($o['agentes']), 'position_id' => null]), 200, 'area exception');
    expect(adminRequest($platform, 'POST', '/app-classification/overrides', ['key' => 'Zoom', 'category' => 'neutral', 'area_id' => null, 'position_id' => Util::id($o['base']['position_id'])]), 200, 'position exception');
    // [proceso, sitio, segundos, categoria, quien]; los nombres varian en mayusculas y tildes respecto del catalogo.
    $cases = [['chrome', null, 10, 'productive', 'company'], ['CHROME', 'Gmail', 20, 'productive', 'base'], ['chrome', 'Sitio nuevo', 40, 'productive', 'browser'], ['chrome', Keeper\Ingest::UNKNOWN_SITE, 80, 'productive', 'browser'],
        ['brave', Keeper\Ingest::UNKNOWN_SITE, 160, 'unproductive', 'browser'], ['chrome', 'gestion agil', 320, 'neutral', 'company'], ['wave', null, 640, 'unproductive', 'area'], ['ZOOM', null, 1280, 'neutral', 'position'],
        ['WINWORD', null, 2560, 'productive', 'base'], ['programa raro', null, 5120, 'unclassified', 'nobody'], ['Keeper.Session', null, 300, 'system', 'base'], ['opera', 'Otro sitio', 600, 'neutral', 'browser']];
    $device = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $person['id']])['id']; $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $person['id']])['id'];
    $da = Util::bin(Util::uuid()); $db->run("INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,'2026-09-01','engine')", [$t, $da, $device, $person['id']]);
    $at = new DateTimeImmutable("$day 06:00", $zone);
    foreach ($cases as [$process, $site, $seconds]) {
        $from = $at->setTimezone($utc); $at = $at->modify("+$seconds seconds"); $to = $at->setTimezone($utc);
        $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,site,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,0,?)',
            [$t, $device, Util::bin(Util::uuid()), $person['id'], $da, $ua, $from->format('Y-m-d'), $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), $process, $site, $seconds, random_bytes(32)]);
    }
    $db->run('INSERT INTO rollup_days (tenant_id,day) VALUES (?,?) ON DUPLICATE KEY UPDATE dirty=TRUE,input_revision=input_revision+1,finalized_at=NULL', [$t, $day]);
    for ($i = 0; $i < 10 && (new Keeper\ProductivityWorker($db))->run($tid, 40, 60)['days'] > 0; $i++) {}
    $path = "/users/$uid/windows?from=$day&to=$next";
    $plain = expect(adminRequest($platform, 'GET', $path), 200, 'windows as before'); $rows = expect(adminRequest($platform, 'GET', "$path&classes=true"), 200, 'windows with classes')['data'];
    check(!array_filter($plain['data'], fn ($r) => isset($r['category']) || isset($r['category_source'])) && array_map(fn ($r) => array_diff_key($r, ['category' => 1, 'category_source' => 1]), $rows) === $plain['data'], 'without the parameter nothing changes');
    foreach ($cases as [$process, $site, $seconds, $category, $source]) {
        $r = array_values(array_filter($rows, fn ($x) => strcasecmp($x['process_name'], $process) === 0 && $x['site'] === $site));
        check(count($r) === 1 && $r[0]['active_seconds'] === $seconds && [$r[0]['category'], $r[0]['category_source']] === [$category, $source], "$process / " . ($site ?? '-') . ' counts as ' . json_encode($r));
    }
    // Segundo por segundo con el calculo del dia (que no guarda las de sistema).
    $mine = []; foreach ($rows as $r) { if ($r['category'] !== 'system') { $mine[$r['category']] = ($mine[$r['category']] ?? 0) + $r['active_seconds']; } } ksort($mine);
    $calc = array_map('intval', array_column($db->run('SELECT category,SUM(active_seconds) s FROM episode_daily WHERE tenant_id=? AND day=? AND user_id=? GROUP BY category ORDER BY category', [$t, $day, $person['id']])->fetchAll(), 's', 'category')); ksort($calc);
    check($mine === $calc && count($calc) === 4, 'same seconds by category as the calculation ' . json_encode([$mine, $calc]));
    $s = $db->one('SELECT productive_seconds p,unproductive_seconds n,unclassified_seconds u FROM day_summary WHERE tenant_id=? AND day=? AND user_id=?', [$t, $day, $person['id']]);
    check([(int) $s['p'], (int) $s['n'], (int) $s['u']] === [$mine['productive'], $mine['unproductive'], $mine['unclassified']], 'and as the day summary');
    check(adminRequest($platform, 'GET', "$path&classes=si")[0] === 422, 'classes is true or false');
    echo 'PASS engine window classes (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineTests(Database $db): void
{
    engineContractTests();
    engineCompaniesTests($db);
    enginePeopleTests($db);
    engineFunctionsTests($db);
    engineDeliveryTests($db);
    engineWindowClassesTests($db);
}
