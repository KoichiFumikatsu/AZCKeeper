<?php
declare(strict_types=1);
use Keeper\{ApiError,Database,PersonScore,PortalKeys,ScoreSettings,Util};

/** Puntaje de la persona por la llave del Portal (docs/superpowers/specs/2026-11-30-puntaje-portal-design.md). */
function portalScoreTests(Database $db): void
{
    scoreSettingsTests($db);
    scoreFormulaTests();
    portalPersonLookupTests($db);
    portalScoreRouteTests($db);
    portalAreaScoreTests($db);
}

/** Comando de ajustes: salida y codigo de salida. */
function scoreCli(array $args): array
{
    $proc = proc_open(array_merge([PHP_BINARY, dirname(__DIR__) . '/config/score-settings.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($proc), $out];
}

function scoreSettingsTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $t = secondTenant($db)['tenant_id'];
    check(ScoreSettings::at(ScoreSettings::history($db, $t), '2026-11-30') === ScoreSettings::DEFAULTS, 'without rows the score uses 30/50/20 and 60');
    ScoreSettings::set($db, $t, '2026-12-01', 40, 40, 20, 45);
    $h = ScoreSettings::history($db, $t);
    check(ScoreSettings::at($h, '2026-11-30') === ScoreSettings::DEFAULTS, 'a change does not reach the days before it');
    check(ScoreSettings::at($h, '2026-12-01') === ['attendance_weight' => 40, 'productive_weight' => 40, 'punctuality_weight' => 20, 'late_limit_minutes' => 45], 'and rules from its date');
    ScoreSettings::set($db, $t, '2026-12-01', 30, 50, 20, 50);
    check(count(ScoreSettings::history($db, $t)) === 1 && ScoreSettings::at(ScoreSettings::history($db, $t), '2026-12-05')['late_limit_minutes'] === 50, 'the same date is replaced, not duplicated');
    foreach ([[50, 50, 10, 60, '2026-12-02'], [30, 50, 20, 0, '2026-12-02'], [30, 50, 20, 60, '2026-13-40']] as [$a, $p, $q, $l, $from]) {
        try { ScoreSettings::set($db, $t, $from, $a, $p, $q, $l); check(false, 'invalid settings are refused'); }
        catch (ApiError $e) { check($e->detail === 'invalid_score_settings', "settings $a/$p/$q/$l from $from are refused"); }
    }
    $tid = Util::id($t);
    [$rc, $out] = scoreCli(['set', "--tenant=$tid", '--from=2026-12-10', '--attendance=20', '--productive=60', '--punctuality=20', '--limit=60']);
    check($rc === 0, 'the server command saves settings ' . $out);
    [$rc, $out] = scoreCli(['show', "--tenant=$tid"]);
    check($rc === 0 && str_contains($out, '2026-12-10'), 'and shows them ' . $out);
    [$rc] = scoreCli(['set', "--tenant=$tid", '--from=2026-12-11', '--attendance=20', '--productive=60', '--punctuality=30', '--limit=60']);
    check($rc === 1, 'a bad sum fails in the command too');
    echo 'PASS score settings (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/**
 * Formula con filas como las de ActivityReports::readRows. Semana del 14 al 18 de septiembre de 2026, horario de 9 h:
 * 14 con equipo, 5 min tarde; 15 con equipo, 35 min tarde; 16 solo puerta, a tiempo; 17 de vacaciones; 18 sin nada.
 */
function scoreFormulaTests(): void
{
    $before = $GLOBALS['checks'];
    check(PersonScore::punctuality(10 * 60, 15, 60) === 1.0, 'up to the margin the day is on time');
    check(abs(PersonScore::punctuality(35 * 60, 15, 60) - 25 / 45) < 1e-9, '35 minutes late with margin 15 is 0.556');
    check(PersonScore::punctuality(60 * 60, 15, 60) === 0.0 && PersonScore::punctuality(90 * 60, 15, 60) === 0.0, 'from the limit on it is 0');
    check(PersonScore::punctuality(16 * 60, 15, 15) === 0.0 && PersonScore::punctuality(15 * 60, 15, 15) === 1.0, 'a limit not above the margin is all or nothing');
    $day = fn (string $d, int $workday, bool $measured, ?int $late, int $j = 0, int $p = 0, int $margin = 15, bool $arrived = true): array => ['day' => $d,
        'workday_seconds' => $workday, 'measured' => $measured, 'first_activity' => $arrived ? "$d 13:00:00" : null, 'late_seconds' => $late,
        'margin_minutes' => $margin, 'workday_expected_seconds' => $j, 'workday_productive_seconds' => $p, 'data_through' => "$d 22:00:00"];
    $rows = [$day('2026-09-14', 32400, true, 300, 32400, 16200), $day('2026-09-15', 32400, true, 2100, 32400, 16200), $day('2026-09-16', 32400, false, 0),
        $day('2026-09-17', 0, false, null, 0, 0, 15, false), $day('2026-09-18', 32400, false, null, 0, 0, 15, false)];
    $s = PersonScore::compute($rows, [], '2026-09-18');
    check($s['days'] === ['counted' => 4, 'attended' => 3], 'a day off does not count; a day without computer and door is not attended');
    check($s['attendance'] === ['achieved' => 3, 'expected' => 4, 'points' => 22.5, 'max' => 30], 'attendance is proportional');
    check($s['productive'] === ['achieved_seconds' => 32400, 'expected_seconds' => 97200, 'points' => 16.7, 'max' => 50], 'days with computer and days not attended enter productive time; the door-only day stays out');
    check($s['punctuality']['expected'] === 3 && $s['punctuality']['points'] === 17.0, 'punctuality averages the attended days ' . json_encode($s['punctuality']));
    check($s['total'] === 56.2 && $s['scaled'] === false && $s['settings'] === ['margin_minutes' => 15, 'limit_minutes' => 60], 'the total adds the three parts');
    // Caso del Portal: 1 dia de 20, al 100 % y a tiempo, sin puerta los otros 19: 24,0 y no 71,5. Faltar todo: 0, no vacio.
    $absent = fn (int $from, int $n): array => array_map(fn (int $i): array => $day(sprintf('2026-10-%02d', $i), 32400, false, null, 0, 0, 15, false), range($from, $from + $n - 1));
    check(PersonScore::compute(array_merge([$day('2026-10-01', 32400, true, 0, 32400, 32400)], $absent(2, 19)), [], '2026-10-20')['total'] === 24.0, 'coming 1 day of 20 lowers attendance and productive time');
    $s = PersonScore::compute($absent(1, 20), [], '2026-10-20');
    check($s['total'] === 0.0 && $s['productive']['points'] === 0.0, 'missing every day gives 0, not empty');
    // Ajustes con fecha: pesos del ultimo dia del periodo; el limite, dia por dia.
    $h = [['from_day' => '2026-09-15', 'attendance_weight' => 50, 'productive_weight' => 30, 'punctuality_weight' => 20, 'late_limit_minutes' => 35]];
    $s = PersonScore::compute($rows, $h, '2026-09-18');
    check($s['attendance']['points'] === 37.5 && $s['productive']['points'] === 10.0 && $s['punctuality']['points'] === 13.3 && $s['total'] === 60.8, 'weights of the last day, limit per day ' . json_encode($s));
    $s = PersonScore::compute([$rows[0]], $h, '2026-09-14');
    check($s['total'] === 75.0 && $s['attendance']['max'] === 30, 'a period before the change keeps the old weights');
    // Sin dias que cuenten: vacio, no 0. Solo dias con puerta: productivo vacio y el total suma asistencia y puntualidad.
    $s = PersonScore::compute([$rows[3]], [], '2026-09-17');
    check($s['total'] === null && $s['attendance']['points'] === null && $s['days']['counted'] === 0, 'no counted day gives an empty score');
    $s = PersonScore::compute([$rows[2]], [], '2026-09-16');
    check($s['productive']['points'] === null && $s['productive']['expected_seconds'] === 0 && $s['attendance']['points'] === 30.0 && $s['punctuality']['points'] === 20.0
        && $s['total'] === 100.0 && $s['scaled'] === true, 'door-only days on time: total scaled to 100 without productive time');
    // Tarde la mitad de las veces (una a tiempo, otra desde el limite): (30 + 10) / 50 * 100 = 80.
    $doors = [$day('2026-09-16', 32400, false, 0), $day('2026-09-17', 32400, false, 3600)];
    $s = PersonScore::compute($doors, [], '2026-09-17');
    check($s['total'] === 80.0 && $s['scaled'] === true, 'late half the time with door only scales to 80');
    // El divisor sigue a los pesos: con 50/30/20, (50 + 10) / 70 * 100 = 85.7.
    $w = ['from_day' => '2026-01-01', 'attendance_weight' => 50, 'productive_weight' => 30, 'punctuality_weight' => 20, 'late_limit_minutes' => 60];
    check(PersonScore::compute($doors, [$w], '2026-09-17')['total'] === 85.7, 'the divisor follows the weights');
    // Sin peso de asistencia ni de puntualidad no hay con que escalar: vacio y sin marca.
    $s = PersonScore::compute([$rows[2]], [['attendance_weight' => 0, 'productive_weight' => 100, 'punctuality_weight' => 0] + $w], '2026-09-16');
    check($s['total'] === null && $s['scaled'] === false, 'nothing to scale with: empty total');
    // Con datos del equipo y sin hora de llegada: asistido, fuera de la puntualidad. Margen -1 (antes de la primera fila) es 0.
    $s = PersonScore::compute([$day('2026-09-14', 32400, true, null, 32400, 0, 15, false)], [], '2026-09-14');
    check($s['days']['attended'] === 1 && $s['punctuality']['expected'] === 0 && $s['punctuality']['points'] === 0.0, 'attended without arrival time stays out of punctuality');
    check(PersonScore::compute([$day('2026-09-14', 32400, true, 60, 32400, 0, -1)], [], '2026-09-14')['punctuality']['points'] === 19.7, 'before the first company margin the tolerance is 0, as in the reports');
    echo 'PASS score formula (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Busqueda por numero de One: sin quien pide, solo id de Keeper, area y si esta activa. */
function portalPersonLookupTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Busqueda por One');
    $src = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext) VALUES (?,?,'One prueba','rest','')", [$t, $src]);
    $db->run("INSERT INTO data_domain_owners (tenant_id,domain,source_id) VALUES (?,'personas',?)", [$t, $src]);
    foreach (['juan' => 'emp-101', 'bl1' => 'emp-102', 'zafra' => 'emp-103'] as $k => $one) {
        $db->run("INSERT INTO entity_links (tenant_id,entity_type,entity_id,source_id,external_id,link_method) VALUES (?,'user',?,?,?,'manual')", [$t, $o[$k]['id'], $src, $one]);
    }
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, $o['bl1']['id']]);
    $noArea = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name,placeholder) VALUES (?,?,'area','Sin área',TRUE)", [$t, $noArea]);
    $db->run('UPDATE users SET area_id=? WHERE tenant_id=? AND id=?', [$noArea, $t, $o['zafra']['id']]);
    $find = fn (string $one, ?string $subject = null): array => portalKeyRequest($key, 'GET', '/people/by-one?one_id=' . $one, null, $subject);
    [$s, $j] = $find('emp-101');
    check($s === 200 && $j === ['id' => Util::id($o['juan']['id']), 'area' => ['id' => Util::id($o['agentes']), 'name' => 'Agentes de servicio'], 'active' => true], 'a One number gives the Keeper id, area and active ' . json_encode($j));
    check($find('emp-102')[1]['active'] === false, 'an inactive person is found and marked inactive');
    check($find('emp-103')[1]['area'] === null, 'a person in "Sin área" has no area');
    check($find('emp-999')[0] === 404, 'an unknown number is 404');
    check($find('juan')[0] === 422, 'a number that is not emp-N is 422');
    check(($find('emp-101', 'person=' . Util::id($o['juan']['id']))[1]['detail'] ?? null) === 'subject_not_allowed', 'the lookup goes without a name');
    $rows = $db->run("SELECT http_status,target_user_id,subject_kind,outcome FROM portal_requests WHERE tenant_id=? AND key_id=? AND operation='lookupPortalPerson' ORDER BY at", [$t, Util::bin($key['id'])])->fetchAll();
    check(count($rows) === 4 && $rows[0]['target_user_id'] === $o['juan']['id'] && $rows[0]['subject_kind'] === null
        && (int) $rows[3]['http_status'] === 404 && $rows[3]['outcome'] === 'denied' && $rows[3]['target_user_id'] === null, 'found and not found are logged ' . json_encode(array_column($rows, 'http_status')));
    // Aislamiento: el mismo tipo de numero en otra empresa, o en una fuente que no es la duena de 'personas', no se encuentra.
    $other = secondTenant($db); $ot = $other['tenant_id']; $osrc = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext) VALUES (?,?,'One otra empresa','rest','')", [$ot, $osrc]);
    $db->run("INSERT INTO data_domain_owners (tenant_id,domain,source_id) VALUES (?,'personas',?)", [$ot, $osrc]);
    $db->run("INSERT INTO entity_links (tenant_id,entity_type,entity_id,source_id,external_id,link_method) VALUES (?,'user',?,?,'emp-201','manual')", [$ot, $other['id'], $osrc]);
    check($find('emp-201')[0] === 404, 'a number of another company is not found');
    $stray = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext) VALUES (?,?,'Otra fuente','rest','')", [$t, $stray]);
    $db->run("INSERT INTO entity_links (tenant_id,entity_type,entity_id,source_id,external_id,link_method) VALUES (?,'user',?,?,'emp-301','manual')", [$t, $o['bl2']['id'], $stray]);
    check($find('emp-301')[0] === 404, 'a number from a source that does not own people is not found');
    echo 'PASS portal person lookup (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/**
 * Semana del 14 al 18 de septiembre de 2026 de una persona de accessOrg (horario 8:00-17:00 de Bogota, todos los dias):
 * 14 y 15 con datos del equipo, llegada a las 8:05 y a las 8:35, 4,5 h productivas cada dia; 16 solo con puerta a las
 * 8:00; 17 de vacaciones todo el dia; 18 sin nada.
 */
