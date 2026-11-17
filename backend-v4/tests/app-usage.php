<?php
declare(strict_types=1);
use Keeper\{AppUsage,Database,ProductivityWorker,Util};

// Uso por app de la clasificacion desde app_usage_daily (0074, 2026-11-17). GET /app-classification tiene que dar lo mismo que
// la consulta anterior sobre episodes, que se corre aqui mismo para comparar: procesos, sitios (site:), apps de sistema, varias
// personas, episodios de noche y de medianoche, llegadas tardias y el tope de 300.

/** Cliente aislado con $n personas, cada una con su equipo; asignaciones desde hace 60 dias y llegada tardia de 40. */
function appUsageFixture(Database $db, int $n): array
{
    $u = secondTenant($db); $t = $u['tenant_id'];
    for ($w = 1; $w <= 7; $w++) { $db->run('INSERT INTO schedule_days (tenant_id,schedule_id,weekday) VALUES (?,?,?)', [$t, $u['schedule_id'], $w]); }
    $db->run('UPDATE retention_settings SET late_arrival_days=40 WHERE tenant_id=?', [$t]);
    $db->run('UPDATE user_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 60 DAY WHERE tenant_id=?', [$t]);
    $people = [];
    for ($i = 0; $i < $n; $i++) {
        if ($i === 0) { $user = $u['id']; $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $user])['id']; }
        else {
            $user = Util::bin(Util::uuid()); $ua = Util::bin(Util::uuid());
            $db->run('INSERT INTO users (tenant_id,id,display_name,firm_id,site_id,area_id,position_id,schedule_id) VALUES (?,?,?,?,?,?,?,?)', [$t, $user, "uso $i", $u['firm_id'], $u['site_id'], $u['area_id'], $u['position_id'], $u['schedule_id']]);
            $db->run('INSERT INTO user_assignments (tenant_id,id,user_id,firm_id,site_id,area_id,position_id,schedule_id,starts_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 60 DAY)',
                [$t, $ua, $user, $u['firm_id'], $u['site_id'], $u['area_id'], $u['position_id'], $u['schedule_id']]);
        }
        $device = Util::bin(Util::uuid()); $da = Util::bin(Util::uuid());
        $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities) VALUES (?,?,?,?,'4.0','test','test',1,'[]')", [$t, $device, $user, "uso-$i"]);
        $db->run("INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 60 DAY,'uso')", [$t, $da, $device, $user]);
        $people[] = ['user' => $user, 'ua' => $ua, 'device' => $device, 'da' => $da];
    }
    return ['tenant' => $t, 'tid' => Util::id($t), 'people' => $people];
}

/** Episodio a una hora local de Bogota; marca sus dias locales del inicio al fin, como Ingest::markDays. */
function appUsageEpisode(Database $db, array $fx, int $person, string $local, int $seconds, string $process, ?string $site = null, ?int $active = null): void
{
    $zone = new DateTimeZone('America/Bogota'); $p = $fx['people'][$person]; $active ??= $seconds;
    $a = (new DateTimeImmutable($local, $zone))->setTimezone(new DateTimeZone('UTC')); $b = $a->modify("+$seconds seconds");
    $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,site,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,0,?)',
        [$fx['tenant'], $p['device'], Util::bin(Util::uuid()), $p['user'], $p['da'], $p['ua'], $a->format('Y-m-d'), $a->format('Y-m-d H:i:s'), $b->format('Y-m-d H:i:s'), $process, $site, $active, $seconds - $active, random_bytes(32)]);
    $last = $b->modify('-1 second')->setTimezone($zone)->format('Y-m-d');
    for ($d = $a->setTimezone($zone)->format('Y-m-d'); $d <= $last; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
        $db->run('INSERT INTO rollup_days (tenant_id,day) VALUES (?,?) ON DUPLICATE KEY UPDATE dirty=TRUE,input_revision=input_revision+1,finalized_at=NULL', [$fx['tenant'], $d]);
    }
}

/** [clave, segundos, personas] con el orden de la respuesta (segundos desc, clave). $sql: la consulta de antes o la nueva. */
function appUsageQuery(Database $db, string $tenant, bool $previous): array
{
    $sql = $previous
        ? "SELECT IF(site IS NULL,process_name,CONCAT('site:',site)) k,SUM(active_seconds) a,COUNT(DISTINCT user_id) p FROM episodes WHERE tenant_id=? AND event_date>=UTC_DATE()-INTERVAL 30 DAY GROUP BY k ORDER BY a DESC LIMIT 300"
        : 'SELECT app_key k,SUM(active_seconds) a,COUNT(DISTINCT user_id) p FROM app_usage_daily WHERE tenant_id=? AND day>=UTC_DATE()-INTERVAL 30 DAY GROUP BY app_key ORDER BY a DESC LIMIT 300';
    $out = array_map(fn (array $r): array => [$r['k'], (int) $r['a'], (int) $r['p']], $db->run($sql, [$tenant])->fetchAll());
    usort($out, fn (array $x, array $y): int => $y[1] <=> $x[1] ?: strcmp($x[0], $y[0]));
    return $out;
}

