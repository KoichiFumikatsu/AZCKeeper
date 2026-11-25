<?php
declare(strict_types=1);
use Keeper\{AccessLogTail,AdminAuth,CronRun,Database,EngineHealthWorker,EngineModules,Util};

// Estado de los modulos del motor (fase 2, plan 2026-11-25): catalogo, calculo por familia, guardado y fallas aisladas.
function engineModulesCatalogTests(): void
{
    $before = $GLOBALS['checks'];
    check(count(EngineModules::LIST) === 31 && count(array_filter(EngineModules::LIST, fn ($m) => $m['per_device'])) === 20, '31 modules, 20 measured device by device');
    foreach (EngineModules::LIST as $code => $m) {
        check((bool) preg_match('/^[a-z0-9]{2,32}$/D', $code) && $m['name'] !== '' && $m['brings'] !== '' && $m['from'] !== '' && in_array($m['origin'], ['device', 'server', 'external'], true), "module $code has its texts");
        check(count($m['steps']) === 5 && count($m['texts']) === 5 && !array_diff($m['steps'], ['ok', 'na', 'off']) && $m['fail_step'] >= 0 && $m['fail_step'] < 5 && method_exists(EngineHealthWorker::class, $m['family']), "module $code has five steps and a family");
        check(!$m['per_device'] || $m['origin'] === 'device', "module $code: only a device module is measured by device");
    }
    $source = file_get_contents(dirname(__DIR__) . '/src/EngineHealthWorker.php');
    check(!preg_match('/FOR UPDATE|LOCK IN SHARE|FROM episodes\b|JOIN episodes\b/i', $source), 'the worker neither locks nor reads episodes');
    echo 'PASS engine modules catalog (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineHealthTests(Database $db): void
{
    engineModulesCatalogTests();
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t);
    $today = (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d');
    $device = fn (string $k) => $db->one("SELECT id FROM devices WHERE tenant_id=? AND user_id=? ORDER BY created_at LIMIT 1", [$t, $o[$k]['id']])['id'];
    $names = ['zafra', 'bl1', 'bl2', 'juan', 'ag808', 'agTorre', 'jur808', 'coord2']; $dev = []; foreach ($names as $k) { $dev[$k] = $device($k); }
    $db->run("UPDATE devices SET agent_version='4.0.30',cpu='cpu',disk_bytes=1000,specs='{\"serial_number\":\"S1\"}',encryption_state='unknown' WHERE tenant_id=?", [$t]);
    $report = fn (string $k, array $controls, string $ago = '1 HOUR') => $db->run("INSERT INTO security_reports (tenant_id,device_id,event_id,observed_at,report_hash,controls) VALUES (?,?,?,UTC_TIMESTAMP(6)-INTERVAL $ago,?,?)", [$t, $dev[$k], Util::bin(Util::uuid()), random_bytes(32),
        Util::json(array_map(fn ($id, $x) => ['control_id' => $id, 'state' => $x[0], 'error_code' => $x[1] ?? null], array_keys($controls), $controls))]);
    $notice = function (string $k, string $component, string $code, int $n = 1, string $ago = '1 HOUR') use ($db, $t, $dev): void {
        for ($i = 0; $i < $n; $i++) { $db->run("INSERT INTO client_logs (tenant_id,device_id,event_id,at,received_at,level,code,component,body_hash) VALUES (?,?,?,UTC_TIMESTAMP(6)-INTERVAL $ago,UTC_TIMESTAMP(6)-INTERVAL $ago,'info',?,?,?)", [$t, $dev[$k], Util::bin(Util::uuid()), $code, $component, random_bytes(32)]); }
    };
    $base = ['WebEnforcer' => ['applied'], 'InstallEnforcer' => ['unknown', 'audit_not_blocking'], 'UpdateManager' => ['applied'], 'RestorePoint' => ['applied'], 'TimeSync' => ['applied'], 'LocalAccountHardening' => ['unknown', 'waiting_panel'], 'Location' => ['unknown', 'disabled'], 'PowerScheduler' => ['applied'], 'LegacyK3' => ['applied'], 'SmartAppControl' => ['applied']];
    foreach (array_diff($names, ['jur808']) as $k) { $report($k, $base); }
    $report('bl2', ['WebEnforcer' => ['failed', 'X']], '1 DAY');
    $log = null;
    $run = function () use ($db, $tid, &$log): array { return (new EngineHealthWorker($db, $log))->run($tid); };
    $m = fn (string $code): array => (function () use ($db, $t, $code): array { $r = $db->one('SELECT * FROM module_health WHERE tenant_id=? AND module=?', [$t, $code]); foreach (['steps', 'failures', 'facts'] as $k) { $r[$k] = json_decode($r[$k], true); } return $r; })();
    $d = fn (string $code, string $k): array => (function () use ($db, $t, $dev, $code, $k): array { $r = $db->one('SELECT state,reason,amount FROM module_health_devices WHERE tenant_id=? AND module=? AND device_id=?', [$t, $code, $dev[$k]]); return $r ? [$r['state'], $r['reason'], $r['amount'] === null ? null : (int) $r['amount']] : []; })();
    $codes = fn (array $h): array => array_column($h['failures'], 'amount', 'code');

    // 0) Nadie reporta nada: lo del reporte falla (no es «apagado»); lo del dia espera; cada apagado dice su motivo.
    $db->run('DELETE FROM security_reports WHERE tenant_id=?', [$t]); $run();
    $n0 = (int) $db->one("SELECT COUNT(*) n FROM devices WHERE tenant_id=? AND status='active'", [$t])['n'];
    check($m('web')['state'] === 'failing' && $codes($m('web')) === ['no_report' => $n0] && $m('web')['steps'][0] === 'failing', 'nobody reports: the module fails ' . json_encode($m('web')['failures']));
    check($m('actividad')['state'] === 'off' && $m('actividad')['failures'] === [['code' => 'no_data_today', 'step' => 0, 'warn' => true, 'amount' => $n0]] && $codes($m('ingreso')) === ['no_notice' => $n0], 'nothing today yet: off, with its reason');
    check($codes($m('ordenes')) === ['no_orders' => null] && $codes($m('cumplimiento')) === ['no_alerts' => null] && $m('productividad')['state'] === 'failing' && $codes($m('productividad')) === ['cron_never' => null], 'off says why; never calculated is a failure');
    foreach (EngineModules::LIST as $code => $_) { check($m($code)['state'] !== 'off' || $m($code)['failures'] !== [], "off with a reason: $code"); }
    $db->run('DELETE FROM module_health WHERE tenant_id=?', [$t]); $db->run('DELETE FROM module_health_devices WHERE tenant_id=?', [$t]);
    foreach (array_diff($names, ['jur808']) as $k) { $report($k, $base); }
    $report('bl2', ['WebEnforcer' => ['failed', 'X']], '1 DAY');

    // 1) Una vuelta: una fila por modulo y una por equipo activo en los de equipo.
    $r = $run();
    check($r['modules'] === 31 && $r['failed'] === 0 && $r['tenants'] === 1, 'every module calculated ' . json_encode($r));
    $active = (int) $db->one("SELECT COUNT(*) n FROM devices WHERE tenant_id=? AND status='active'", [$t])['n'];
    check((int) $db->one('SELECT COUNT(*) n FROM module_health WHERE tenant_id=?', [$t])['n'] === 31 && (int) $db->one('SELECT COUNT(*) n FROM module_health_devices WHERE tenant_id=?', [$t])['n'] === 20 * $active, 'one row per module and per device');
    // 2) Controles.
    check($m('web')['state'] === 'ok' && (int) $m('web')['with_data'] === $active - 1 && (int) $m('web')['expected'] === $active && $d('web', 'bl1') === ['ok', 'applied', null] && $d('web', 'bl2') === ['ok', 'applied', null], 'web: newest report wins');
    check($d('web', 'jur808') === ['missing', 'no_report', null] && $d('usb', 'bl1') === ['missing', 'agent_old', null] && $m('usb')['state'] === 'off' && $codes($m('usb')) === ['agent_old' => $active - 1], 'without report, and without that control in the report');
    $h = $m('instalacion'); check($h['state'] === 'ok' && $h['failures'][0] === ['code' => 'audit_not_blocking', 'step' => 0, 'warn' => true, 'amount' => $active - 1] && $h['steps'][0] === 'warn' && $d('instalacion', 'bl1') === ['ok', 'audit_not_blocking', null], 'only warns is a warning, not a failure ' . json_encode($h['failures']));
    $report('bl1', ['InstallEnforcer' => ['failed', 'InvalidOperationException'], 'UpdateManager' => ['failed', 'release_rolled_back']] + $base, '10 MINUTE'); $run();
    $h = $m('instalacion'); check($h['state'] === 'failing' && $h['steps'][0] === 'failing' && $codes($h) === ['InvalidOperationException' => 1, 'audit_not_blocking' => $active - 2] && $d('instalacion', 'bl1') === ['failing', 'InvalidOperationException', null], 'one device failing makes the module fail');
    $h = $m('actualizaciones'); check($h['state'] === 'failing' && $h['facts']['versions'] === ['4.0.30' => $active] && $codes($h) === ['release_rolled_back' => 1], 'updates with the versions');
    $notice('juan', 'RestorePoint', 'restore_point_failed', 2); $notice('zafra', 'RestorePoint', 'restore_point_failed', 1, '30 HOUR'); $run();
    check($m('restauracion')['state'] === 'failing' && $d('restauracion', 'juan') === ['failing', 'restore_point_failed', 2] && $d('restauracion', 'zafra') === ['ok', 'applied', null], 'a notice of the last 24 hours, not older');
    // 3) Endurecimiento y ubicacion.
    check($codes($m('endurecimiento')) === ['waiting_order' => $active - 1] && $codes($m('ubicacion')) === ['disabled' => $active - 1] && $m('endurecimiento')['state'] === 'off' && $d('endurecimiento', 'bl1') === ['off', 'waiting_order', null] && $m('ubicacion')['state'] === 'off' && $d('ubicacion', 'bl1') === ['off', 'disabled', null], 'waiting the order and disabled are off');
    foreach (['bl1' => ['hardened', 'step_7'], 'bl2' => ['recovery_required', 'step_3'], 'juan' => ['pending', 'step_4']] as $k => [$s, $step]) { $db->run('INSERT INTO device_hardening_status (tenant_id,device_id,state,last_step,reported_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6))', [$t, $dev[$k], $s, $step]); }
    $run(); check($d('endurecimiento', 'bl1') === ['ok', 'done', 7] && $d('endurecimiento', 'bl2') === ['failing', 'recovery_required', 3] && $d('endurecimiento', 'juan') === ['ok', 'in_progress', 4] && $m('endurecimiento')['state'] === 'failing', 'hardening states and steps');
    $report('bl1', ['LocalAccountHardening' => ['unknown', 'pending_logoff']] + $base, '1 MINUTE'); $run();
    check($d('endurecimiento', 'bl1') === ['ok', 'pending_logoff', 7], 'hardened, the person must sign out');
    // 4) Avisos: sesion, ingreso; actividad con cortes y resumen viejo.
    $notice('zafra', 'SessionSupervisor', 'session_capture_lost', 19); $notice('bl1', 'Presence', 'first_login'); $notice('bl1', 'ActivityTracker', 'capture_gap', 3);
    $snap = fn (string $k, string $received, string $first) => $db->run("INSERT INTO activity_snapshots (tenant_id,device_id,day,snapshot_id,sequence,user_id,device_assignment_id,active_seconds,idle_seconds,body_hash,received_at,call_seconds,first_activity_at,sample_count) VALUES (?,?,?,?,1,?,?,600,60,?,UTC_TIMESTAMP(6)-INTERVAL $received,120,UTC_TIMESTAMP(6)-INTERVAL $first,10)",
        [$t, $dev[$k], $today, Util::bin(Util::uuid()), $o[$k]['id'], (function () use ($db, $t, $dev, $o, $k) { $a = Util::bin(Util::uuid()); $db->run("INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,'2026-09-01','health')", [$t, $a, $dev[$k], $o[$k]['id']]); return $a; })(), random_bytes(32)]);
    $snap('bl1', '1 MINUTE', '3 HOUR'); $snap('bl2', '1 MINUTE', '3 HOUR'); $snap('juan', '3 HOUR', '4 HOUR');
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 5 DAY WHERE tenant_id=? AND id=?', [$t, $dev['coord2']]);
    $run();
    check($d('sesion', 'zafra') === ['failing', 'session_capture_lost', 19] && $d('sesion', 'bl1') === ['ok', 'none', null] && $codes($m('sesion')) === ['session_capture_lost' => 1] && $m('sesion')['facts']['notices'] === 19, 'capture lost, with its count');
    check($d('ingreso', 'bl1') === ['ok', 'first_login', 1] && $d('ingreso', 'bl2') === ['missing', 'no_notice', null] && $m('ingreso')['state'] === 'ok', 'first login of the day');
    check($d('actividad', 'bl1') === ['failing', 'capture_gap', 3] && $d('actividad', 'juan') === ['failing', 'stale', null] && $d('actividad', 'bl2') === ['ok', 'today', null] && $d('actividad', 'zafra') === ['missing', 'no_data_today', null], 'activity: gap, stale summary, today and nothing');
    check((int) $m('actividad')['with_data'] === 3 && (int) $m('actividad')['expected'] === $active - 1, 'expected: devices seen in 24 hours');
    $h = $m('llamadas'); check($h['state'] === 'failing' && $codes($h) === ['per_app_missing' => null] && $h['steps'][1] === 'failing' && $d('llamadas', 'bl1') === ['ok', 'today', 120], 'call time per application does not arrive before 4.0.31');
    $db->run("UPDATE devices SET agent_version='4.0.31' WHERE tenant_id=? AND id=?", [$t, $dev['bl1']]); $run(); check($m('llamadas')['state'] === 'ok', 'and it does from 4.0.31');
    // 5) Ventanas por persona, sitios y clasificacion.
    $ua = fn (string $k) => $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $o[$k]['id']])['id'];
    $db->run("INSERT INTO episode_daily (tenant_id,day,user_id,user_assignment_id,device_id,process_name,category,active_seconds,idle_seconds,episode_count,calculation_version,calculated_at,data_through,first_activity,last_activity) VALUES (?,?,?,?,?,'chrome','productive',900,0,5,'h',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),(?,?,?,?,?,'raro','unclassified',100,0,1,'h',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$t, $today, $o['bl1']['id'], $ua('bl1'), $dev['bl1'], $t, $today, $o['bl1']['id'], $ua('bl1'), $dev['bl1']]);
    $db->run('INSERT INTO app_usage_daily (tenant_id,day,user_id,app_key,active_seconds) VALUES (?,UTC_DATE(),?,?,300),(?,UTC_DATE(),?,?,100)', [$t, $o['bl1']['id'], 'site:Gmail', $t, $o['bl1']['id'], 'site:' . Keeper\Ingest::UNKNOWN_SITE]);
    $run();
    $h = $m('apps'); check($h['state'] === 'failing' && $codes($h) === ['no_windows' => 2] && (int) $h['with_data'] === 1 && (int) $h['expected'] === 3 && (int) $h['with_data'] <= (int) $h['expected'], 'people with activity for hours and no windows ' . json_encode([$h['failures'], $h['with_data'], $h['expected']]));
    $h = $m('sitios'); check($h['state'] === 'ok' && $h['failures'] === [['code' => 'unknown_pages', 'step' => 3, 'warn' => true, 'amount' => 25]] && $h['steps'][3] === 'warn', 'unrecognized pages are a warning with its share');
    check($codes($m('clasificacion')) === ['unclassified' => 10] && $m('clasificacion')['state'] === 'ok', 'unclassified time, as a share');
    // 6) Inventario: un campo que no llega de nadie falla; el que falta en alguno avisa.
    $db->run("UPDATE devices SET specs='{}' WHERE tenant_id=? AND id=?", [$t, $dev['bl2']]); $run();
    $h = $m('inventario'); check($h['state'] === 'failing' && $codes($h) === ['missing_encryption' => $active, 'missing_serial' => 1] && $d('inventario', 'bl2') === ['failing', 'missing_serial', null] && $d('inventario', 'bl1') === ['ok', 'complete', null], 'inventory fields ' . json_encode($h['failures']));
    // 7) Servidor y One.
    check($m('recepcion')['state'] === 'unknown' && $codes($m('recepcion')) === ['not_configured' => null], 'reception without the access log is unknown, not ok');
    $file = tempnam(sys_get_temp_dir(), 'keeper-log'); $line = fn (string $path, int $code, string $ago = 'now') => '10.0.0.9 - - [' . (new DateTimeImmutable($ago, new DateTimeZone('UTC')))->format('d/M/Y:H:i:s O') . '] "POST ' . $path . ' HTTP/1.1" ' . $code . ' 10 "-" "agent"' . "\n";
    file_put_contents($file, str_repeat($line('/v1/client/sync', 503, '-2 hours'), 5) . $line('/v1/client/sync', 200) . $line('/v1/reports/apps', 503) . "basura\n" . $line('/v1/client/sync?x=1', 200, '-1 minute'));
    $log = new AccessLogTail($file, 1048576); $run();
    $h = $m('recepcion'); check($h['state'] === 'ok' && $h['facts']['accepted'] === 2 && $h['failures'] === [], 'only the last minutes and only the devices ' . json_encode($h['facts']));
    file_put_contents($file, $line('/v1/client/sync', 503) . $line('/v1/client/logs', 503) . $line('/v1/client/sync', 401), FILE_APPEND); $run();
    $h = $m('recepcion'); check($h['state'] === 'failing' && $codes($h) === ['http_503' => 2, 'http_401' => 1] && array_column($h['failures'], 'warn', 'code') === ['http_503' => false, 'http_401' => true] && !str_contains(Util::json([$h['facts'], $h['failures'], $h['steps']]), '10.0.0.9'), 'server errors fail, refusals warn, no address kept');
    $log = new AccessLogTail($file . '-no', 1048576); $run(); check($m('recepcion')['state'] === 'unknown' && $codes($m('recepcion')) === ['log_unreadable' => null], 'unreadable log is unknown'); unlink($file); $log = null;
    check($m('puertas')['state'] === 'off' && $m('ausencias')['state'] === 'off' && $m('cumplimiento')['state'] === 'off' && $m('ordenes')['state'] === 'off' && $m('apagado')['state'] === 'off' && $codes($m('apagado')) === ['no_runs' => null] && $m('estadoequipo')['state'] === 'off' && $codes($m('inventarioone')) === ['not_built' => null], 'without a source, alerts or orders: off');
    $source = Util::bin(Util::uuid()); $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,mode,active) VALUES (?,?,'One','rest','x','live',TRUE)", [$t, $source]);
    $sync = fn (string $status, string $ago) => $db->run("INSERT INTO sync_runs (tenant_id,id,source_id,kind,trigger_kind,simulate,status,started_at) VALUES (?,?,?,'incremental','schedule',0,?,UTC_TIMESTAMP(6)-INTERVAL $ago)", [$t, Util::bin(Util::uuid()), $source, $status]);
    $sync('applied', '1 MINUTE'); $run();
    check($m('ausencias')['state'] === 'failing' && $codes($m('ausencias')) === ['empty_source' => 0] && $m('puertas')['state'] === 'ok' && $codes($m('puertas')) === ['no_passes' => null], 'a source that delivers no absences fails; no door passes warns');
    $sync('failed', '10 SECOND'); $run(); check($m('puertas')['state'] === 'failing' && array_key_exists('sync_failed', $codes($m('puertas'))), 'the last round of the source failed');
    $db->run("INSERT INTO dual_job_alerts (tenant_id,id,user_id,day,alert_type,severity,reviewed,source) VALUES (?,?,?,?,'suspicious_idle','low',FALSE,'worker')", [$t, Util::bin(Util::uuid()), $o['bl1']['id'], $today]); $run();
    check($m('cumplimiento')['state'] === 'failing' && $codes($m('cumplimiento')) === ['unreviewed' => 1, 'empty_list' => null] && $m('cumplimiento')['facts'] === ['suspicious_idle' => 1], 'alerts without review');
    CronRun::start($db, 'productivity'); CronRun::failed($db, 'productivity', 'X', 'y'); $run(); check($m('productividad')['state'] === 'failing' && $codes($m('productividad')) === ['cron_failed' => null], 'productivity as in server health'); CronRun::ok($db, 'productivity'); $run(); check($m('productividad')['state'] === 'ok', 'and back');
    // Tarea programada: una vuelta deja su fila en Salud; por web no responde; si falla, queda registrada y sale con codigo 1.
    $db->run("DELETE FROM cron_runs WHERE job='health'");
    [$exit, $err] = cronScript('health-cron.php', []); $job = cronJob(CronRun::health($db), 'health');
    check($exit === 0 && $err === '' && $job['status'] === 'ok' && $job['stale_after_minutes'] === 30 && $job['label'] === 'Estado de los módulos', 'the scheduled task runs and is seen in server health ' . $err);
    $db->run("UPDATE cron_runs SET last_success_at=UTC_TIMESTAMP(6)-INTERVAL 31 MINUTE WHERE job='health'"); check(cronJob(CronRun::health($db), 'health')['status'] === 'stale', 'late after 30 minutes');
    $db->run('RENAME TABLE module_health TO module_health_away'); [$exit, $err] = cronScript('health-cron.php', []); $db->run('RENAME TABLE module_health_away TO module_health');
    $job = cronJob(CronRun::health($db), 'health'); check($exit === 1 && str_starts_with($err, 'health_failed: PDOException') && $job['status'] === 'failed' && $job['error_class'] === 'PDOException', 'a failed round is registered');
    [$exit] = cronScript('health-cron.php', []); check($exit === 0 && cronJob(CronRun::health($db), 'health')['status'] === 'ok', 'and the next one recovers');
    // 8) Guardado: nada cambia si nada cambio; un equipo dado de baja sale; una falla no tumba a las demas.
    $rows = fn (): array => $db->run('SELECT module,device_id,state,reason,amount,last_data_at FROM module_health_devices WHERE tenant_id=? ORDER BY module,device_id', [$t])->fetchAll();
    $was = $rows(); $run(); check($rows() === $was, 'a second round without changes leaves the same rows');
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND id=?", [$t, $dev['zafra']]); $run();
    check(!$db->one('SELECT 1 x FROM module_health_devices WHERE tenant_id=? AND device_id=?', [$t, $dev['zafra']]) && (int) $m('web')['expected'] === $active - 1, 'a decommissioned device leaves');
    $db->run('RENAME TABLE dual_job_alerts TO dual_job_alerts_away'); $r = $run(); $db->run('RENAME TABLE dual_job_alerts_away TO dual_job_alerts');
    check($r['failed'] === 1 && $r['modules'] === 31 && $m('cumplimiento')['state'] === 'unknown' && $codes($m('cumplimiento')) === ['not_calculated' => null] && $m('web')['state'] === 'ok', 'a module that cannot be calculated does not stop the others');
    $db->run("SELECT GET_LOCK('engine-health',0)"); $other = new Database(); check((new EngineHealthWorker($other))->run($tid)['skipped'] ?? false, 'two rounds at once: the second is skipped'); $db->run("DO RELEASE_LOCK('engine-health')");
    $db->run('UPDATE tenants SET archived_at=UTC_TIMESTAMP(6) WHERE tenant_id=?', [$t]); check($run()['tenants'] === 0, 'an archived company is not calculated'); $db->run('UPDATE tenants SET archived_at=NULL WHERE tenant_id=?', [$t]);
    echo 'PASS engine health (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
    engineHealthReadTests($db, $o, $dev);
}

