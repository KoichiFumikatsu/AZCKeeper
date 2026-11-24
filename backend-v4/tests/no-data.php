<?php
declare(strict_types=1);
use Keeper\{Database,ProductivityWorker,Util};

/** /reports/apps lee episode_daily: las pruebas que insertan episodios a mano calculan sus dias. */
function calculateDays(Database $db, string $tenant, array $days): void
{
    foreach (array_unique($days) as $day) { $db->run('INSERT INTO rollup_days (tenant_id,day) VALUES (?,?) ON DUPLICATE KEY UPDATE dirty=TRUE,input_revision=input_revision+1,finalized_at=NULL', [$tenant, $day]); }
    (new ProductivityWorker($db))->run(Util::id($tenant), 40, 60);
}

// 2026-11-24: una persona cuyo equipo no se conecta salia en 0 igual que quien no trabajo. El calculo escribe una fila de
// day_summary en 0 para todas las personas; reported dice si ese dia llego algo del equipo (resumen o ventanas) y contact,
// cuantos equipos activos tiene la persona y cuando se conecto el ultimo. Los totales de tiempo no cambian.
function noDataTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $u = secondTenant($db); $t = $u['tenant_id'];
    $platform = sharedPlatform($db); $platform['tenant'] = $t;
    for ($w = 1; $w <= 7; $w++) { $db->run('INSERT INTO schedule_days (tenant_id,schedule_id,weekday) VALUES (?,?,?)', [$t, $u['schedule_id'], $w]); }
    $zone = new DateTimeZone('America/Bogota'); $utc = new DateTimeZone('UTC');
    $at = static fn (int $days) => (new DateTimeImmutable('today', $zone))->modify("$days day")->format('Y-m-d');
    [$empty, $idle, $windows, $worked, $end] = [$at(-4), $at(-3), $at(-2), $at(-1), $at(0)];
    $person = static fn (string $name) => expect(adminRequest($platform, 'POST', '/users', ['display_name' => $name, 'email' => null, 'firm_id' => Util::id($u['firm_id']), 'site_id' => Util::id($u['site_id']),
        'area_id' => Util::id($u['area_id']), 'position_id' => Util::id($u['position_id']), 'schedule_id' => Util::id($u['schedule_id'])]), 201, "person $name")['id'];
    $silent = $person('Equipo callado'); $none = $person('Sin equipo');
    $a = Util::id($u['id']);
    $device = static function (array $user) use ($db, $t): array {
        $token = enroll($db, $user, keypair()); $id = Util::bin($token['device_id']);
        $db->run('UPDATE device_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 20 DAY WHERE tenant_id=? AND device_id=?', [$t, $id]);
        return [$id, $db->one('SELECT id FROM device_assignments WHERE tenant_id=? AND device_id=?', [$t, $id])['id']];
    };
    $d = $device($u); $quiet = $device($db->one('SELECT * FROM users WHERE tenant_id=? AND id=?', [$t, Util::bin($silent)]));
    $db->run('UPDATE user_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 20 DAY WHERE tenant_id=?', [$t]);
    $db->run("UPDATE devices SET last_seen_at='2026-01-05 21:59:48.000000' WHERE tenant_id=? AND id=?", [$t, $quiet[0]]);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$t, $d[0]]);
    $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', [$t, $u['id']])['id'];
    $snapshot = static fn (string $day, int $active, int $still) => $db->run('INSERT INTO activity_snapshots (tenant_id,device_id,day,snapshot_id,sequence,user_id,device_assignment_id,active_seconds,idle_seconds,sample_count,body_hash,received_at) VALUES (?,?,?,?,1,?,?,?,?,?,?,UTC_TIMESTAMP(6))',
        [$t, $d[0], $day, Util::bin(Util::uuid()), $u['id'], $d[1], $active, $still, $active + $still, random_bytes(32)]);
    // $empty: nada. $idle: encendido sin uso (cero de verdad). $windows: solo ventanas, sin resumen. $worked: resumen normal.
    $snapshot($idle, 0, 3600); $snapshot($worked, 7200, 600);
    $s = (new DateTimeImmutable("$windows 09:00", $zone))->setTimezone($utc); $e = $s->modify('+10 minutes');
    $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,600,0,0,?)',
        [$t, $d[0], Util::bin(Util::uuid()), $u['id'], $d[1], $ua, $s->format('Y-m-d'), $s->format('Y-m-d H:i:s'), $e->format('Y-m-d H:i:s'), 'WINWORD', random_bytes(32)]);
    calculateDays($db, $t, [$empty, $idle, $windows, $worked]);
    check((int) $db->one('SELECT COUNT(*) n FROM day_summary WHERE tenant_id=? AND user_id=? AND day=?', [$t, Util::bin($silent), $worked])['n'] === 1, 'the calculation writes a zero row for a person without data');

    $range = "?from=$empty&to=$end";
    $series = expect(adminRequest($platform, 'GET', "/users/$a/activity$range"), 200, 'person with data');
    check(array_column($series['data'], 'reported', 'day') === [$empty => false, $idle => true, $windows => true, $worked => true], 'reported per day: nothing, idle, windows only, worked ' . json_encode(array_column($series['data'], 'reported', 'day')));
    check($series['totals']['days_reported'] === 3 && $series['contact']['devices'] === 1 && $series['contact']['last_seen_at'] !== null, 'days reported and last contact');
    $off = expect(adminRequest($platform, 'GET', "/users/$silent/activity$range"), 200, 'person with a silent device');
    check(array_filter(array_column($off['data'], 'reported')) === [] && count($off['data']) === 4 && $off['totals']['days_reported'] === 0, 'a silent device reports no day');
    check($off['totals']['active_seconds'] === 0 && $off['contact'] === ['devices' => 1, 'last_seen_at' => '2026-01-05T21:59:48.000000Z'], 'silent device: zero totals as before, with the last contact ' . json_encode($off['contact']));
    $bare = expect(adminRequest($platform, 'GET', "/users/$none/activity$range"), 200, 'person without device');
    check($bare['totals']['days_reported'] === 0 && $bare['contact'] === ['devices' => 0, 'last_seen_at' => null], 'person without device');
    // Un equipo dado de baja no cuenta como equipo de la persona.
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND id=?", [$t, $quiet[0]]);
    check(expect(adminRequest($platform, 'GET', "/users/$silent/activity$range"), 200, 'retired device')['contact']['devices'] === 0, 'a retired device is not counted');
    $db->run("UPDATE devices SET status='active' WHERE tenant_id=? AND id=?", [$t, $quiet[0]]);

    $people = array_column(expect(adminRequest($platform, 'GET', "/reports/people$range"), 200, 'people report')['data'], null, 'user_id');
    foreach ([$a => $series, $silent => $off, $none => $bare] as $id => $one) { check($people[$id]['totals'] === $one['totals'] && $people[$id]['contact'] === $one['contact'], 'people report equals the person endpoint'); }
    $presence = array_column(expect(adminRequest($platform, 'GET', "/reports/presence?day=$worked"), 200, 'presence')['data'], null, 'user_id');
    check($presence[$a]['reported'] === true && $presence[$silent]['reported'] === false && $presence[$silent]['status'] === 'sin_actividad', 'presence keeps its status and says whether data arrived');
    echo 'PASS no data (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