/** Lo que muestra la clasificacion como uso (las entradas con uso), en el orden de la respuesta. */
function appUsageApi(array $admin): array
{
    $apps = expect(adminRequest($admin, 'GET', '/app-classification'), 200, 'classification overview')['apps'];
    return array_values(array_map(fn (array $a): array => [$a['key'], $a['active_seconds_30d'], $a['people_30d']], array_filter($apps, fn (array $a): bool => $a['active_seconds_30d'] > 0 || $a['people_30d'] > 0)));
}

function appUsageBackfill(array $args): array
{
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/backfill-app-usage.php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($process), $out, $err];
}

function appUsageTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $fx = appUsageFixture($db, 3); $t = $fx['tenant'];
    $admin = sharedPlatform($db); $admin['tenant'] = $t;
    $day = fn (int $ago): string => (new DateTimeImmutable('today', new DateTimeZone('America/Bogota')))->modify("-$ago day")->format('Y-m-d');
    $ep = function (int $p, int $ago, string $time, int $s, string $process, ?string $site = null, ?int $active = null) use ($db, $fx, $day): void { appUsageEpisode($db, $fx, $p, $day($ago) . " $time", $s, $process, $site, $active); };
    $work = function (array $f) use ($db): void { for ($i = 0; $i < 10 && (new ProductivityWorker($db))->run($f['tid'], 366, 300)['days'] > 0; $i++) {} };
    $rows = fn (): array => $db->run('SELECT day,user_id,app_key,active_seconds FROM app_usage_daily WHERE tenant_id=? ORDER BY day,user_id,app_key', [$t])->fetchAll();

    // Persona 0: Word, Facebook en Chrome, sistema (Keeper y bloqueo), el borde de los 30 dias y uso de hace 33 dias.
    $ep(0, 1, '09:00', 1800, 'WINWORD'); $ep(0, 1, '10:00', 600, 'chrome', 'Facebook'); $ep(0, 2, '09:00', 1200, 'WINWORD');
    $ep(0, 10, '11:00', 300, 'Keeper.Session'); $ep(0, 10, '12:00', 120, 'LockApp'); $ep(0, 29, '09:00', 900, 'EXCEL');
    $ep(0, 30, '12:00', 500, 'borde.exe'); $ep(0, 33, '12:00', 700, 'viejo.exe');
    // Persona 1: Word, Chrome sin sitio, de noche (21:00 en Bogota ya es la fecha UTC siguiente, y ese dia local nadie
    // trabaja) y un episodio que cruza la medianoche local.
    $ep(1, 1, '09:00', 600, 'WINWORD'); $ep(1, 2, '15:00', 300, 'chrome'); $ep(1, 5, '21:00', 1500, 'nocturno.exe'); $ep(1, 7, '23:50', 1200, 'medianoche.exe');
    // Persona 2: otro sitio, Facebook tambien y una ventana sin actividad (cuenta la persona con 0 s, como antes).
    $ep(2, 1, '11:00', 400, 'chrome', 'YouTube'); $ep(2, 3, '10:00', 450, 'chrome', 'Facebook'); $ep(2, 8, '10:00', 600, 'inactivo.exe', null, 0);
    check(!$db->one('SELECT 1 x FROM rollup_days WHERE tenant_id=? AND day=?', [$t, $day(4)]), 'fixture: the UTC date of the night episode has no local day of its own to recalculate');
    $collation = fn (string $table, string $column): ?string => $db->one('SELECT collation_name c FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$table, $column])['c'] ?? null;
    check($collation('app_usage_daily', 'app_key') !== null && $collation('app_usage_daily', 'app_key') === $collation('episodes', 'process_name'), 'app_key uses the collation of episodes.process_name (same groups)');

    // 1) El calculo llena la tabla y la clasificacion da lo mismo que la consulta anterior.
    $work($fx);
    $api = appUsageApi($admin); $byKey = array_column($api, null, 0);
    check($api === appUsageQuery($db, $t, true), 'classification usage equals the previous query on episodes ' . json_encode($api));
    check(($byKey['site:Facebook'] ?? null) === ['site:Facebook', 1050, 2] && ($byKey['site:YouTube'] ?? null) === ['site:YouTube', 400, 1]
        && ($byKey['Keeper.Session'] ?? null) === ['Keeper.Session', 300, 1] && ($byKey['LockApp'] ?? null) === ['LockApp', 120, 1], 'site: keys and system apps counted');
    check(($byKey['WINWORD'] ?? null) === ['WINWORD', 3600, 2] && ($byKey['nocturno.exe'] ?? null) === ['nocturno.exe', 1500, 1] && ($byKey['medianoche.exe'] ?? null) === ['medianoche.exe', 1200, 1],
        'several people per key; night and midnight episodes counted whole');
    check(($byKey['inactivo.exe'] ?? null) === ['inactivo.exe', 0, 1] && !isset($byKey['viejo.exe']), 'idle-only window counts the person; older than 30 days does not count');
    check((bool) $db->one("SELECT 1 x FROM app_usage_daily WHERE tenant_id=? AND app_key='viejo.exe'", [$t]), 'the old date is in the table: the 30-day window applies when reading');

    // 2) Recalcular reemplaza (no suma) y un episodio tardio entra al recalcular su dia.
    $filled = $rows();
    $db->run('UPDATE rollup_days SET dirty=TRUE,input_revision=input_revision+1 WHERE tenant_id=?', [$t]); $work($fx);
    check($rows() === $filled, 'recalculating the same days rewrites the same rows (no duplicates)');
    $ep(2, 2, '16:00', 900, 'tarde.exe'); $ep(0, 1, '15:00', 300, 'WINWORD');
    check(!isset(array_column(appUsageApi($admin), null, 0)['tarde.exe']), 'a late episode is in the usage once its day is recalculated, not before');
    $work($fx);
    $api = appUsageApi($admin); $byKey = array_column($api, null, 0);
    check($api === appUsageQuery($db, $t, true) && ($byKey['tarde.exe'] ?? null) === ['tarde.exe', 900, 1] && $byKey['WINWORD'][1] === 3900, 'late episodes: the day is recalculated and the usage matches again');

    // 3) Dos escrituras de la misma fecha: la de datos mas viejos nunca pisa a la mas nueva (recalculos vecinos, llenado).
    $filled = $rows(); $date = $filled[count($filled) - 1]['day'];
    $times = $db->one('SELECT UTC_TIMESTAMP(6)-INTERVAL 1 HOUR old,UTC_TIMESTAMP(6) now');
    AppUsage::collect($db, $t, $date, $date, 'app_usage_probe');
    $db->run('UPDATE app_usage_probe SET active_seconds=active_seconds+1000');
    $stale = $db->transaction(fn (): array => AppUsage::write($db, $t, $date, $date, $times['old'], 'app_usage_probe'));
    check($stale === ['days' => [], 'rows' => 0] && $rows() === $filled, 'a write with older data leaves the date as it was');
    $newer = $db->transaction(fn (): array => AppUsage::write($db, $t, $date, $date, $times['now'], 'app_usage_probe'));
    check($newer['days'] === [$date] && $rows() !== $filled, 'a write with newer data replaces the date');
    AppUsage::collect($db, $t, $date, $date, 'app_usage_probe');
    $db->transaction(fn (): array => AppUsage::write($db, $t, $date, $date, $db->one('SELECT UTC_TIMESTAMP(6) n')['n'], 'app_usage_probe'));
    $db->run('DROP TEMPORARY TABLE app_usage_probe');
    check($rows() === $filled, 'and the next write from episodes restores it');

    // 4) Llenado inicial (tools/backfill-app-usage.php) sobre la tabla vacia, como al desplegar.
    $k3day = $day(2); $p0 = $fx['people'][0];
    $db->run("INSERT INTO episode_daily (tenant_id,day,user_id,user_assignment_id,device_id,process_name,category,active_seconds,idle_seconds,episode_count,calculation_version,calculated_at,data_through)
        VALUES (?,?,?,?,?,'__k3_daily__','unclassified',7200,0,0,'k3-import-v2',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$t, $k3day, $p0['user'], $p0['ua'], $p0['device']]);
    $db->run("INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through)
        VALUES (?,?,?,?,7200,0,0,32400,22,0,'k3-import-v2','America/Bogota',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE calculation_version='k3-import-v2',active_seconds=7200", [$t, $k3day, $p0['user'], $p0['ua']]);
    $k3 = fn (): array => [$db->run("SELECT * FROM episode_daily WHERE tenant_id=? AND calculation_version LIKE 'k3-import-%'", [$t])->fetchAll(),
        $db->run("SELECT * FROM day_summary WHERE tenant_id=? AND calculation_version LIKE 'k3-import-%'", [$t])->fetchAll()];
    $k3Before = $k3();
    check(count($k3Before[0]) === 1 && count($k3Before[1]) === 1, 'fixture: one day with k3-import aggregates');
    $expected = appUsageQuery($db, $t, true);
    $db->run('DELETE FROM app_usage_daily WHERE tenant_id=?', [$t]); $db->run('DELETE FROM app_usage_days WHERE tenant_id=?', [$t]);
    check(appUsageApi($admin) === [], 'empty table (just deployed): no usage until the backfill runs');
    [$code, $out, $err] = appUsageBackfill(['--tenant=' . $fx['tid']]);
    check($code === 0 && $err === '' && str_contains($out, 'listo: 1 clientes, ') && substr_count($out, '[1/1] ') >= 31, 'backfill CLI: one line per date and a summary ' . $out . $err);
    check(appUsageApi($admin) === $expected, 'backfill: the classification usage equals the previous query');
    $backfilled = $rows();
    check(!array_filter($backfilled, fn (array $r): bool => $r['app_key'] === 'viejo.exe'), 'backfill covers the dates the classification reads (not 33 days ago)');
    [$code, $out] = appUsageBackfill(['--tenant=' . $fx['tid']]);
    check($code === 0 && $rows() === $backfilled, 'backfill is idempotent: a second run leaves the same rows');
    check($k3() === $k3Before, 'backfill leaves the k3-import aggregates alone');
    // Una fecha que el calculo escribio con datos mas nuevos que el llenado: el llenado no la toca.
    $kept = $backfilled[count($backfilled) - 1]['day'];
    $db->run("UPDATE app_usage_days SET data_through='2099-01-01 00:00:00' WHERE tenant_id=? AND day=?", [$t, $kept]);
    $db->run('UPDATE app_usage_daily SET active_seconds=active_seconds+7 WHERE tenant_id=? AND day=?', [$t, $kept]);
    $marked = $rows();
    [$code, $out] = appUsageBackfill(['--tenant=' . $fx['tid']]);
    check($code === 0 && str_contains($out, "$kept: sin cambios") && $rows() === $marked, 'backfill never replaces a date written with newer data ' . $out);
    $db->run('DELETE FROM app_usage_days WHERE tenant_id=? AND day=?', [$t, $kept]);
    check(appUsageBackfill(['--tenant=' . $fx['tid']])[0] === 0 && $rows() === $backfilled, 'and rewrites it from episodes once that date is not newer');
    check(appUsageBackfill(['--tenant=' . Util::uuid()])[0] === 1, 'backfill: unknown tenant is an error');
    // El calculo de un dia con agregados k3-import: los deja (regla existente) y el uso sigue igual a la consulta anterior.
    $db->run('UPDATE rollup_days SET dirty=TRUE,input_revision=input_revision+1 WHERE tenant_id=? AND day=?', [$t, $k3day]); $work($fx);
    check($k3() === $k3Before && appUsageApi($admin) === appUsageQuery($db, $t, true), 'recalculating a k3-import day keeps those aggregates; usage still matches');

    // 5) Mas de 300 claves: el mismo tope de 300 (las 5 mas chicas quedan fuera); claves que solo cambian en mayusculas se
    // agrupan igual que antes (intercalacion de process_name; la que se muestra de las dos es cualquiera, antes y ahora).
    $fx2 = appUsageFixture($db, 2); $admin2 = sharedPlatform($db); $admin2['tenant'] = $fx2['tenant'];
    for ($i = 1; $i <= 305; $i++) { appUsageEpisode($db, $fx2, $i % 2, $day(1) . ' 08:00', 1000 + $i, sprintf('app%03d.exe', $i)); }
    $work($fx2);
    $api = appUsageApi($admin2);
    check(count($api) === 300 && $api === appUsageQuery($db, $fx2['tenant'], true) && $api[299][0] === 'app006.exe', 'same 300 cap as the previous query');
    appUsageEpisode($db, $fx2, 0, $day(2) . ' 09:00', 5000, 'Excel'); appUsageEpisode($db, $fx2, 1, $day(3) . ' 09:00', 6000, 'EXCEL');
    $work($fx2);
    $lower = function (array $rows): array { $rows = array_map(fn (array $r): array => [strtolower($r[0]), $r[1], $r[2]], $rows); usort($rows, fn (array $x, array $y): int => $y[1] <=> $x[1] ?: strcmp($x[0], $y[0])); return $rows; };
    $new = appUsageQuery($db, $fx2['tenant'], false);
    check($lower($new) === $lower(appUsageQuery($db, $fx2['tenant'], true)) && $lower($new)[0] === ['excel', 11000, 2], 'case-only variants grouped as before ' . json_encode($new[0]));
    echo 'PASS app usage (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