function engineHealthReadTests(Database $db, array $o, array $dev): void
{
    $before = $GLOBALS['checks'];
    $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $admin = ['tenant' => $t] + $platform;
    $get = fn (string $path): array => adminRequest($platform, 'GET', $path);
    $db->run("INSERT INTO security_reports (tenant_id,device_id,event_id,observed_at,report_hash,controls) VALUES (?,?,?,UTC_TIMESTAMP(6),?,?)", [$t, $dev["bl1"], Util::bin(Util::uuid()), random_bytes(32), Util::json([["control_id" => "InstallEnforcer", "state" => "failed", "error_code" => "InvalidOperationException"]])]);
    (new EngineHealthWorker($db))->run($tid);
    $all = expect($get("/engine/modules?tenant_id=$tid"), 200, 'modules of a company'); $by = array_column($all['data'], null, 'code');
    check(array_keys($by) === array_keys(EngineModules::LIST) && $all['calculated_at'] !== null && $all['stale'] === false, 'every module, in order');
    check($by['instalacion']['state'] === 'failing' && $by['instalacion']['steps'][0] === ['state' => 'failing', 'text' => EngineModules::LIST['instalacion']['texts'][0]] && $by['instalacion']['failures'][0]['warn'] === false && $by['instalacion']['companies'] === [['id' => $tid, 'name' => 'smoke isolated tenant', 'state' => 'failing']], 'state, steps, failures first and company ' . json_encode($by['instalacion']['failures']));
    // Dos empresas: el peor estado y la suma.
    $other = secondTenant($db); $oid = Util::id($other['tenant_id']);
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,'PC-otra','4.0.30','test','test',1024,'[]',UTC_TIMESTAMP(6))", [$other['tenant_id'], $od = Util::bin(Util::uuid()), $other['id']]);
    $db->run("INSERT INTO security_reports (tenant_id,device_id,event_id,observed_at,report_hash,controls) VALUES (?,?,?,UTC_TIMESTAMP(6),?,?)", [$other['tenant_id'], $od, Util::bin(Util::uuid()), random_bytes(32), Util::json([['control_id' => 'WebEnforcer', 'state' => 'failed', 'error_code' => 'X1']])]);
    (new EngineHealthWorker($db))->run($oid);
    $two = []; foreach ([$tid, $oid] as $x) { $two[] = array_column(expect($get("/engine/modules?tenant_id=$x"), 200, 'one')['data'], null, 'code')['web']; }
    $sum = array_column(expect($get('/engine/modules'), 200, 'all companies')['data'], null, 'code')['web'];
    check($two[0]['state'] === 'ok' && $two[1]['state'] === 'failing' && $sum['state'] === 'failing' && $sum['expected'] >= $two[0]['expected'] + 1 && count(array_filter($sum['companies'], fn ($c) => in_array($c['id'], [$tid, $oid], true))) === 2, 'several companies: the worst state and the sum');
    // Un modulo: equipos, orden, paginas y empresa.
    $page = expect($get("/engine/modules/sesion?tenant_id=$tid"), 200, 'one module');
    $n = (int) $db->one('SELECT COUNT(*) n FROM module_health_devices WHERE tenant_id=? AND module=\'sesion\'', [$t])['n'];
    check(count($page['devices']) === $n && array_sum($page['counts']) === $n && $page['module']['code'] === 'sesion' && $page['next_cursor'] === null && !in_array('PC-otra', array_column($page['devices'], 'hostname'), true), 'the devices of the company, not of another');
    $inst = expect($get("/engine/modules/instalacion?tenant_id=$tid"), 200, 'instalacion')['devices'];
    check($inst[0]['state'] === 'failing' && $inst[0]['user']['name'] === 'bl1' && $inst[0]['reason'] === 'InvalidOperationException', 'those that fail go first, with their person');
    $seen = []; $cursor = ''; do { $x = expect($get("/engine/modules/instalacion?tenant_id=$tid&limit=3" . ($cursor === '' ? '' : '&cursor=' . rawurlencode($cursor))), 200, 'page'); array_push($seen, ...array_column($x['devices'], 'device_id')); $cursor = $x['next_cursor'] ?? ''; } while ($cursor !== '');
    check($seen === array_column($inst, 'device_id') && $get("/engine/modules/instalacion?tenant_id=$tid&limit=51")[0] === 422, 'pages neither repeat nor lose');
    check(expect($get("/engine/modules/productividad?tenant_id=$tid"), 200, 'server module')['devices'] === [], 'a server module has no devices');
    check($get('/engine/modules/noexiste')[0] === 404 && $get('/engine/modules?tenant_id=' . Util::uuid())[0] === 404 && $get('/engine/modules?tenant_id=' . AdminAuth::PLATFORM)[0] === 404, 'unknown module or company: 404');
    // Diagnostico.
    $dx = expect(adminRequest($admin, 'GET', '/users/' . Util::id($o['bl1']['id']) . '/diagnosis'), 200, 'diagnosis');
    check($dx['device_id'] === Util::id($dev['bl1']) && count($dx['data']) === 20 && $dx['data'][0]['state'] === 'failing' && in_array('instalacion', array_column($dx['data'], 'code'), true) && $dx['calculated_at'] !== null, 'diagnosis of a person, failures first');
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND user_id=?", [$t, $o['bl2']['id']]);
    $dx = expect(adminRequest($admin, 'GET', '/users/' . Util::id($o['bl2']['id']) . '/diagnosis'), 200, 'diagnosis without device'); check($dx['device_id'] === null && $dx['data'] === [], 'without device');
    check(adminRequest($admin, 'GET', '/users/' . Util::id($other['id']) . '/diagnosis')[0] === 404, 'person of another company: 404');
    // Atraso, sin calcular y permisos. Leer no escribe.
    $count = fn (): array => [$db->one('SELECT COUNT(*) n,MAX(calculated_at) m FROM module_health'), $db->one('SELECT COUNT(*) n FROM module_health_devices')]; $was = $count(); $get('/engine/modules'); $get("/engine/modules/web?tenant_id=$tid"); check($count() === $was, 'reading does not write');
    $db->run('UPDATE module_health SET calculated_at=UTC_TIMESTAMP(6)-INTERVAL 31 MINUTE WHERE tenant_id=?', [$t]); check(expect($get("/engine/modules?tenant_id=$tid"), 200, 'stale')['stale'] === true, 'late after 30 minutes');
    $db->run('DELETE FROM module_health WHERE tenant_id=?', [$t]); $x = expect($get("/engine/modules?tenant_id=$tid"), 200, 'never calculated'); check($x['data'] === [] && $x['calculated_at'] === null && $x['stale'] === false && $get("/engine/modules/web?tenant_id=$tid")[0] === 404, 'not calculated yet: empty, without error');
    accessResetPreloginQuota(); $client = accessAccount($db, $o, 'ag808', ['equipos.ver', 'usuarios.ver'], Keeper\AccessScope::all());
    check(adminRequest($client, 'GET', '/engine/modules')[0] === 403 && adminRequest($client, 'GET', '/engine/modules/web')[0] === 403 && adminRequest($client, 'GET', '/users/' . Util::id($o['bl1']['id']) . '/diagnosis')[0] === 403, 'a client account cannot read them');
    foreach (['/engine/modules', '/engine/modules/{code}', '/users/{id}/diagnosis'] as $route) { check(!Keeper\Portal::allowed('GET', $route), "$route is not in the Portal"); }
    echo 'PASS engine health reads (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