// 2026-11-24 (decision de Koichi, reemplaza la del 2026-10-09): un dia-persona laborable en que no llego nada del equipo no
// entra en productividad, focus ni distraccion (ni J, ni P, ni N), y al lado siempre van cuantos se contaron
// (person_days_reported de person_days_expected) y el porcentaje sin datos. Las mismas cifras en todas las puertas.
function noDataPercentTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $u = secondTenant($db); $t = $u['tenant_id'];
    $platform = sharedPlatform($db); $platform['tenant'] = $t;
    $zone = new DateTimeZone('America/Bogota'); $utc = new DateTimeZone('UTC');
    $at = static fn (int $days) => (new DateTimeImmutable('today', $zone))->modify("$days day")->format('Y-m-d');
    // Jornada 08:00-17:00 sin almuerzo: J = 9 h. $off no tiene franja; $away es ausencia de dia completo de A.
    [$uncalculated, $work, $idle, $nobody, $off, $away, $k3, $end] = [$at(-7), $at(-6), $at(-5), $at(-4), $at(-3), $at(-2), $at(-1), $at(0)];
    for ($w = 1; $w <= 7; $w++) {
        if ($w !== (int) (new DateTimeImmutable($off))->format('N')) { $db->run('INSERT INTO schedule_days (tenant_id,schedule_id,weekday) VALUES (?,?,?)', [$t, $u['schedule_id'], $w]); }
    }
    $a = Util::id($u['id']);
    $b = expect(adminRequest($platform, 'POST', '/users', ['display_name' => 'Equipo callado', 'email' => null, 'firm_id' => Util::id($u['firm_id']), 'site_id' => Util::id($u['site_id']),
        'area_id' => Util::id($u['area_id']), 'position_id' => Util::id($u['position_id']), 'schedule_id' => Util::id($u['schedule_id'])]), 201, 'silent person')['id'];
    $db->run('UPDATE user_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 20 DAY WHERE tenant_id=?', [$t]);
    $people = [];
    foreach ([$a, $b] as $id) {
        $user = $db->one('SELECT * FROM users WHERE tenant_id=? AND id=?', [$t, Util::bin($id)]); $device = Util::bin(enroll($db, $user, keypair())['device_id']);
        $db->run('UPDATE device_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 20 DAY WHERE tenant_id=? AND device_id=?', [$t, $device]);
        $people[$id] = ['user' => $user['id'], 'device' => $device, 'da' => $db->one('SELECT id FROM device_assignments WHERE tenant_id=? AND device_id=?', [$t, $device])['id'],
            'ua' => $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', [$t, $user['id']])['id']];
    }
    $snapshot = static fn (string $id, string $day, int $active, int $still) => $db->run('INSERT INTO activity_snapshots (tenant_id,device_id,day,snapshot_id,sequence,user_id,device_assignment_id,active_seconds,idle_seconds,sample_count,body_hash,received_at) VALUES (?,?,?,?,1,?,?,?,?,?,?,UTC_TIMESTAMP(6))',
        [$t, $people[$id]['device'], $day, Util::bin(Util::uuid()), $people[$id]['user'], $people[$id]['da'], $active, $still, $active + $still, random_bytes(32)]);
    $episode = static function (string $id, string $day, string $from, string $process, int $minutes) use ($db, $t, $people, $zone, $utc): void {
        $s = (new DateTimeImmutable("$day $from", $zone))->setTimezone($utc); $e = $s->modify("+$minutes minutes"); $p = $people[$id];
        $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,0,0,?)',
            [$t, $p['device'], Util::bin(Util::uuid()), $p['user'], $p['da'], $p['ua'], $s->format('Y-m-d'), $s->format('Y-m-d H:i:s'), $e->format('Y-m-d H:i:s'), $process, $minutes * 60, random_bytes(32)]);
    };
    // $work: A con 2 h productivas y 1 h neutral, B nada. $idle: A encendido sin uso (cero de verdad). $nobody: nadie.
    // $off: sin jornada, A usa el equipo. $away: A ausente todo el dia (y usa el equipo), B 1 h productiva. $k3: dia importado.
    $snapshot($a, $work, 10800, 0); $episode($a, $work, '09:00', 'WINWORD', 120); $episode($a, $work, '11:00', 'explorer', 60);
    $snapshot($a, $idle, 0, 3600);
    $episode($a, $off, '09:00', 'WINWORD', 60);
    $db->run("INSERT INTO absences (tenant_id,id,user_id,kind,starts_at,ends_at,all_day,status) VALUES (?,?,?,'permiso',?,?,1,'approved')", [$t, Util::bin(Util::uuid()), $u['id'], "$away 13:00:00", "$away 22:00:00"]);
    $episode($a, $away, '09:00', 'WINWORD', 60); $episode($b, $away, '09:00', 'WINWORD', 60);
    calculateDays($db, $t, [$work, $idle, $nobody, $off, $away]);
    // Importado de K3 en cero: la fila solo existe si K3 recibio algo del equipo, asi que cuenta.
    $db->run("INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through)
        VALUES (?,?,?,?,0,0,0,32400,0,NULL,'k3-import-test','America/Bogota',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$t, $k3, Util::bin($b), $people[$b]['ua']]);
    check((int) $db->one('SELECT COUNT(*) n FROM day_summary WHERE tenant_id=? AND day=?', [$t, $nobody])['n'] === 2, 'the calculation writes a zero row per person on a day without data');

    $key = externalCredential($db, $u, 'api_key', Keeper\ExternalAuth::SCOPES)['headers'];
    $fields = ['productivity_percent', 'focus_score', 'distraction_percent', 'workday_expected_seconds', 'workday_productive_seconds', 'workday_neutral_seconds', 'person_days_expected', 'person_days_reported', 'no_data_percent'];
    $pick = static fn (array $row) => array_map(static fn ($f) => array_key_exists($f, $row) ? (is_numeric($row[$f]) ? (float) $row[$f] : $row[$f]) : 'missing', array_combine($fields, $fields));
    $next = static fn (string $day) => (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    // Todas las puertas para un rango: el panel y la API externa deben dar exactamente lo mismo.
    $read = static function (string $from, string $to, array $expected, string $label) use ($platform, $key, $a, $b, $fields, $pick): array {
        $range = "?from=$from&to=$to"; $want = array_map(static fn ($v) => $v === null ? null : (float) $v, array_combine($fields, $expected));
        $report = expect(adminRequest($platform, 'GET', "/reports/productivity$range"), 200, "productivity $label");
        $dashboard = expect(adminRequest($platform, 'GET', "/dashboard$range"), 200, "dashboard $label");
        $external = expect(externalRequest("/ext/v1/productivity$range", $key), 200, "external productivity $label");
        $board = expect(externalRequest("/ext/v1/dashboard$range", $key), 200, "external dashboard $label");
        check($pick($report) === $want, "$label: productivity report " . json_encode($pick($report)));
        check($pick($external) === $want, "$label: external productivity " . json_encode($pick($external)));
        // Los tableros no dan la jornada ni la distraccion del total.
        $short = array_intersect_key($want, array_flip(['productivity_percent', 'focus_score', 'person_days_expected', 'person_days_reported', 'no_data_percent']));
        foreach (['dashboard' => $dashboard, 'external dashboard' => $board] as $door => $row) { check(array_intersect_key($pick($row), $short) === $short, "$label: $door " . json_encode($pick($row))); }
        $points = array_map($pick, array_column($report['series'], null, 'day'));
        foreach (['dashboard' => $dashboard['weekly_output'], 'external productivity' => $external['series'], 'external dashboard' => $board['weekly_output']] as $door => $series) {
            check(array_map($pick, array_column($series, null, 'day')) === $points, "$label: $door series equals the productivity report");
        }
        $totals = array_column(expect(adminRequest($platform, 'GET', "/reports/people$range"), 200, "people $label")['data'], 'totals', 'user_id');
        foreach ([$a, $b] as $id) {
            $one = expect(adminRequest($platform, 'GET', "/users/$id/activity$range"), 200, "activity $label");
            check($pick($totals[$id]) === $pick($one['totals']), "$label: people report equals the person");
            $member = expect(externalRequest("/ext/v1/members/$id$range", $key), 200, "external member $label")['member'];
            check(array_intersect_key($pick($member), $short) === array_intersect_key($pick($one['totals']), $short), "$label: external member equals the person " . json_encode($pick($member)));
        }
        foreach (['workday_expected_seconds', 'workday_productive_seconds', 'workday_neutral_seconds', 'person_days_expected', 'person_days_reported'] as $f) {
            check((float) ($totals[$a][$f] + $totals[$b][$f]) === $want[$f], "$label: people add up to the group $f");
        }
        return [$points, $totals];
    };
    $h = 3600; $j = 9 * $h;
    // Dos personas, una sin nada: el porcentaje es el de la primera.
    [, $totals] = $read($work, $next($work), [22.22, 33.33, 66.67, $j, 2 * $h, $h, 2, 1, 50], 'one of two');
    check($pick($totals[$b]) === array_combine($fields, [null, null, null, 0.0, 0.0, 0.0, 1.0, 0.0, 100.0]), 'person without data: no percentage, one expected day, 100 % without data ' . json_encode($pick($totals[$b])));
    check($pick($totals[$a])['no_data_percent'] === 0.0 && $totals[$a]['days_reported'] === 1 && $totals[$b]['days_reported'] === 0, 'days reported unchanged');
    // Equipo encendido sin uso: cero de verdad, cuenta como 0 %.
    $read($idle, $next($idle), [0, 0, 100, $j, 0, 0, 2, 1, 50], 'idle counts as zero');
    $read($nobody, $next($nobody), [null, null, null, 0, 0, 0, 2, 0, 100], 'nobody');
    $read($off, $next($off), [null, null, null, 0, 0, 0, 0, 0, null], 'non working day');
    $read($away, $next($away), [11.11, 11.11, 88.89, $j, $h, 0, 1, 1, 0], 'full-day absence stays out');
    $read($k3, $next($k3), [0, 0, 100, $j, 0, 0, 2, 1, 50], 'K3 imported day counts');
    $read($uncalculated, $next($uncalculated), [null, null, null, 0, 0, 0, 2, 0, 100], 'day without calculation');
    // Periodo mezclado: 4 dias-persona con datos (A dos, B uno y el importado); P = 2 + 1 h, N = 1 h.
    [$points] = $read($uncalculated, $end, [8.33, 11.11, 88.89, 4 * $j, 3 * $h, $h, 11, 4, 63.64], 'mixed period');
    check(array_map(static fn ($p) => [$p['person_days_expected'], $p['person_days_reported'], $p['productivity_percent']], $points) === [$uncalculated => [2.0, 0.0, null], $work => [2.0, 1.0, 22.22], $idle => [2.0, 1.0, 0.0],
        $nobody => [2.0, 0.0, null], $off => [0.0, 0.0, null], $away => [1.0, 1.0, 11.11], $k3 => [2.0, 1.0, 0.0]], 'series has every day with its counts ' . json_encode($points));
    // Un dia calculado sin datos sigue informando el calculo y el registro vs. jornada (no son productividad).
    $blank = expect(adminRequest($platform, 'GET', "/reports/productivity?from=$nobody&to=" . $next($nobody)), 200, 'calculated day without data');
    check($blank['calculated_at'] !== null && $blank['calculation_version'] !== 'unavailable' && $blank['coverage_percent'] == 0, 'calculation marks of a day without data unchanged');
    // Lo demas no cambia: jornada informativa, presencia y tiempos.
    $days = array_column(expect(adminRequest($platform, 'GET', "/users/$b/activity?from=$work&to=" . $next($work)), 200, 'silent day')['data'], null, 'day');
    check($days[$work]['expected_seconds'] === $j && $days[$work]['workday_expected_seconds'] === 0 && $days[$work]['status'] === 'sin_actividad' && $days[$work]['reported'] === false && $days[$work]['active_seconds'] === 0, 'expected seconds, status and reported unchanged');
    $presence = array_column(expect(adminRequest($platform, 'GET', "/reports/presence?day=$work"), 200, 'presence')['data'], null, 'user_id');
    check($presence[$b]['status'] === 'sin_actividad' && $presence[$b]['late_seconds'] === null, 'a silent person is still not connected in presence');
    // El roster de /dashboard deja sin focus a quien no tiene datos.
    $roster = array_column(expect(adminRequest($platform, 'GET', "/dashboard?from=$work&to=" . $next($work)), 200, 'roster')['roster'], null, 'user_id');
    check($roster[$a]['focus_score'] == 33.33 && $roster[$b]['focus_score'] === null && $roster[$b]['utilization_percent'] == 0, 'roster focus without data is null');
    echo 'PASS no data percentages (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
