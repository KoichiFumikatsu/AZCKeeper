<?php
declare(strict_types=1);
use Keeper\{Database,Util};

// Reparto horario / almuerzo / fuera del horario en los dias libres (decision de Koichi 2026-11-17). El agente reparte con
// el horario semanal y no sabe de festivos ni ausencias; el servidor informa como fuera del horario todo el dia que, para
// ESA persona, es festivo de su calendario o tiene una ausencia aprobada de dia completo. Se aplica al leer: vale para los
// dias ya guardados y para festivos y ausencias que llegan despues. Horario lun-vie 08:00-17:00, almuerzo 12:00-13:00
// (Bogota); una persona con el calendario de Colombia y otra con el de Estados Unidos, asignados a cada una como los
// sincroniza One.
function holidaySplitTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $u = secondTenant($db); $tenant = $u['tenant_id']; $co = Util::id($u['id']);
    $platform = sharedPlatform($db); $platform['tenant'] = $tenant;
    $db->run("UPDATE schedules SET lunch_start_local='12:00:00',lunch_end_local='13:00:00' WHERE tenant_id=? AND id=?", [$tenant, $u['schedule_id']]);
    for ($w = 1; $w <= 5; $w++) { $db->run('INSERT INTO schedule_days (tenant_id,schedule_id,weekday) VALUES (?,?,?)', [$tenant, $u['schedule_id'], $w]); }
    $us = expect(adminRequest($platform, 'POST', '/users', ['display_name' => 'Persona Estados Unidos', 'email' => null, 'firm_id' => Util::id($u['firm_id']), 'site_id' => Util::id($u['site_id']),
        'area_id' => Util::id($u['area_id']), 'position_id' => Util::id($u['position_id']), 'schedule_id' => Util::id($u['schedule_id'])]), 201, 'second person')['id'];
    $db->run("UPDATE user_assignments SET starts_at='2026-09-01' WHERE tenant_id=?", [$tenant]);
    $calendar = fn (string $name, string $country, bool $default) => expect(adminRequest($platform, 'POST', '/schedules/holiday-calendars', ['name' => $name, 'country_code' => $country, 'is_default' => $default, 'active' => true]), 201, "calendar $name")['id'];
    $colombia = $calendar('Colombia', 'CO', true); $usa = $calendar('Estados Unidos', 'US', false);
    expect(adminRequest($platform, 'POST', "/schedules/holiday-calendars/$colombia/people", ['user_ids' => [$co]]), 200, 'colombian calendar assigned');
    expect(adminRequest($platform, 'POST', "/schedules/holiday-calendars/$usa/people", ['user_ids' => [$us]]), 200, 'us calendar assigned');
    $holiday = fn (string $day, string $cal) => expect(adminRequest($platform, 'POST', '/schedules/holidays', ['day' => $day, 'name' => "Festivo $day", 'calendar_id' => $cal]), 201, "holiday $day")['id'];
    $absence = fn (string $from, string $to, bool $allDay) => expect(adminRequest($platform, 'POST', '/absences', ['user_id' => $co, 'kind' => $allDay ? 'vacaciones' : 'permiso', 'starts_at' => $from, 'ends_at' => $to, 'all_day' => $allDay]), 201, "absence $from");

    // Dia guardado con el reparto del agente: en uso 6 h (horario 4 h, almuerzo 30 min, fuera 1 h 30 min), inactivo
    // 1 h 30 min (1 h, 10 min, 20 min) y bloqueado 45 min (30, 5, 10). Productivo 4 h.
    $h = 3600;
    $split = ['work_hours_active_seconds' => 4 * $h, 'lunch_active_seconds' => 1800, 'after_hours_active_seconds' => 5400,
        'work_hours_idle_seconds' => $h, 'lunch_idle_seconds' => 600, 'after_hours_idle_seconds' => 1200,
        'work_hours_locked_seconds' => 1800, 'lunch_locked_seconds' => 300, 'after_hours_locked_seconds' => 600];
    $moved = ['work_hours_active_seconds' => 0, 'lunch_active_seconds' => 0, 'after_hours_active_seconds' => 6 * $h,
        'work_hours_idle_seconds' => 0, 'lunch_idle_seconds' => 0, 'after_hours_idle_seconds' => 5400,
        'work_hours_locked_seconds' => 0, 'lunch_locked_seconds' => 0, 'after_hours_locked_seconds' => 2700];
    $unknown = array_fill_keys(array_keys($split), null);
    $summary = function (string $person, string $day, bool $withSplit) use ($db, $tenant, $split, $h): void {
        $uid = Util::bin($person);
        $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=? ORDER BY starts_at DESC LIMIT 1', [$tenant, $uid])['id'];
        $db->run('INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,locked_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through,window_active_seconds,unproductive_seconds,unclassified_seconds,'
            . implode(',', array_keys($split)) . ") VALUES (?,?,?,?,?,?,?,?,0,0,NULL,'split-test','America/Bogota',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),?,0,0," . implode(',', array_fill(0, count($split), '?')) . ')',
            [$tenant, $day, $uid, $ua, 6 * $h, 5400, 2700, 4 * $h, 6 * $h, ...($withSplit ? array_values($split) : array_fill(0, count($split), null))]);
    };
    $part = function (array $row) use ($split): array { $out = []; foreach (array_keys($split) as $k) { $out[$k] = $row[$k]; } return $out; };
    $read = function (string $person, string $from, string $to) use ($platform): array {
        $r = expect(adminRequest($platform, 'GET', "/users/$person/activity?from=$from&to=$to"), 200, "activity $from $to");
        return [array_column($r['data'], null, 'day'), $r['totals']];
    };
    $week = ['2026-10-05', '2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09'];
    foreach ([$co, $us] as $person) { foreach ([...$week, '2026-10-13'] as $day) { $summary($person, $day, true); } }

    // Festivos y ausencias registrados DESPUES de guardar la actividad (como llegan de One).
    $holiday('2026-10-05', $colombia);                                       // lunes: festivo solo de Colombia
    $holiday('2026-10-06', $usa);                                            // martes: festivo solo de Estados Unidos
    $absence('2026-10-07T13:00:00Z', '2026-10-07T22:00:00Z', true);          // miercoles: vacaciones de dia completo
    $toCancel = $absence('2026-10-08T13:00:00Z', '2026-10-08T22:00:00Z', true); // jueves: vacaciones que luego se anulan
    $absence('2026-10-09T13:00:00Z', '2026-10-09T15:00:00Z', false);         // viernes: permiso parcial 08:00-10:00

    [$days] = $read($co, '2026-10-05', '2026-10-10');
    check($part($days['2026-10-05']) === $moved && $days['2026-10-05']['status'] === 'no_laborable', 'colombian holiday moves the colombian person to after hours ' . json_encode($part($days['2026-10-05'])));
    check($part($days['2026-10-06']) === $split && $days['2026-10-06']['status'] !== 'no_laborable', 'us holiday leaves the colombian person as sent ' . json_encode($part($days['2026-10-06'])));
    check($part($days['2026-10-07']) === $moved && $days['2026-10-07']['status'] === 'no_laborable', 'approved full-day absence moves the day to after hours');
    check($part($days['2026-10-08']) === $moved, 'absence still approved: moved');
    check($part($days['2026-10-09']) === $split && $days['2026-10-09']['workday_expected_seconds'] === 6 * $h, 'partial absence leaves the split as sent ' . json_encode($part($days['2026-10-09'])));
    foreach ($week as $day) { check($days[$day]['active_seconds'] === 6 * $h && $days[$day]['idle_seconds'] === 5400 && $days[$day]['locked_seconds'] === 2700, "totals in use, idle and locked unchanged $day"); }
    [$usDays] = $read($us, '2026-10-05', '2026-10-10');
    check($part($usDays['2026-10-05']) === $split && $usDays['2026-10-05']['status'] !== 'no_laborable', 'colombian holiday leaves the us person as sent');
    check($part($usDays['2026-10-06']) === $moved && $usDays['2026-10-06']['status'] === 'no_laborable', 'us holiday moves the us person to after hours');
    check($part($usDays['2026-10-07']) === $split && $part($usDays['2026-10-08']) === $split && $part($usDays['2026-10-09']) === $split, 'another person absences do not touch the us person');

    // Ausencia anulada: el dia vuelve al reparto del agente (no se perdio nada al moverlo).
    expect(adminRequest($platform, 'PATCH', '/absences/' . $toCancel['id'], ['status' => 'cancelled'], ['if-match' => '"' . $toCancel['version'] . '"']), 200, 'cancel absence');
    [$days, $coTotals] = $read($co, '2026-10-05', '2026-10-10');
    check($part($days['2026-10-08']) === $split && $days['2026-10-08']['workday_expected_seconds'] === 8 * $h, 'cancelled absence restores the split as sent');

    // Jornada esperada y productividad: las mismas de siempre (8 h; 0 y null en el dia libre; 6 h con el permiso parcial).
    $workday = static fn (array $rows) => array_map(static fn ($r) => [$r['expected_seconds'], $r['workday_expected_seconds'], $r['productivity_percent'] === null ? null : (float) $r['productivity_percent']], $rows);
    check($workday($days) === ['2026-10-05' => [0, 0, null], '2026-10-06' => [9 * $h, 8 * $h, 50.0], '2026-10-07' => [0, 0, null], '2026-10-08' => [9 * $h, 8 * $h, 50.0], '2026-10-09' => [9 * $h, 6 * $h, 66.67]],
        'colombian expected workday and productivity unchanged ' . json_encode($workday($days)));
    [$usDays, $usTotals] = $read($us, '2026-10-05', '2026-10-10');
    check($workday($usDays) === ['2026-10-05' => [9 * $h, 8 * $h, 50.0], '2026-10-06' => [0, 0, null], '2026-10-07' => [9 * $h, 8 * $h, 50.0], '2026-10-08' => [9 * $h, 8 * $h, 50.0], '2026-10-09' => [9 * $h, 8 * $h, 50.0]],
        'us expected workday and productivity unchanged ' . json_encode($workday($usDays)));
    check($coTotals['workday_expected_seconds'] === 22 * $h && $coTotals['productivity_percent'] == 54.55 && $usTotals['workday_expected_seconds'] === 32 * $h && $usTotals['productivity_percent'] == 50,
        'period workday and productivity unchanged ' . json_encode([$coTotals['productivity_percent'], $usTotals['productivity_percent']]));

    // Totales del periodo: dos dias libres de la persona de Colombia (festivo y vacaciones), uno de la de Estados Unidos.
    $coExpected = ['work_hours_active_seconds' => 12 * $h, 'lunch_active_seconds' => 5400, 'after_hours_active_seconds' => 16200 + 12 * $h,
        'work_hours_idle_seconds' => 3 * $h, 'lunch_idle_seconds' => 1800, 'after_hours_idle_seconds' => 3600 + 10800,
        'work_hours_locked_seconds' => 5400, 'lunch_locked_seconds' => 900, 'after_hours_locked_seconds' => 1800 + 5400];
    $usExpected = ['work_hours_active_seconds' => 16 * $h, 'lunch_active_seconds' => 7200, 'after_hours_active_seconds' => 21600 + 6 * $h,
        'work_hours_idle_seconds' => 4 * $h, 'lunch_idle_seconds' => 2400, 'after_hours_idle_seconds' => 4800 + 5400,
        'work_hours_locked_seconds' => 7200, 'lunch_locked_seconds' => 1200, 'after_hours_locked_seconds' => 2400 + 2700];
    check($part($coTotals) === $coExpected && $part($usTotals) === $usExpected, 'period totals add the moved days ' . json_encode([$part($coTotals), $part($usTotals)]));
    foreach ([[$coTotals, 'colombia'], [$usTotals, 'us']] as [$t, $who]) {
        check($t['work_hours_active_seconds'] + $t['lunch_active_seconds'] + $t['after_hours_active_seconds'] === $t['active_seconds'] && $t['active_seconds'] === 5 * 6 * $h, "period in use unchanged and fully split ($who)");
    }
    $people = array_column(expect(adminRequest($platform, 'GET', '/reports/people?from=2026-10-05&to=2026-10-10'), 200, 'people report')['data'], 'totals', 'user_id');
    check($part($people[$co]) === $coExpected && $part($people[$us]) === $usExpected, '/reports/people agrees with /users/{id}/activity ' . json_encode([$part($people[$co]), $part($people[$us])]));

    // Festivo agregado despues sobre un dia ya guardado: se refleja al leer, solo para el calendario de la persona; al
    // borrarlo vuelve el reparto del agente.
    check($part($read($co, '2026-10-13', '2026-10-14')[0]['2026-10-13']) === $split, 'ordinary tuesday as sent');
    $late = $holiday('2026-10-13', $colombia);
    [$late13] = $read($co, '2026-10-13', '2026-10-14');
    check($part($late13['2026-10-13']) === $moved && $late13['2026-10-13']['status'] === 'no_laborable', 'holiday added after the activity moves the stored day');
    check($part($read($us, '2026-10-13', '2026-10-14')[0]['2026-10-13']) === $split, 'late colombian holiday does not touch the us person');
    expect(adminRequest($platform, 'DELETE', "/schedules/holidays/$late"), 204, 'remove late holiday');
    check($part($read($co, '2026-10-13', '2026-10-14')[0]['2026-10-13']) === $split, 'removed holiday restores the split as sent');

    // Dia libre sin reparto del agente: sigue desconocido (null), en el dia y en el periodo.
    $summary($co, '2026-10-14', false);
    $holiday('2026-10-14', $colombia);
    [$nullDays, $nullTotals] = $read($co, '2026-10-14', '2026-10-15');
    check($part($nullDays['2026-10-14']) === $unknown && $nullDays['2026-10-14']['status'] === 'no_laborable' && $nullDays['2026-10-14']['active_seconds'] === 6 * $h, 'day off without split stays null');
    check($part($nullTotals) === $unknown, 'period without split stays null');

    // day_summary sigue guardando el reparto del agente: la regla se aplica al leer (una sola fuente).
    $stored = $db->one('SELECT ' . implode(',', array_keys($split)) . ' FROM day_summary WHERE tenant_id=? AND user_id=? AND day=?', [$tenant, $u['id'], '2026-10-05']);
    check(array_map('intval', $stored) === $split, 'stored split untouched');
    echo 'PASS holiday split (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
