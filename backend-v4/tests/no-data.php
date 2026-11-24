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
// cuantos equipos activos tiene la persona y cuando se conecto el ultimo. Los totales y promedios no cambian.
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