function scoreFixture(Database $db, array $o, string $who): void
{
    $t = $o['tenant']; $u = $o[$who]['id'];
    $a = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=? ORDER BY starts_at DESC LIMIT 1', [$t, $u])['id'];
    foreach (['2026-09-14' => '13:05:00', '2026-09-15' => '13:35:00'] as $day => $first) {
        $db->run("INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through,first_activity)
            VALUES (?,?,?,?,28800,600,16200,32400,90,50,'score-test','America/Bogota',?,?,?)", [$t, $day, $u, $a, "$day 23:00:00", "$day 23:00:00", "$day $first"]);
    }
    $door = Util::bin(Util::uuid());
    $db->run("INSERT INTO doors (tenant_id,id,site_id,name,source_ref) VALUES (?,?,?,'Puerta puntaje',?)", [$t, $door, $o[$who]['site_id'], 'score-' . bin2hex($u)]);
    $cid = Util::bin(Util::uuid());
    $db->run("INSERT INTO check_ins (tenant_id,id,event_id,source_identity,user_id,door_id,site_id,source,direction,occurred_at,body_hash) VALUES (?,?,?,'test:score',?,?,?,'door','in','2026-09-16 13:00:00',?)",
        [$t, $cid, $cid, $u, $door, $o[$who]['site_id'], random_bytes(32)]);
    $db->run("INSERT INTO absences (tenant_id,id,user_id,kind,starts_at,ends_at) VALUES (?,?,?,'vacaciones','2026-09-17 05:00:00','2026-09-18 05:00:00')", [$t, Util::bin(Util::uuid()), $u]);
}

/** GET /score con la llave a nombre de la persona. */
function portalScoreRouteTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Puntaje');
    scoreFixture($db, $o, 'juan');
    $me = 'person=' . Util::id($o['juan']['id']);
    $week = '/score?from=2026-09-14&to=2026-09-19';
    [$s, $j] = portalKeyRequest($key, 'GET', $week, null, $me);
    check($s === 200 && $j['total'] === 56.2 && $j['days'] === ['counted' => 4, 'attended' => 3], 'the person gets her score ' . json_encode($j));
    check(array_keys($j) === ['period', 'days', 'total', 'scaled', 'attendance', 'productive', 'punctuality', 'settings', 'data_through', 'key'], 'only the score: no windows, apps or arrival times');
    check(preg_match('/^[0-9a-f]{32}$/D', $j['key']) === 1 && !str_contains($j['key'], bin2hex($o['juan']['id'])), 'the score carries an opaque key');
    check(portalKeyRequest($key, 'GET', '/score?from=2026-09-01&to=2026-09-10', null, $me)[1]['key'] === $j['key'], 'the key is stable across periods');
    check($j['period'] === ['from' => '2026-09-14', 'to' => '2026-09-19'] && $j['settings'] === ['margin_minutes' => 15, 'limit_minutes' => 60], 'the tolerance is the company margin');
    // El margen de la empresa manda: con 40 minutos, llegar 35 tarde ya no resta.
    $db->run("INSERT INTO punctuality_margins (tenant_id,from_day,minutes) VALUES (?,'2026-09-01',40)", [$t]);
    check((float) portalKeyRequest($key, 'GET', $week, null, $me)[1]['punctuality']['points'] === 20.0, 'a wider company margin changes the score too');
    $db->run('DELETE FROM punctuality_margins WHERE tenant_id=?', [$t]);
    // Periodo: to excluido, hasta 62 dias; los dias futuros no cuentan.
    check((portalKeyRequest($key, 'GET', '/score?from=2026-09-14&to=2026-11-16', null, $me)[1]['detail'] ?? null) === 'invalid_period', '63 days is too long');
    check(portalKeyRequest($key, 'GET', '/score?from=2026-09-14&to=2026-11-15', null, $me)[0] === 200, '62 days is allowed');
    check((portalKeyRequest($key, 'GET', '/score?from=2026-09-14&to=2026-09-14', null, $me)[1]['detail'] ?? null) === 'invalid_period', 'an empty period is refused');
    $zone = new DateTimeZone($db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$t])['timezone']);
    $tomorrow = (new DateTimeImmutable('tomorrow', $zone))->format('Y-m-d'); $later = (new DateTimeImmutable($tomorrow))->modify('+5 days')->format('Y-m-d');
    $future = portalKeyRequest($key, 'GET', "/score?from=$tomorrow&to=$later", null, $me)[1];
    check($future['total'] === null && $future['days']['counted'] === 0, 'future days do not count');
    // Solo la persona: ni firma ni jefe; el panel no tiene esta ruta.
    check((portalKeyRequest($key, 'GET', $week, null, 'firm=' . Util::id($o['base']['firm_id']))[1]['detail'] ?? null) === 'subject_route', 'a firm does not ask for a score');
    check((portalKeyRequest($key, 'GET', $week, null, 'boss=' . Util::id($o['coord2']['id']))[1]['detail'] ?? null) === 'subject_route', 'nor a boss');
    $platform = adminFixture($db, [], [], true); $platform['tenant'] = $t;
    check(adminRequest($platform, 'GET', $week)[0] === 404, 'the panel has no score');
    $log = $db->run("SELECT subject_kind,outcome FROM portal_requests WHERE tenant_id=? AND key_id=? AND operation='getPersonScore'", [$t, Util::bin($key['id'])])->fetchAll();
    check(count(array_filter($log, static fn ($x) => $x['subject_kind'] === 'person' && $x['outcome'] === 'delivered')) === 5, 'each score request is logged');
    echo 'PASS portal score route (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** GET /score/area: nombre y total de las personas activas del area de quien pide, de todas las firmas. */
function portalAreaScoreTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Area');
    scoreFixture($db, $o, 'juan');
    portalKeyMoveToNewFirm($db, $o, ['agTorre'], 'Firma B', '2026-09-02 12:00:00');
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, $o['coord2']['id']]);
    $q = '/score/area?from=2026-09-14&to=2026-09-21';
    [$s, $j] = portalKeyRequest($key, 'GET', $q, null, 'person=' . Util::id($o['juan']['id']));
    check($s === 200 && array_column($j['data'], 'name') === ['juan', 'ag808', 'agTorre', 'bl1'], 'her area, all firms, active people, best first ' . json_encode($j));
    // Util::json no conserva el ",0": un total redondo llega como entero. Se compara como numero.
    $row = fn (array $r): array => ['name' => $r['name'], 'total' => $r['total'] === null ? null : (float) $r['total'], 'scaled' => $r['scaled'], 'self' => $r['self']];
    check(array_keys($j['data'][0]) === ['name', 'total', 'scaled', 'self', 'key'] && $row($j['data'][0]) === ['name' => 'juan', 'total' => 42.0, 'scaled' => false, 'self' => true]
        && $row($j['data'][1]) === ['name' => 'ag808', 'total' => 0.0, 'scaled' => false, 'self' => false], 'only name, total, scaled and which row is hers');
    $mine = portalKeyRequest($key, 'GET', '/score?from=2026-09-14&to=2026-09-21', null, 'person=' . Util::id($o['juan']['id']))[1]['key'];
    $keys = array_column($j['data'], 'key', 'name');
    check($keys['juan'] === $mine && count(array_unique($keys)) === count($keys), 'each row has its own key and hers matches /score');
    check((portalKeyRequest($key, 'GET', '/score/area?from=2026-09-14&to=2026-09-20', null, 'person=' . Util::id($o['juan']['id']))[1]['detail'] ?? null) === 'area_period_too_short', 'the area table needs at least 7 days');
    check(!str_contains(json_encode($j), Util::id($o['agTorre']['id'])) && !str_contains(json_encode($j), 'Firma B'), 'no ids and no firm');
    $other = portalKeyRequest($key, 'GET', $q, null, 'person=' . Util::id($o['bl1']['id']))[1]['data'];
    check(array_column($other, 'self', 'name')['bl1'] === true && !in_array('zafra', array_column($other, 'name'), true), 'each one sees her row marked; other areas stay out');
    check(array_column($other, 'key', 'name')['juan'] === $mine, 'the key of a row is the same whoever asks');
    $noArea = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name,placeholder) VALUES (?,?,'area','Sin área',TRUE)", [$t, $noArea]);
    $db->run('UPDATE users SET area_id=? WHERE tenant_id=? AND id=?', [$noArea, $t, $o['zafra']['id']]);
    check(portalKeyRequest($key, 'GET', $q, null, 'person=' . Util::id($o['zafra']['id']))[1]['data'] === [], 'a person without area gets no table');
    check((portalKeyRequest($key, 'GET', $q, null, 'firm=' . Util::id($o['base']['firm_id']))[1]['detail'] ?? null) === 'subject_route', 'a firm does not ask for the area table');
    // La persona sigue viendo solo lo suyo en las demas rutas: la copia con su area es solo para esta lectura.
    check((portalKeyRequest($key, 'GET', '/users/' . Util::id($o['bl1']['id']), null, 'person=' . Util::id($o['juan']['id']))[1]['detail'] ?? null) === 'subject_scope', 'the area table does not widen her scope');
    echo 'PASS portal area score (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
