<?php
declare(strict_types=1);
use Keeper\{AccessScope,AppNames,Database,ProductivityWorker,Util};

// Nombres legibles de aplicaciones (pedido del dueño 2026-11-17: «Word en vez de WINWORD»). Orden: etiqueta de la
// empresa -> etiqueta de la base -> diccionario -> el proceso tal cual. Solo nombres: process_name, la clave del catalogo
// y la clasificacion no cambian, y el Portal responde lo mismo que el panel.
function appNamesTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $platformId = Util::bin(Keeper\AdminAuth::PLATFORM);

    // Diccionario: sin distinguir mayusculas y sin el .exe final; lo ambiguo no entra.
    check(AppNames::known('WINWORD') === 'Word' && AppNames::known('winword.EXE') === 'Word' && AppNames::known('WhatsApp.Root.exe') === 'WhatsApp'
        && AppNames::known('SynTPEnh') === 'Panel táctil Synaptics' && AppNames::known('explorer') === 'Explorador de archivos', 'dictionary ignores case and a trailing .exe');
    check(AppNames::known('terminal64') === null && AppNames::known('Wave') === null && AppNames::known('winword.exe.bak') === null, 'ambiguous and unknown processes stay out of the dictionary');
    $dictionary = (new ReflectionClass(AppNames::class))->getConstant('NAMES');
    check(count($dictionary) >= 120 && count($dictionary) <= 200 && !array_filter(array_keys($dictionary), fn ($k) => $k !== mb_strtolower($k) || str_ends_with($k, '.exe'))
        && !array_filter($dictionary, fn ($v) => $v === '' || mb_strlen($v) > 120), 'dictionary keys in lower case without .exe; names fit a catalogue label');
    $missing = array_values(array_filter(array_column($db->run("SELECT process_name FROM app_classification WHERE tenant_id=? AND process_name NOT LIKE 'site:%' AND (label IS NULL OR label='')", [$platformId])->fetchAll(), 'process_name'),
        fn ($p) => AppNames::known($p) === null));
    check($missing === [], 'every unlabelled process of the platform base has a readable name ' . json_encode($missing));

    // Precedencia: empresa -> base -> diccionario -> proceso.
    $u = secondTenant($db); $tenant = $u['tenant_id']; $uid = Util::id($u['id']); $other = secondTenant($db)['tenant_id'];
    $names = fn (string $t = '') => new AppNames($db, $t === '' ? $tenant : $t);
    check($names()->name('WINWORD') === 'Word' && $names()->name('LockApp') === 'Pantalla de bloqueo de Windows' && $names()->name('Keeper.Session') === 'Keeper (sesión)'
        && $names()->name('terminal64') === 'terminal64' && $names()->name('Wave') === 'Wave', 'dictionary, base label, unknown process unchanged');
    $baseRow = Util::bin(Util::uuid());
    $db->run("INSERT INTO app_classification (tenant_id,id,process_name,category,label) VALUES (?,?,'obsidian','neutral','Obsidian (base de prueba)')", [$platformId, $baseRow]);
    try {
        check($names()->name('Obsidian.exe') === 'Obsidian' && $names()->name('OBSIDIAN') === 'Obsidian (base de prueba)', 'platform base label beats the dictionary (same key, any case)');
        $db->run("INSERT INTO app_classification (tenant_id,id,process_name,category,label) VALUES (?,?,'Obsidian','productive','Notas del despacho'),(?,?,'LockApp','neutral',NULL)",
            [$tenant, Util::bin(Util::uuid()), $tenant, Util::bin(Util::uuid())]);
        check($names()->name('obsidian') === 'Notas del despacho' && $names($other)->name('obsidian') === 'Obsidian (base de prueba)', 'company label beats the base, only in that company');
        check($names()->name('LockApp') === 'Pantalla de bloqueo de Windows', 'a company row without label keeps the base label');
    } finally {
        $db->run('DELETE FROM app_classification WHERE tenant_id=? AND id=?', [$platformId, $baseRow]);
        $db->run("DELETE FROM app_classification WHERE tenant_id=? AND process_name IN ('Obsidian','LockApp')", [$tenant]);
    }

    // Lecturas del panel con un dia armado a mano: Word (productiva en la base), Chrome con Facebook (poco productiva),
    // terminal64 (desconocida) y Acrobat.exe (el diccionario lo nombra, pero la base tiene «Acrobat» sin .exe: sigue sin clasificar).
    $platform = sharedPlatform($db); $platform['tenant'] = $tenant;
    for ($w = 1; $w <= 7; $w++) { $db->run('INSERT INTO schedule_days (tenant_id,schedule_id,weekday) VALUES (?,?,?)', [$tenant, $u['schedule_id'], $w]); }
    $token = enroll($db, $u, keypair()); $device = Util::bin($token['device_id']);
    $day = (new DateTimeImmutable('yesterday', new DateTimeZone('America/Bogota')))->format('Y-m-d'); $to = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    $db->run('UPDATE device_assignments SET starts_at=? - INTERVAL 10 DAY WHERE tenant_id=? AND device_id=?', [$day, $tenant, $device]);
    $db->run('UPDATE user_assignments SET starts_at=? - INTERVAL 10 DAY WHERE tenant_id=? AND user_id=?', [$day, $tenant, $u['id']]);
    $da = $db->one('SELECT id FROM device_assignments WHERE tenant_id=? AND device_id=?', [$tenant, $device])['id'];
    $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', [$tenant, $u['id']])['id'];
    $t = (new DateTimeImmutable("$day 09:00", new DateTimeZone('America/Bogota')))->setTimezone(new DateTimeZone('UTC'));
    foreach ([['WINWORD', null, 20], ['chrome', 'Facebook', 10], ['terminal64', null, 5], ['Acrobat.exe', null, 5]] as [$process, $site, $minutes]) {
        $end = $t->modify("+$minutes minutes");
        $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,site,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,0,?)',
            [$tenant, $device, Util::bin(Util::uuid()), $u['id'], $da, $ua, $t->format('Y-m-d'), $t->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'), $process, $site, $minutes * 60, random_bytes(32)]);
        $t = $end;
    }
    $split = function () use ($db, $tenant, $day, $u): array {
        $db->run('INSERT INTO rollup_days (tenant_id,day) VALUES (?,?) ON DUPLICATE KEY UPDATE dirty=TRUE,input_revision=input_revision+1,finalized_at=NULL', [$tenant, $day]);
        (new ProductivityWorker($db))->run(Util::id($tenant), 40, 60);
        $d = $db->one('SELECT window_active_seconds,productive_seconds,unproductive_seconds,unclassified_seconds FROM day_summary WHERE tenant_id=? AND day=? AND user_id=?', [$tenant, $day, $u['id']]);
        return array_map('intval', $d);
    };
    $expected = ['window_active_seconds' => 2400, 'productive_seconds' => 1200, 'unproductive_seconds' => 600, 'unclassified_seconds' => 600];
    check($split() === $expected, 'classification by process key only: Acrobat.exe stays unclassified although it has a name');
    // Mapa proceso -> nombre; se compara con == (el orden de las filas lo prueban otras pruebas).
    $byProcess = fn (array $rows) => array_column($rows, 'app', 'process_name');
    $apps = expect(adminRequest($platform, 'GET', "/reports/apps?from=$day&to=$to"), 200, 'apps report with names')['data'];
    check($byProcess($apps) == ['WINWORD' => 'Word', 'chrome' => 'Google Chrome', 'terminal64' => 'terminal64', 'Acrobat.exe' => 'Adobe Acrobat'], 'apps report: app is the readable name, process_name unchanged ' . json_encode($byProcess($apps)));
    $windows = expect(adminRequest($platform, 'GET', "/users/$uid/windows?from=$day&to=$to"), 200, 'windows with names')['data'];
    check($byProcess($windows) == ['WINWORD' => 'Word', 'chrome' => 'Google Chrome', 'terminal64' => 'terminal64', 'Acrobat.exe' => 'Adobe Acrobat']
        && array_column($windows, 'site', 'process_name')['chrome'] === 'Facebook', 'windows: app next to process_name and site');
    $timeline = expect(adminRequest($platform, 'GET', "/users/$uid/timeline?day=$day"), 200, 'timeline with names')['data'];
    check(array_column($timeline, 'app') === ['Word', 'Google Chrome', 'terminal64', 'Adobe Acrobat'] && array_column($timeline, 'process_name') === ['WINWORD', 'chrome', 'terminal64', 'Acrobat.exe'], 'timeline: app on every entry');
    $overview = array_column(expect(adminRequest($platform, 'GET', '/app-classification'), 200, 'classification with names')['apps'], null, 'key');
    check($overview['WINWORD']['label'] === 'Word' && $overview['WINWORD']['base_category'] === 'productive' && $overview['WINWORD']['company_category'] === null, 'classification: dictionary name fills an empty label, categories unchanged');
    check($overview['Acrobat.exe']['label'] === 'Adobe Acrobat' && $overview['Acrobat.exe']['base_category'] === null && $overview['Acrobat.exe']['company_category'] === null, 'classification: a name never classifies');
    check($overview['terminal64']['label'] === null && $overview['site:Facebook']['label'] === 'Facebook' && $overview['Keeper.Session']['label'] === 'Keeper (sesión)', 'classification: unknown stays null, sites and base labels unchanged');

    // La etiqueta de la empresa manda en todas las lecturas y no cambia la clasificacion.
    expect(adminRequest($platform, 'PUT', '/app-classification', ['key' => 'WINWORD', 'category' => 'productive', 'label' => 'Procesador de textos']), 200, 'company label');
    check($split() === $expected, 'company label does not change the day split');
    check($byProcess(expect(adminRequest($platform, 'GET', "/reports/apps?from=$day&to=$to"), 200, 'apps report with company label')['data'])['WINWORD'] === 'Procesador de textos'
        && $byProcess(expect(adminRequest($platform, 'GET', "/users/$uid/windows?from=$day&to=$to"), 200, 'windows with company label')['data'])['WINWORD'] === 'Procesador de textos', 'company label wins in reports and windows');

    // Portal: mismas lecturas, mismo resultado que el panel para la misma cuenta.
    $o = accessOrg($db); $ot = $o['tenant']; $person = Util::id($o['ag808']['id']);
    accessResetPreloginQuota();
    $account = accessAccount($db, $o, 'zafra', ['reportes.ver', 'cumplimiento.ver'], AccessScope::all());
    $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$ot, $o['zafra']['id']]);
    $portalToken = expect(portalLogin($account['email'], $account['password']), 200, 'app names portal login')['access_token'];
    $zone = new DateTimeZone($db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$ot])['timezone']);
    $start = time() - 3 * 3600; $local = (new DateTimeImmutable('@' . $start))->setTimezone($zone)->format('Y-m-d');
    $range = '?from=' . (new DateTimeImmutable($local))->modify('-1 day')->format('Y-m-d') . '&to=' . (new DateTimeImmutable($local))->modify('+1 day')->format('Y-m-d');
    $odevice = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$ot, $o['ag808']['id']])['id']; $oda = Util::bin(Util::uuid());
    $oua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$ot, $o['ag808']['id']])['id'];
    $db->run("INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 3 DAY,'test')", [$ot, $oda, $odevice, $o['ag808']['id']]);
    foreach (['WINWORD' => 0, 'SearchHost' => 400] as $process => $offset) {
        $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,active_seconds,idle_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,300,60,?)',
            [$ot, $odevice, Util::bin(Util::uuid()), $o['ag808']['id'], $oda, $oua, gmdate('Y-m-d', $start + $offset), gmdate('Y-m-d H:i:s', $start + $offset), gmdate('Y-m-d H:i:s', $start + $offset + 360), $process, random_bytes(32)]);
    }
    calculateDays($db, $ot, [gmdate('Y-m-d', $start - 86400), gmdate('Y-m-d', $start), $local]);
    $app = Util::bin(Util::uuid());
    $db->run("INSERT INTO suspicious_apps (tenant_id,id,app_pattern,category,description,active) VALUES (?,?,'anydesk','remote_desktop','',TRUE)", [$ot, $app]);
    $db->run('INSERT INTO suspicious_app_detections (tenant_id,id,user_id,user_assignment_id,device_id,app_id,day,process_name,active_seconds,first_activity,last_activity) VALUES (?,?,?,?,?,?,?,?,600,?,?)',
        [$ot, Util::bin(Util::uuid()), $o['ag808']['id'], $oua, $odevice, $app, gmdate('Y-m-d', $start), 'AnyDesk.exe', gmdate('Y-m-d H:i:s', $start), gmdate('Y-m-d H:i:s', $start)]);
    $both = function (string $path) use ($account, $portalToken): array {
        $portal = expect(portalRequest('GET', $path, null, $portalToken), 200, 'portal ' . $path);
        $panel = expect(adminRequest($account, 'GET', $path), 200, 'panel ' . $path);
        check($portal === $panel, 'portal answers like the panel: ' . $path);
        return $portal;
    };
    check($byProcess($both('/reports/apps' . $range)['data']) == ['WINWORD' => 'Word', 'SearchHost' => 'Búsqueda de Windows'], 'portal apps report carries the names');
    check($byProcess($both("/users/$person/windows" . $range)['data']) == ['WINWORD' => 'Word', 'SearchHost' => 'Búsqueda de Windows'], 'portal windows carry the names');
    $timelineDays = array_unique([gmdate('Y-m-d', $start), $local]);
    foreach ($timelineDays as $timelineDay) { $both("/users/$person/timeline?day=$timelineDay"); }
    $detections = $both('/reports/suspicious-apps' . $range)['data'];
    check(count($detections) === 1 && $detections[0]['process_name'] === 'AnyDesk.exe' && $detections[0]['app'] === 'AnyDesk', 'suspicious detections: app next to the unchanged process');
    check(($both('/app-classification')['apps'][0]['key'] ?? null) !== null, 'portal classification equals the panel');
    echo 'PASS app names (' . ($GLOBALS['checks'] - $before) . ' assertions; ' . count($dictionary) . " names)\n";
}
