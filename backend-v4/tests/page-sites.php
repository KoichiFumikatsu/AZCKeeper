<?php
declare(strict_types=1);
use Keeper\{AccessScope,Database,Ingest,ProductivityWorker,Util};

// Paginas del navegador (decision del dueño 2026-11-24). El sitio se busca en el titulo SIN el nombre del navegador: antes
// «Google Chrome» hacia que casi toda ventana de Chrome quedara como sitio «Google». Una pagina que no se reconoce cuenta
// como su navegador (decision del dueño 2026-11-25, hasta que el agente lea el dominio) y sale en «paginas por revisar» si
// la usan 3 o mas personas.
function pageTitleTests(): void
{
    $before = $GLOBALS['checks'];
    $zw = "\u{200B}";
    $cases = [
        'Recibidos - Gmail - Google Chrome' => 'Recibidos - Gmail', 'Expediente 12 - Google Chrome (Incógnito)' => 'Expediente 12', 'Case 12 - Google Chrome (Incognito)' => 'Case 12',
        "Caso 7 - Personal: Microsoft$zw Edge" => 'Caso 7', 'Caso 7 - Personal: Microsoft Edge' => 'Caso 7', "Caso 7 - Trabajo: Microsoft$zw Edge" => 'Caso 7',
        "Caso 7 - Gestor y 2 páginas más - Trabajo: Microsoft$zw Edge" => 'Caso 7 - Gestor', 'Caso 7 y 1 página más - Personal: Microsoft Edge' => 'Caso 7', "Caso 7 - Microsoft$zw Edge" => 'Caso 7',
        // Edge en ingles, o en español con guion: el perfil va entre guiones (2026-11-25, 194 de 212 ventanas sin reconocer).
        "Caso 7 - Gestor and 2 more pages - Profile 1 - Microsoft$zw Edge" => 'Caso 7 - Gestor', "Caso 7 and 1 more page - Work - Microsoft$zw Edge" => 'Caso 7',
        "Caso 7 - Gestor - Work - Microsoft$zw Edge" => 'Caso 7 - Gestor', 'Caso 7 - Profile 2 - Microsoft Edge' => 'Caso 7', 'Caso 7 - Perfil 1 - Microsoft Edge' => 'Caso 7',
        'Caso 7 - Personal - Microsoft Edge' => 'Caso 7', 'Caso 7 - Trabajo - Microsoft Edge' => 'Caso 7', "Nueva pestaña - [InPrivate] - Microsoft$zw Edge" => 'Nueva pestaña',
        // Con «y N paginas mas» lo que sigue es siempre el perfil, se llame como se llame; sin eso, solo los nombres de Edge.
        'Caso 7 - Gestor and 2 more pages - Firma Uno - Microsoft Edge' => 'Caso 7 - Gestor', 'Caso 7 y 2 páginas más - Firma Uno - Microsoft Edge' => 'Caso 7',
        'Caso 7 - Gestor AZC - Microsoft Edge' => 'Caso 7 - Gestor AZC', 'Horario - Work in progress - Microsoft Edge' => 'Horario - Work in progress',
        'Caso 7 - Work - Google Chrome' => 'Caso 7 - Work', 'Work - Microsoft Edge' => 'Work', 'Caso 7 - Work - Work - Microsoft Edge' => 'Caso 7 - Work',
        "Caso: prueba - Perfil azc-legal: Microsoft$zw Edge" => 'Caso: prueba', "Nueva pestaña - [InPrivate]: Microsoft$zw Edge" => 'Nueva pestaña',
        'Caso 9 — Mozilla Firefox' => 'Caso 9', 'Caso 9 - Mozilla Firefox' => 'Caso 9', 'Caso 9 — Navegación privada de Mozilla Firefox' => 'Caso 9',
        'Caso 9 — Mozilla Firefox Private Browsing' => 'Caso 9', 'Caso 9 - Opera' => 'Caso 9', 'Caso 9 - Brave' => 'Caso 9', 'Caso 9 - Vivaldi' => 'Caso 9', 'Caso 9 - Internet Explorer' => 'Caso 9',
        // «Google» de verdad, en la pagina y no en el nombre del navegador.
        'Google - Google Chrome' => 'Google', 'visas - Buscar con Google - Google Chrome' => 'visas - Buscar con Google', 'Documento - Documentos de Google - Google Chrome' => 'Documento - Documentos de Google',
        'Descargar Google Chrome - Google Chrome' => 'Descargar Google Chrome', 'Google Chrome - Wikipedia — Mozilla Firefox' => 'Google Chrome - Wikipedia',
        // Solo como sufijo y una sola vez.
        'Historia - Opera - Google Chrome' => 'Historia - Opera', 'Opera - Google Chrome' => 'Opera', 'Temporada de Opera' => 'Temporada de Opera', 'Caso-Opera' => 'Caso-Opera',
        'Caso 7 y 2 páginas más - Google Chrome' => 'Caso 7 y 2 páginas más', 'Contrato.docx - Word' => 'Contrato.docx - Word',
        // Solo el navegador, o nada.
        'Google Chrome' => '', ' - Google Chrome' => '', 'Google Chrome (Incógnito)' => '', "Microsoft$zw Edge" => '', "Personal: Microsoft$zw Edge" => '', 'Mozilla Firefox' => '',
        'Navegación privada de Mozilla Firefox' => '', 'Mozilla Firefox Private Browsing' => '', 'Opera' => '', 'Brave' => '', 'Vivaldi' => '', 'Internet Explorer' => '', '' => '', '   ' => '', $zw => '',
    ];
    foreach ($cases as $title => $page) { check(Ingest::pageTitle((string) $title) === $page, 'page title of «' . $title . '»: ' . Ingest::pageTitle((string) $title)); }
    check(Ingest::pageTitle(null) === '', 'no title, no page');
    check(Ingest::pageTitle(str_repeat('a - ', 250) . 'fin - Google Chrome') === str_repeat('a - ', 250) . 'fin' && Ingest::pageTitle("\xFF - Google Chrome") !== '', 'longest title and invalid UTF-8 do not break it');
    $names = ['Expediente 12 - Gestor AZC' => 'Gestor AZC', 'Caso | Perez – Portal de casos' => 'Portal de casos', 'Uno — Dos' => 'Dos', 'Inicio' => 'Inicio', 'Caso-12|A' => 'Caso-12|A',
        'a - | - b' => 'b', 'Caso -  - ' => 'Caso', '' => ''];
    foreach ($names as $page => $name) { check(Ingest::pageName((string) $page) === $name, 'page name of «' . $page . '»: ' . Ingest::pageName((string) $page)); }
    echo 'PASS page titles (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function pageSitesTests(Database $db): void
{
    pageTitleTests();
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t);
    $platform = sharedPlatform($db); $platform['tenant'] = $t; $platformId = Util::bin(Keeper\AdminAuth::PLATFORM);
    $db->run('UPDATE retention_settings SET late_arrival_days=40 WHERE tenant_id=?', [$t]);
    $zone = new DateTimeZone('America/Bogota'); $utc = new DateTimeZone('UTC');
    $day = (new DateTimeImmutable('yesterday', $zone))->format('Y-m-d'); $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
    // Cuatro personas con «Sitios web visitados» y una (coord2) con un plan sin esa funcion.
    $noSites = Util::bin(Util::uuid());
    $db->run('INSERT INTO person_plans (tenant_id,id,name) VALUES (?,?,?)', [$platformId, $noSites, 'Sin sitios ' . substr(Util::uuid(), 0, 8)]);
    foreach (['productividad', 'cumplimiento'] as $f) { $db->run('INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,?)', [$platformId, $noSites, $f]); }
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$platformId, $noSites, $t, $o['coord2']['id']]);
    $people = [];
    foreach (['ag808', 'agTorre', 'jur808', 'juan', 'coord2'] as $name) {
        $key = keypair(); $token = enroll($db, $o[$name], $key); policy($db, $token);
        $db->run('UPDATE device_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 9 DAY WHERE tenant_id=? AND device_id=?', [$t, Util::bin($token['device_id'])]);
        $people[$name] = ['user' => $o[$name]['id'], 'uid' => Util::id($o[$name]['id']), 'key' => $key, 'bearer' => $token['access_token'], 'device' => Util::bin($token['device_id']), 'at' => new DateTimeImmutable("$day 09:00", $zone), 'seq' => 0];
    }
    // La empresa marco productivos el navegador y el sitio Google (como en produccion), y un navegador poco productivo.
    foreach (['chrome' => 'productive', 'msedge' => 'productive', 'firefox' => 'productive', 'site:Google' => 'productive', 'chrome.exe' => 'unproductive'] as $k => $c) { expect(adminRequest($platform, 'PUT', '/app-classification', ['key' => $k, 'category' => $c]), 200, "company classifies $k"); }
    expect(adminRequest($platform, 'POST', '/app-sites', ['name' => 'Sistema Raro', 'pattern' => 'Sistema Raro']), 200, 'company site without its own category');
    // Episodio enviado por el agente (batch o sync); devuelve lo guardado.
    $send = function (string $who, string $process, ?string $title, int $seconds, string $door = 'batch') use ($db, $t, &$people, $utc): array {
        $p = &$people[$who]; $end = $p['at']->modify("+$seconds seconds");
        $e = ['event_id' => Util::uuid(), 'started_at' => $p['at']->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'), 'ended_at' => $end->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'process_name' => $process, 'active_seconds' => $seconds, 'idle_seconds' => 0];
        if ($title !== null) { $e['window_title'] = $title; }
        $p['at'] = $end;
        $ack = $door === 'batch' ? expect(request('POST', '/client/episodes:batch', ['episodes' => [$e]], $p['key'], $p['bearer'], Util::uuid()), 200, 'page episode')['acks'][0]
            : expect(request('POST', '/client/sync', ['protocol_version' => 1, 'sequence' => ++$p['seq'], 'policy_version' => null, 'release_id' => null, 'episodes' => [$e]], $p['key'], $p['bearer'], Util::uuid()), 200, 'page sync')['episode_acks'][0];
        check($ack === ['event_id' => $e['event_id'], 'status' => 'accepted', 'retryable' => false], 'page episode accepted: ' . ($title ?? 'without title'));
        return $db->one('SELECT site,window_title FROM episodes WHERE tenant_id=? AND device_id=? AND event_id=?', [$t, $p['device'], Util::bin($e['event_id'])]);
    };
    $unknown = Ingest::UNKNOWN_SITE; $unknownKey = 'site:' . $unknown; $zw = "\u{200B}";

    // 1) Ingreso: el sitio sale de la pagina; el titulo guardado no cambia.
    $row = $send('ag808', 'chrome', 'Recibidos - Gmail - Google Chrome', 600);
    check($row === ['site' => 'Gmail', 'window_title' => 'Recibidos - Gmail - Google Chrome'], 'known site, whole title stored');
    $row = $send('ag808', 'chrome.exe', 'Expediente 12 - Gestor AZC - Google Chrome', 500);
    check($row === ['site' => $unknown, 'window_title' => 'Expediente 12 - Gestor AZC - Google Chrome'], 'a Chrome page that is not Google is not the site Google ' . json_encode($row));
    $row = $send('ag808', 'msedge', "Expediente 12 - Gestor AZC y 2 páginas más - Personal: Microsoft$zw Edge", 100, 'sync');
    check($row['site'] === $unknown && str_contains($row['window_title'], $zw), 'Edge page through /client/sync, title stored as sent');
    check($send('ag808', 'chrome', 'visas - Buscar con Google - Google Chrome', 300)['site'] === 'Google' && $send('ag808', 'firefox', 'Google — Mozilla Firefox', 30)['site'] === 'Google', 'the real Google is still Google');
    check($send('ag808', 'chrome', 'Caso - Sistema Raro - Google Chrome', 200)['site'] === 'Sistema Raro', 'company site recognized');
    check($send('ag808', 'chrome', 'Google Chrome', 60)['site'] === null && $send('ag808', 'chrome', '', 40)['site'] === null && $send('ag808', 'chrome', null, 20)['site'] === null, 'no page in the title: no site (by browser, as before)');
    check($send('ag808', 'WINWORD', 'Contrato - Gestor AZC - Word', 900)['site'] === null, 'only browsers have a site');
    $row = $send('coord2', 'chrome', 'Expediente 12 - Gestor AZC - Google Chrome', 700);
    check($row === ['site' => null, 'window_title' => null], 'person without sitios: neither site nor title');
    // Episodio viejo: anterior al cambio, con titulo y sin sitio.
    $old = $people['ag808']; $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', [$t, $old['user']])['id'];
    $da = $db->one('SELECT id FROM device_assignments WHERE tenant_id=? AND device_id=?', [$t, $old['device']])['id'];
    $from = $old['at']->setTimezone($utc); $people['ag808']['at'] = $old['at']->modify('+80 seconds');
    $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,window_title,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,80,0,0,?)',
        [$t, $old['device'], Util::bin(Util::uuid()), $old['user'], $da, $ua, $from->format('Y-m-d'), $from->format('Y-m-d H:i:s'), $from->modify('+80 seconds')->format('Y-m-d H:i:s'), 'chrome', 'Anterior - Gestor AZC - Google Chrome', random_bytes(32)]);

    // 2) Calculo del dia: la pagina sin reconocer toma la categoria de su navegador (msedge productivo, chrome.exe no).
    $calc = function () use ($db, $t, $tid, $day): void {
        $db->run('INSERT INTO rollup_days (tenant_id,day) VALUES (?,?) ON DUPLICATE KEY UPDATE dirty=TRUE,input_revision=input_revision+1,finalized_at=NULL', [$t, $day]);
        for ($i = 0; $i < 10 && (new ProductivityWorker($db))->run($tid, 40, 60)['days'] > 0; $i++) {}
    };
    $summary = fn (string $who): array => array_map('intval', $db->one('SELECT window_active_seconds w,productive_seconds p,unproductive_seconds n,unclassified_seconds u FROM day_summary WHERE tenant_id=? AND day=? AND user_id=?', [$t, $day, $people[$who]['user']]));
    $calc();
    // 600 Gmail + 330 Google + 200 Sistema Raro (hereda chrome) + 120 sin pagina + 900 Word + 80 viejo = 2230; sin reconocer:
    // 100 en msedge (productivo) y 500 en chrome.exe (poco productivo).
    check($summary('ag808') === ['w' => 2830, 'p' => 2330, 'n' => 500, 'u' => 0], 'unrecognized pages count as their browser, the rest as before ' . json_encode($summary('ag808')));
    check($summary('coord2') === ['w' => 700, 'p' => 700, 'n' => 0, 'u' => 0], 'person without sitios: still by browser ' . json_encode($summary('coord2')));
    $byCategory = $db->run("SELECT process_name,category,active_seconds s FROM episode_daily WHERE tenant_id=? AND day=? AND user_id=? AND process_name IN ('chrome','chrome.exe','msedge') ORDER BY process_name,category", [$t, $day, $old['user']])->fetchAll();
    check(array_map(fn ($r) => [$r['process_name'], $r['category'], (int) $r['s']], $byCategory) === [['chrome', 'productive', 1300], ['chrome.exe', 'unproductive', 500], ['msedge', 'productive', 100]], 'episode_daily by category ' . json_encode($byCategory));

    // 3) Nadie puede clasificar la pagina sin reconocer; y si hubiera una fila en la base, el calculo no la usa.
    foreach (['productive', 'neutral', 'unproductive', 'unclassified'] as $c) {
        $r = adminRequest($platform, 'PUT', '/app-classification', ['key' => $unknownKey, 'category' => $c]);
        check($r[0] === 422 && $r[1]['detail'] === 'reserved_site', "reserved key cannot be classified as $c");
    }
    $r = adminRequest($platform, 'PUT', '/app-classification', ['key' => 'SITE:pagina SIN reconocer ', 'category' => 'productive']);
    check($r[0] === 422 && $r[1]['detail'] === 'reserved_site', 'nor with another spelling of the same key');
    foreach ([['area_id' => Util::id($o['agentes']), 'position_id' => null], ['area_id' => null, 'position_id' => Util::id($o['base']['position_id'])]] as $target) {
        $r = adminRequest($platform, 'POST', '/app-classification/overrides', ['key' => $unknownKey, 'category' => 'productive'] + $target);
        check($r[0] === 422 && $r[1]['detail'] === 'reserved_site', 'nor as an exception of an area or position');
    }
    foreach ([$unknown, 'página sin RECONOCER'] as $name) {
        $r = adminRequest($platform, 'POST', '/app-sites', ['name' => $name, 'pattern' => 'cualquiera', 'category' => 'productive']);
        check($r[0] === 422 && $r[1]['detail'] === 'reserved_site', 'nor a company site with that name');
    }
    $db->run("INSERT INTO app_classification (tenant_id,id,process_name,category) VALUES (?,?,?,'productive')", [$t, Util::bin(Util::uuid()), $unknownKey]);
    $db->run("INSERT INTO app_classification_overrides (tenant_id,id,process_name,category,area_id) VALUES (?,?,?,'productive',?)", [$t, Util::bin(Util::uuid()), $unknownKey, $o['agentes']]);
    $calc();
    check($summary('ag808') === ['w' => 2830, 'p' => 2330, 'n' => 500, 'u' => 0], 'a row in the catalogue does not classify it either');
    $db->run('DELETE FROM app_classification WHERE tenant_id=? AND process_name=?', [$t, $unknownKey]); $db->run('DELETE FROM app_classification_overrides WHERE tenant_id=? AND process_name=?', [$t, $unknownKey]);
    // La excepcion por area del navegador tambien vale para sus paginas sin reconocer; y sin clasificacion, sin clasificar.
    $db->run("INSERT INTO app_classification_overrides (tenant_id,id,process_name,category,area_id) VALUES (?,?,'chrome.exe','neutral',?)", [$t, Util::bin(Util::uuid()), $o['agentes']]);
    $calc();
    check($summary('ag808') === ['w' => 2830, 'p' => 2330, 'n' => 0, 'u' => 0], 'the exception of the browser applies to its unrecognized pages ' . json_encode($summary('ag808')));
    $db->run("DELETE FROM app_classification_overrides WHERE tenant_id=? AND process_name='chrome.exe'", [$t]); $db->run("DELETE FROM app_classification WHERE tenant_id=? AND process_name='chrome.exe'", [$t]);
    $calc();
    check($summary('ag808') === ['w' => 2830, 'p' => 2330, 'n' => 0, 'u' => 500], 'unclassified browser: its unrecognized pages are unclassified ' . json_encode($summary('ag808')));

    // 4) Regla de 3 personas: «Gestor AZC» lo usan tres (una con otras mayusculas); «Portal Dos», dos; un nombre propio, una.
    $send('agTorre', 'chrome', 'Expediente 44 - GESTOR AZC - Google Chrome', 300); $send('jur808', 'firefox', 'Expediente 45 — Gestor AZC — Mozilla Firefox', 200);
    $send('agTorre', 'chrome', 'Inicio | Portal Dos - Google Chrome', 150); $send('jur808', 'chrome', 'Inicio | Portal Dos - Google Chrome', 50);
    $send('juan', 'chrome', 'Caso Perez Gomez - Google Chrome', 90);
    $calc();
    $overview = fn (array $admin): array => expect(adminRequest($admin, 'GET', '/app-classification'), 200, 'classification overview');
    $first = $overview($platform); $review = $first['pages_review'];
    check(count($review['pages']) === 1 && mb_strtolower($review['pages'][0]['name']) === 'gestor azc' && $review['pages'][0]['active_seconds'] === 1100 && $review['pages'][0]['people'] === 3, 'only names of 3 or more people ' . json_encode($review));
    check($review['others'] === ['names' => 2, 'active_seconds' => 290], 'the rest in one row, without names ' . json_encode($review['others']));
    check(!str_contains(Util::json($first), 'Portal Dos') && !str_contains(Util::json($first), 'Perez') && !str_contains(Util::json($first), 'Expediente'), 'no other page name in the response');
    // Navegador: ag808 2830 menos 900 de Word; coord2 700; agTorre 450; jur808 250; juan 90.
    $browser = (int) $db->one("SELECT SUM(active_seconds) s FROM episodes WHERE tenant_id=? AND process_name IN ('chrome','chrome.exe','msedge','firefox')", [$t])['s'];
    check($review['active_seconds'] === 1390 && $review['browser_seconds'] === $browser && $browser === 1930 + 700 + 450 + 250 + 90, 'review: unrecognized time over browser time ' . json_encode([$review['browser_seconds'], $browser]));
    $apps = array_column($first['apps'], null, 'key');
    check(($apps[$unknownKey]['active_seconds_30d'] ?? null) === 1390 && $apps[$unknownKey]['people_30d'] === 4 && $apps[$unknownKey]['classifiable'] === false && $apps[$unknownKey]['label'] === $unknown
        && $apps[$unknownKey]['base_category'] === null && $apps[$unknownKey]['company_category'] === null, 'the list shows it without category and not classifiable ' . json_encode($apps[$unknownKey] ?? null));
    check($apps['chrome']['classifiable'] === true && $apps['site:Gmail']['classifiable'] === true, 'the others are classifiable');
    // Lo mismo en todas las lecturas: sin clasificar del dia = solo lo del navegador sin clasificar (chrome.exe).
    $unclassified = array_sum(array_map(fn ($w) => $summary($w)['u'], array_keys($people)));
    check($unclassified === 500, 'unclassified seconds of the day are only those of the unclassified browser ' . $unclassified);
    $uid = $people['ag808']['uid'];
    $activity = expect(adminRequest($platform, 'GET', "/users/$uid/activity?from=$day&to=$next"), 200, 'activity')['totals'];
    check($activity['unclassified_percent'] == round(100 * 500 / 2830, 2), 'unclassified_percent of the person ' . json_encode($activity['unclassified_percent']));
    $windows = expect(adminRequest($platform, 'GET', "/users/$uid/windows?from=$day&to=$next"), 200, 'windows')['data'];
    $sites = []; foreach ($windows as $w) { $sites[$w['site'] ?? '-'] = ($sites[$w['site'] ?? '-'] ?? 0) + $w['active_seconds']; } ksort($sites);
    check($sites === ['-' => 1100, 'Gmail' => 600, 'Google' => 330, $unknown => 600, 'Sistema Raro' => 200], 'windows: unrecognized pages with their own site label ' . json_encode($sites, JSON_UNESCAPED_UNICODE));
    $timeline = expect(adminRequest($platform, 'GET', "/users/$uid/timeline?day=$day"), 200, 'timeline')['data'];
    check(array_count_values(array_map(fn ($r) => $r['site'] ?? '-', $timeline)) === ['Gmail' => 1, $unknown => 2, 'Google' => 2, 'Sistema Raro' => 1, '-' => 5], 'timeline: same labels');
    $blocks = expect(adminRequest($platform, 'GET', "/users/$uid/day-summary?day=$day"), 200, 'day summary')['blocks'];
    check(array_sum(array_column(array_filter($blocks, fn ($b) => $b['kind'] === 'activity'), 'active_seconds')) === 2830, 'day summary: same time in use');
    $report = array_column(expect(adminRequest($platform, 'GET', "/reports/apps?from=$day&to=$next"), 200, 'apps report')['data'], 'active_seconds', 'process_name');
    check(array_sum($report) === 2830 + 700 + 450 + 250 + 90 && $report['msedge'] === 100 && $report['chrome.exe'] === 500, 'apps report: by process, same totals ' . json_encode($report));
    $pages = fn (): array => $db->run('SELECT day,user_id,page,active_seconds FROM page_usage_daily WHERE tenant_id=? ORDER BY day,user_id,page', [$t])->fetchAll();
    check(array_sum(array_column($pages(), 'active_seconds')) === 1390, 'page_usage_daily adds up to the unrecognized time');
    $filled = $pages(); $calc();
    check($pages() === $filled && $overview($platform)['pages_review'] === $review, 'recalculating rewrites the same rows');

    // 5) Permiso: sin actividad.titulos_ver la lista va null, por el panel y por el Portal.
    accessResetPreloginQuota();
    foreach (['zafra' => ['reportes.ver', 'actividad.titulos_ver'], 'bl1' => ['reportes.ver']] as $name => $permissions) {
        $account = accessAccount($db, $o, $name, $permissions, AccessScope::all());
        $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$t, $o[$name]['id']]);
        $portal = expect(portalRequest('GET', '/app-classification', null, expect(portalLogin($account['email'], $account['password']), 200, "portal login $name")['access_token']), 200, "portal classification $name");
        $expected = $name === 'zafra' ? $review : null;
        check($overview($account)['pages_review'] === $expected && $portal['pages_review'] === $expected, 'pages to review only with actividad.titulos_ver: ' . $name);
        check($portal['apps'] === $first['apps'], 'the rest of the screen does not depend on that permission');
    }

    // 6) Crear el sitio: lo que entra despues se reconoce; lo anterior queda como estaba (no se reclasifica).
    expect(adminRequest($platform, 'POST', '/app-sites', ['name' => 'Gestor AZC', 'pattern' => 'Gestor AZC', 'category' => 'productive']), 200, 'create the site from the list');
    check($send('ag808', 'chrome', 'Expediente 13 - Gestor AZC - Google Chrome', 100)['site'] === 'Gestor AZC', 'from now on the page is recognized');
    $calc();
    check($summary('ag808') === ['w' => 2930, 'p' => 2430, 'n' => 0, 'u' => 500], 'new time classified by its site, the old one still by its browser');

    // 7) Tope de 100 nombres: los demas, aunque los usen 3 personas, se suman en «otras»; nada de hace mas de 7 dias.
    $users = array_map(fn ($p) => $p['user'], array_slice(array_values($people), 0, 3));
    for ($i = 1; $i <= 105; $i++) { foreach ($users as $u) { $db->run('INSERT INTO page_usage_daily (tenant_id,day,user_id,page,active_seconds) VALUES (?,UTC_DATE(),?,?,?)', [$t, $u, sprintf('Página %03d', $i), 1000 + $i]); } }
    $db->run("INSERT INTO page_usage_daily (tenant_id,day,user_id,page,active_seconds) VALUES (?,UTC_DATE()-INTERVAL 8 DAY,?,'Vieja',5000)", [$t, $users[0]]);
    $r = $overview($platform)['pages_review'];
    check(count($r['pages']) === 100 && $r['pages'][0] === ['name' => 'Página 105', 'active_seconds' => 3315, 'people' => 3] && $r['pages'][99]['name'] === 'Página 006'
        && $r['others'] === ['names' => 8, 'active_seconds' => 3 * (1001 + 1002 + 1003 + 1004 + 1005) + 1390], 'the 100 with most time; the rest in others ' . json_encode([$r['others'], $r['pages'][99]]));
    // Sin nada por revisar: lista vacia, no null.
    $empty = secondTenant($db); $admin = $platform; $admin['tenant'] = $empty['tenant_id'];
    check($overview($admin)['pages_review'] === ['active_seconds' => 0, 'browser_seconds' => 0, 'pages' => [], 'others' => ['names' => 0, 'active_seconds' => 0]], 'nothing to review');
    // Copia mensual (tools/backup-pages.php): una linea por fila del mes, repetible y legible solo por la cuenta.
    $dir = sys_get_temp_dir() . '/keeper-pages-' . bin2hex(random_bytes(6));
    $backup = static function (array $args): array {
        $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/tools/backup-pages.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]); fclose($pipes[1]); fclose($pipes[2]);
        return [proc_close($p), json_decode($out, true)];
    };
    $month = gmdate('Y-m');
    $rows = (int) $db->one("SELECT COUNT(*) n FROM page_usage_daily p JOIN tenants t ON t.tenant_id=p.tenant_id AND t.deleted_at IS NULL WHERE day>=? AND day<?", ["$month-01", gmdate('Y-m-d', strtotime("$month-01 +1 month"))])['n'];
    foreach ([1, 2] as $try) {
        [$code, $res] = $backup([$dir, $month]);
        check($code === 0 && $rows > 0 && $res['rows'] === $rows && count(gzfile("$dir/paginas-$month.jsonl.gz")) === $rows && count(glob("$dir/*")) === 1, "monthly backup run $try writes every row of the month once " . json_encode([$code, $res, $rows]));
    }
    $line = json_decode(gzfile("$dir/paginas-$month.jsonl.gz")[0], true);
    check(array_keys($line) === ['tenant_id', 'day', 'user_id', 'page', 'active_seconds'], 'backup keeps tenant, day, person, page and time');
    check($backup([$dir, '2026-13'])[0] === 2 && $backup([])[0] === 2, 'backup rejects a bad month or no folder');
    // Vida de las copias: 6 meses (decision del dueno 2026-11-24). Solo borra sus propios archivos y solo si la copia salio bien.
    $ago = static fn (int $n): string => (new DateTimeImmutable(gmdate('Y-m-01')))->modify("-$n month")->format('Y-m');
    $old = "$dir/paginas-{$ago(7)}.jsonl.gz"; $kept = "$dir/paginas-{$ago(6)}.jsonl.gz"; $other = "$dir/otro-{$ago(20)}.jsonl.gz";
    foreach ([$old, $kept, $other] as $f) { file_put_contents($f, 'x'); }
    check($backup([$dir, '2026-13'])[0] === 2 && is_file($old), 'a failed backup deletes no copy');
    [$code, $res] = $backup([$dir, $month]);
    check($code === 0 && $res['deleted'] === 1 && !is_file($old) && is_file($kept) && is_file($other) && is_file("$dir/paginas-$month.jsonl.gz"), 'copies older than 6 months are deleted, the rest stay ' . json_encode([$code, $res]));
    check($backup([$dir, $month])[1]['deleted'] === 0, 'old copies are deleted once');
    array_map('unlink', glob("$dir/*")); rmdir($dir);
    echo 'PASS page sites (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
