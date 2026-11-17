<?php
declare(strict_types=1);
use Keeper\{AppNames,Database,DaySummary,Util,Validator};

// Resumen del dia en bloques (GET /users/{id}/day-summary, contrato con el Portal 2026-11-17) y motivo del dia no laborable
// (non_working_reason en /users/{id}/activity, /reports/presence y el resumen). Horario lun-vie 08:00-17:00, almuerzo
// 12:00-13:00 en Bogota; la empresa en UTC, para que un corte con la zona de la empresa y no la del horario se note.
// Persona A con el calendario de Colombia (equipo y episodios), persona B con el de Estados Unidos (solo puerta).
function daySummaryTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $u = secondTenant($db); $t = $u['tenant_id']; $tid = Util::id($t); $a = Util::id($u['id']);
    $platform = sharedPlatform($db); $platform['tenant'] = $t;
    $db->run("UPDATE tenants SET timezone='UTC' WHERE tenant_id=?", [$t]);
    $db->run("UPDATE schedules SET lunch_start_local='12:00:00',lunch_end_local='13:00:00' WHERE tenant_id=? AND id=?", [$t, $u['schedule_id']]);
    for ($w = 1; $w <= 5; $w++) { $db->run('INSERT INTO schedule_days (tenant_id,schedule_id,weekday) VALUES (?,?,?)', [$t, $u['schedule_id'], $w]); }
    $person = fn (string $name) => expect(adminRequest($platform, 'POST', '/users', ['display_name' => $name, 'email' => null, 'firm_id' => Util::id($u['firm_id']), 'site_id' => Util::id($u['site_id']),
        'area_id' => Util::id($u['area_id']), 'position_id' => Util::id($u['position_id']), 'schedule_id' => Util::id($u['schedule_id'])]), 201, "person $name")['id'];
    $b = $person('Persona B'); $ids = ['viewer' => $person('Coordinadora'), 'plain' => $person('Analista'), 'denied' => $person('Sin reportes')];
    $db->run('UPDATE user_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 60 DAY WHERE tenant_id=?', [$t]);
    $calendar = fn (string $name, string $country, bool $default) => expect(adminRequest($platform, 'POST', '/schedules/holiday-calendars', ['name' => $name, 'country_code' => $country, 'is_default' => $default, 'active' => true]), 201, "calendar $name")['id'];
    $colombia = $calendar('Colombia', 'CO', true); $usa = $calendar('Estados Unidos', 'US', false);
    expect(adminRequest($platform, 'POST', "/schedules/holiday-calendars/$colombia/people", ['user_ids' => [$a]]), 200, 'colombian calendar');
    expect(adminRequest($platform, 'POST', "/schedules/holiday-calendars/$usa/people", ['user_ids' => [$b]]), 200, 'us calendar');

    // Martes de hace una o dos semanas (en la retencion del crudo) y el resto de esa semana.
    $bog = new DateTimeZone('America/Bogota'); $utc = new DateTimeZone('UTC');
    $d = (new DateTimeImmutable('today', $bog))->modify('-8 days'); while ($d->format('N') !== '2') { $d = $d->modify('-1 day'); }
    $day = static fn (int $plus) => $d->modify("+$plus day")->format('Y-m-d');
    [$tue, $wed, $thu, $fri, $sat] = [$day(0), $day(1), $day(2), $day(3), $day(4)];
    $at = static fn (string $local) => (new DateTimeImmutable($local, $bog))->setTimezone($utc);
    $iso = static fn (string $local) => $at($local)->format('Y-m-d\TH:i:s.000000\Z');
    expect(adminRequest($platform, 'POST', '/schedules/holidays', ['day' => $wed, 'name' => 'Festivo CO', 'calendar_id' => $colombia]), 201, 'colombian holiday');
    expect(adminRequest($platform, 'POST', '/schedules/holidays', ['day' => $fri, 'name' => 'Festivo US', 'calendar_id' => $usa]), 201, 'us holiday');
    // A: vacaciones miercoles y jueves (el miercoles tambien es festivo: gana holiday). B: ausencia el sabado (gana a no_schedule).
    expect(adminRequest($platform, 'POST', '/absences', ['user_id' => $a, 'kind' => 'vacaciones', 'starts_at' => $iso("$wed 08:00"), 'ends_at' => $iso("$thu 17:00"), 'all_day' => true]), 201, 'absence A');
    expect(adminRequest($platform, 'POST', '/absences', ['user_id' => $b, 'kind' => 'permiso', 'starts_at' => $iso("$sat 00:00"), 'ends_at' => $iso($day(5) . ' 00:00'), 'all_day' => true]), 201, 'absence B saturday');

    // Resumen del agente (martes y miercoles de A), como en holiday-split: en uso 6 h, inactivo 1 h 30, bloqueado 45 min.
    $h = 3600;
    $split = ['work_hours_active_seconds' => 4 * $h, 'lunch_active_seconds' => 1800, 'after_hours_active_seconds' => 5400, 'work_hours_idle_seconds' => $h, 'lunch_idle_seconds' => 600,
        'after_hours_idle_seconds' => 1200, 'work_hours_locked_seconds' => 1800, 'lunch_locked_seconds' => 300, 'after_hours_locked_seconds' => 600];
    $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $u['id']])['id'];
    foreach ([$tue, $wed] as $x) {
        $db->run('INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,locked_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through,window_active_seconds,unproductive_seconds,unclassified_seconds,first_activity,last_activity,'
            . implode(',', array_keys($split)) . ") VALUES (?,?,?,?,?,?,?,?,0,0,NULL,'summary-test','America/Bogota',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),?,0,0,?,?," . implode(',', array_fill(0, count($split), '?')) . ')',
            [$t, $x, $u['id'], $ua, 6 * $h, 5400, 2700, 4 * $h, 6 * $h, $at("$x 07:30")->format('Y-m-d H:i:s'), $at("$x 17:10")->format('Y-m-d H:i:s'), ...array_values($split)]);
    }
    // Puerta: A pasa antes de su primera actividad (la presencia da el computador); B solo por puerta, entrada y salida.
    $door = Util::bin(Util::uuid());
    $db->run("INSERT INTO doors (tenant_id,id,site_id,name,source_ref) VALUES (?,?,?,'Puerta resumen','summary-door')", [$t, $door, $u['site_id']]);
    $pass = function (string $who, string $local, string $direction) use ($db, $t, $door, $u, $at): void {
        $id = Util::bin(Util::uuid());
        $db->run("INSERT INTO check_ins (tenant_id,id,event_id,source_identity,user_id,door_id,site_id,source,direction,occurred_at,body_hash) VALUES (?,?,?,'test:summary',?,?,?,'door',?,?,?)",
            [$t, $id, $id, Util::bin($who), $door, $u['site_id'], $direction, $at($local)->format('Y-m-d H:i:s'), random_bytes(32)]);
    };
    $pass($a, "$tue 07:00", 'in'); $pass($b, "$tue 07:45", 'in'); $pass($b, "$tue 17:30", 'out');

    // Episodios de A (hora de Bogota).
    $device = Util::bin(Util::uuid()); $da = Util::bin(Util::uuid());
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities) VALUES (?,?,?,'PC-resumen','4.0','test','test',1,'[]')", [$t, $device, $u['id']]);
    $db->run("INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 60 DAY,'resumen')", [$t, $da, $device, $u['id']]);
    $episode = function (string $local, int $seconds, string $process, int $active, ?string $title) use ($db, $t, $device, $da, $u, $ua, $at): void {
        $s = $at($local); $e = $s->modify("+$seconds seconds");
        $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,window_title,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,0,?)',
            [$t, $device, Util::bin(Util::uuid()), $u['id'], $da, $ua, $s->format('Y-m-d'), $s->format('Y-m-d H:i:s'), $e->format('Y-m-d H:i:s'), $process, $title, $active, $seconds - $active, random_bytes(32)]);
    };
    [$contrato, $memorial, $bandeja, $gmail] = ['Contrato.docx - Word', 'Memorial.docx - Word', 'Bandeja de entrada - Outlook', 'Recibidos - Gmail - Google Chrome'];
    $episode("$tue 07:30", 600, 'WINWORD', 600, $contrato);
    $episode("$tue 07:45", 900, 'WINWORD', 800, $contrato);   // hueco de 5 min: mismo bloque
    $episode("$tue 08:00", 1200, 'OUTLOOK', 1000, $bandeja);
    $episode("$tue 08:30", 600, 'EXCEL', 500, null);          // hueco de 10 min justos: away
    $episode("$tue 08:40", 600, 'WINWORD', 600, $memorial);
    $episode("$tue 08:50", 300, 'chrome', 300, $gmail);
    $episode("$tue 08:55", 300, 'OUTLOOK', 200, $bandeja);
    $episode("$tue 09:09", 660, 'WINWORD', 650, $contrato);   // hueco de 9 min: mismo bloque
    $episode("$tue 09:20", 1800, 'LockApp', 1800, 'Pantalla de bloqueo'); // ventana de sistema: no cuenta
    $episode("$tue 09:50", 1200, 'WINWORD', 0, $contrato);    // solo inactivo: no alarga el bloque
    $episode("$tue 10:10", 600, 'WINWORD', 600, $contrato);
    $episode("$tue 11:50", 1200, 'WINWORD', 1200, $contrato); // cruza el inicio del almuerzo
    $episode("$tue 12:55", 600, 'chrome', 600, $gmail);       // cruza el fin del almuerzo
    $episode("$tue 16:50", 1200, 'WINWORD', 1200, 'Informe.docx - Word'); // cruza el fin del horario
    $episode("$wed 11:50", 1200, 'WINWORD', 1200, $contrato); // festivo: sin cortes, todo fuera del horario
    $episode("$thu 11:50", 1200, 'WINWORD', 1200, $contrato); // ausencia: igual
    $episode("$thu 23:55", 600, 'WINWORD', 600, $contrato);   // cruza la medianoche de Bogota (no la de la empresa)

    // Cuentas: con titulos, sin titulos, propio de B, sin permiso y de otra empresa; cada una por el panel y el Portal.
    accessResetPreloginQuota();
    $row = fn (string $id) => $db->one('SELECT * FROM users WHERE tenant_id=? AND id=?', [$t, Util::bin($id)]);
    $foreign = secondTenant($db);
    $accounts = ['viewer' => adminFixture($db, $row($ids['viewer']), ['reportes.ver', 'usuarios.ver', 'actividad.titulos_ver']), 'plain' => adminFixture($db, $row($ids['plain']), ['reportes.ver', 'usuarios.ver']),
        'self' => adminFixture($db, $row($b), ['reportes.ver'], false, 'self'), 'denied' => adminFixture($db, $row($ids['denied']), ['usuarios.ver']), 'foreign' => adminFixture($db, $foreign, ['reportes.ver'])];
    $tokens = []; $owners = ['viewer' => $row($ids['viewer']), 'plain' => $row($ids['plain']), 'self' => $row($b), 'denied' => $row($ids['denied']), 'foreign' => $foreign];
    foreach ($accounts as $who => $account) {
        $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$owners[$who]['tenant_id'], $owners[$who]['id']]);
        $tokens[$who] = expect(portalLogin($account['email'], $account['password']), 200, "summary portal login $who")['access_token'];
    }
    $v = new Validator(); $schema = $v->contract['paths']['/users/{id}/day-summary']['get']['responses']['200']['content']['application/json']['schema'];
    $pairs = 0;
    $both = function (string $who, string $person, string $on, int $status = 200) use ($accounts, $tokens, $v, $schema, &$pairs): array {
        $path = "/users/$person/day-summary?day=$on";
        $portal = portalRequest('GET', $path, null, $tokens[$who]); $panel = adminRequest($accounts[$who], 'GET', $path);
        check($portal[0] === $status && $panel[0] === $status, "day summary $who $on HTTP portal=$portal[0] panel=$panel[0]");
        if ($status === 200) { $v->check($schema, json_decode($portal[3])); }
        // Exito: la misma respuesta; error: el mismo codigo (request_id cambia).
        check($status === 200 ? $portal[1] === $panel[1] : $portal[1]['code'] === $panel[1]['code'], "day summary: portal answers like the panel ($who $on)");
        $pairs++;
        return $portal[1];
    };
    $asPlatform = fn (string $path) => expect(adminRequest($platform, 'GET', $path), 200, "platform $path");

    // Contrato: misma operacion, permiso y puertas que la linea de tiempo; reglas nuevas en constantes con nombre.
    $op = $v->contract['paths']['/users/{id}/day-summary']['get']; $timeline = $v->contract['paths']['/users/{id}/timeline']['get'];
    check($op['operationId'] === 'getUserDaySummary' && $op['x-permission'] === $timeline['x-permission'] && $op['security'] === $timeline['security'], 'day summary: permission and doors of the timeline');
    check(DaySummary::AWAY_GAP_SECONDS === 600 && DaySummary::APPS_PER_BLOCK === 3, 'day summary thresholds: 10 minutes and 3 apps');

    // Martes de A con titulos.
    $names = new AppNames($db, $t);
    $app = fn (string $process, int $seconds, ?string $title) => ['app' => $names->name($process), 'process_name' => $process, 'active_seconds' => $seconds, 'title' => $title];
    $act = fn (string $from, string $to, int $active, int $idle, string $period, array $apps) => ['kind' => 'activity', 'started_at' => $iso($from), 'ended_at' => $iso($to), 'active_seconds' => $active, 'idle_seconds' => $idle, 'period' => $period, 'apps' => $apps];
    $away = fn (string $from, string $to, string $period) => ['kind' => 'away', 'started_at' => $iso($from), 'ended_at' => $iso($to), 'period' => $period];
    $s = $both('viewer', $a, $tue);
    $expected = [
        $act("$tue 07:30", "$tue 08:00", 1400, 100, 'after_hours', [$app('WINWORD', 1400, $contrato)]),
        $act("$tue 08:00", "$tue 08:20", 1000, 200, 'work_hours', [$app('OUTLOOK', 1000, $bandeja)]),
        $away("$tue 08:20", "$tue 08:30", 'work_hours'),
        $act("$tue 08:30", "$tue 09:20", 2250, 210, 'work_hours', [$app('WINWORD', 1250, $contrato), $app('EXCEL', 500, null), $app('chrome', 300, $gmail)]),
        $away("$tue 09:20", "$tue 10:10", 'work_hours'),
        $act("$tue 10:10", "$tue 10:20", 600, 0, 'work_hours', [$app('WINWORD', 600, $contrato)]),
        $away("$tue 10:20", "$tue 11:50", 'work_hours'),
        $act("$tue 11:50", "$tue 12:00", 600, 0, 'work_hours', [$app('WINWORD', 600, $contrato)]),
        $act("$tue 12:00", "$tue 12:10", 600, 0, 'lunch', [$app('WINWORD', 600, $contrato)]),
        $away("$tue 12:10", "$tue 12:55", 'lunch'),
        $act("$tue 12:55", "$tue 13:00", 300, 0, 'lunch', [$app('chrome', 300, $gmail)]),
        $act("$tue 13:00", "$tue 13:05", 300, 0, 'work_hours', [$app('chrome', 300, $gmail)]),
        $away("$tue 13:05", "$tue 16:50", 'work_hours'),
        $act("$tue 16:50", "$tue 17:00", 600, 0, 'work_hours', [$app('WINWORD', 600, 'Informe.docx - Word')]),
        $act("$tue 17:00", "$tue 17:10", 600, 0, 'after_hours', [$app('WINWORD', 600, 'Informe.docx - Word')]),
    ];
    check($s['blocks'] === $expected, 'tuesday blocks: merge under 10 min, away at 10 min, cut at start, lunch and end, 3 apps by time in use, title with most use ' . json_encode($s['blocks']));
    check(!str_contains(Util::json($s['blocks']), 'LockApp') && !str_contains(Util::json($s['blocks']), 'Pantalla de bloqueo'), 'system windows are not activity');
    check($s['timezone'] === 'America/Bogota' && $s['working_day'] === true && $s['non_working_reason'] === null && $s['schedule'] === ['start_local' => '08:00', 'end_local' => '17:00', 'lunch_start_local' => '12:00', 'lunch_end_local' => '13:00'],
        'tuesday: working day in the schedule zone, with its hours ' . json_encode([$s['timezone'], $s['schedule']]));
    check($s['lunch'] === ['scheduled_start' => $iso("$tue 12:00"), 'scheduled_end' => $iso("$tue 13:00"), 'away_seconds' => 1800, 'active_seconds' => 1800], 'tuesday lunch: in use as lunch_active_seconds, the rest without use ' . json_encode($s['lunch']));
    check($s['moments'] === ['arrival' => ['at' => $iso("$tue 07:30"), 'source' => 'computer'], 'first_activity' => $iso("$tue 07:30"), 'last_activity' => $iso("$tue 17:10"), 'departure' => ['at' => $iso("$tue 17:10"), 'source' => 'computer']]
        && !array_key_exists('computer_on', $s['moments']), 'tuesday moments: computer arrival even with an earlier door pass (presence rule); no computer_on ' . json_encode($s['moments']));

    // Totales y jornada: los de /users/{id}/activity para ese dia (tambien en el festivo, ya pasado a fuera del horario).
    $fields = ['active_seconds', 'idle_seconds', 'locked_seconds', 'work_hours_active_seconds', 'lunch_active_seconds', 'after_hours_active_seconds'];
    $presence = [];
    foreach ([$tue, $wed, $thu, $fri, $sat] as $x) {
        $next = (new DateTimeImmutable($x))->modify('+1 day')->format('Y-m-d');
        $presence[$x] = array_column($asPlatform("/reports/presence?day=$x")['data'], null, 'user_id');
        foreach ([$a, $b] as $p) {
            $activity = $asPlatform("/users/$p/activity?from=$x&to=$next")['data'][0];
            $summary = $asPlatform("/users/$p/day-summary?day=$x");
            $same = []; foreach ($fields as $field) { $same[$field] = $activity[$field]; }
            check($summary['totals'] === $same, "totals equal /users/{id}/activity $x " . json_encode([$summary['totals'], $same]));
            check($summary['working_day'] === ($activity['expected_seconds'] > 0) && $summary['working_day'] === ($activity['status'] !== 'no_laborable'), "working_day equals the expected workday $x");
            $pr = $presence[$x][$p];
            check($summary['non_working_reason'] === $activity['non_working_reason'] && $pr['non_working_reason'] === $activity['non_working_reason'] && ($activity['non_working_reason'] === null) === ($activity['status'] !== 'no_laborable') && $pr['status'] === $activity['status'],
                "non_working_reason agrees in presence, activity and day summary $x");
            check(($summary['moments']['arrival']['at'] ?? null) === $pr['first_activity'] && ($summary['moments']['arrival']['source'] ?? null) === $pr['arrival_source'] && ($summary['moments']['departure']['at'] ?? null) === $pr['last_activity'],
                "arrival and departure as /reports/presence $x");
        }
    }
    $reasons = static fn (string $p) => array_map(static fn ($x) => $presence[$x][$p]['non_working_reason'], [$tue, $wed, $thu, $fri, $sat]);
    check($reasons($a) === [null, 'holiday', 'absence', null, 'no_schedule'], 'A: working tuesday, colombian holiday (over the absence), absence, us holiday does not apply, weekend without hours ' . json_encode($reasons($a)));
    check($reasons($b) === [null, null, null, 'holiday', 'absence'], 'B: colombian holiday does not apply, us holiday, absence over the weekend ' . json_encode($reasons($b)));
    check($presence[$wed][$a]['status'] === 'no_laborable' && $presence[$sat][$a]['status'] === 'no_laborable' && $presence[$tue][$a]['status'] !== 'no_laborable', 'status unchanged');

    // B el martes: solo puerta (llegada y salida por puerta, sin actividad del computador ni bloques).
    $sb = $both('self', $b, $tue);
    check($sb['moments'] === ['arrival' => ['at' => $iso("$tue 07:45"), 'source' => 'door'], 'first_activity' => null, 'last_activity' => null, 'departure' => ['at' => $iso("$tue 17:30"), 'source' => 'door']] && $sb['blocks'] === [],
        'door only: arrival and departure from the door ' . json_encode($sb['moments']));

    // Festivo (miercoles) y ausencia (jueves): no laborables, franja «que tendria», sin almuerzo y todo fuera del horario.
    $w = $both('viewer', $a, $wed);
    check($w['working_day'] === false && $w['non_working_reason'] === 'holiday' && $w['schedule']['start_local'] === '08:00' && $w['lunch'] === null
        && $w['blocks'] === [$act("$wed 11:50", "$wed 12:10", 1200, 0, 'after_hours', [$app('WINWORD', 1200, $contrato)])], 'holiday: one uncut block after hours ' . json_encode($w['blocks']));
    check($w['totals']['work_hours_active_seconds'] === 0 && $w['totals']['lunch_active_seconds'] === 0 && $w['totals']['after_hours_active_seconds'] === 6 * $h, 'holiday totals moved to after hours');
    $th = $both('viewer', $a, $thu);
    check($th['non_working_reason'] === 'absence' && $th['blocks'] === [$act("$thu 11:50", "$thu 12:10", 1200, 0, 'after_hours', [$app('WINWORD', 1200, $contrato)]), $away("$thu 12:10", "$thu 23:55", 'after_hours'),
        $act("$thu 23:55", "$fri 00:00", 300, 0, 'after_hours', [$app('WINWORD', 300, $contrato)])], 'absence: after hours; the day ends at midnight of the schedule zone ' . json_encode($th['blocks']));
    $f = $both('viewer', $a, $fri);
    check($f['working_day'] === true && $f['blocks'] === [$act("$fri 00:00", "$fri 00:05", 300, 0, 'after_hours', [$app('WINWORD', 300, $contrato)])] && $f['moments']['arrival'] === null,
        'friday: the other half of the midnight episode; no arrival without calculated data ' . json_encode($f['blocks']));
    $sa = $both('viewer', $a, $sat);
    check($sa['working_day'] === false && $sa['non_working_reason'] === 'no_schedule' && $sa['schedule'] === null && $sa['lunch'] === null && $sa['blocks'] === [], 'weekend: no hours');

    // Titulos: sin el permiso, o con la persona sin «Sitios web visitados», el campo no existe (en las dos puertas).
    $noTitles = function (array $summary): bool { foreach ($summary['blocks'] as $x) { foreach ($x['apps'] ?? [] as $p) { if (array_key_exists('title', $p)) { return false; } } } return true; };
    $plain = $both('plain', $a, $tue);
    check($noTitles($plain) && !str_contains(Util::json($plain), 'Contrato.docx') && count($plain['blocks']) === count($expected) && $plain['blocks'][3]['apps'][0] === ['app' => $names->name('WINWORD'), 'process_name' => 'WINWORD', 'active_seconds' => 1250],
        'without actividad.titulos_ver: same blocks, no title field');
    $platformId = Util::bin(Keeper\AdminAuth::PLATFORM); $noSites = Util::bin(Util::uuid());
    $db->run('INSERT INTO person_plans (tenant_id,id,name) VALUES (?,?,?)', [$platformId, $noSites, 'Resumen sin sitios ' . substr(Util::uuid(), 0, 8)]);
    $db->run("INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,'productividad')", [$platformId, $noSites]);
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$platformId, $noSites, $t, $u['id']]);
    $off = $both('viewer', $a, $tue);
    check($noTitles($off) && $noTitles($asPlatform("/users/$a/day-summary?day=$tue")) && !str_contains(Util::json($off), 'Contrato.docx'), 'person without sitios: no title field, even for superadmin');
    $db->run('UPDATE users SET plan_tenant_id=NULL,plan_id=NULL WHERE tenant_id=? AND id=?', [$t, $u['id']]);

    // Alcance: propio ve a B y no a A (404); sin permiso 403; otra empresa 404; persona inexistente 404.
    $both('self', $a, $tue, 404);
    check($both('denied', $a, $tue, 403)['code'] === 'permission_denied', 'without reportes.ver: 403');
    $both('foreign', $a, $tue, 404);
    $both('viewer', Util::uuid(), $tue, 404);
    check(portalRequest('GET', "/users/$a/day-summary?day=$tue", null, $tokens['viewer'], ['x-tenant-id' => Util::id($foreign['tenant_id'])])[0] === 404, 'foreign X-Tenant-ID on the portal: 404');
    check(adminRequest($accounts['viewer'], 'GET', "/users/$a/day-summary")[0] === 422 && adminRequest($accounts['viewer'], 'GET', "/users/$a/day-summary?day=$tue&limit=5")[0] === 422, 'day is required and nothing else is accepted');
    echo 'PASS day summary (' . ($GLOBALS['checks'] - $before) . ' assertions; ' . $pairs . " paired requests)\n";
}
