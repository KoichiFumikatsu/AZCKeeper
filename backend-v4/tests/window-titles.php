<?php
declare(strict_types=1);
use Keeper\{AccessScope,Database,PanelActivity,Util};

// Titulos de ventana (decision del dueño 2026-11-17: «Keeper debe entregar tambien los titulos de ventana; el Keeper
// anterior ya los tenia»). Se guardan si la persona tiene «Sitios web visitados» (sitios), completos hasta 1024
// caracteres (0073). Se leen por persona solo con actividad.titulos_ver y esa funcion, igual por el panel y el Portal,
// y nunca en reportes de equipo.
function windowTitlesTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $person = $o['ag808']; $uid = Util::id($person['id']);
    $platformId = Util::bin(Keeper\AdminAuth::PLATFORM);
    // Plan propio sin «Sitios web visitados»: el cliente si tiene la funcion, la persona no.
    $noSites = Util::bin(Util::uuid());
    $db->run('INSERT INTO person_plans (tenant_id,id,name) VALUES (?,?,?)', [$platformId, $noSites, 'Sin sitios ' . substr(Util::uuid(), 0, 8)]);
    foreach (['productividad', 'cumplimiento'] as $f) { $db->run('INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,?)', [$platformId, $noSites, $f]); }
    $sitesOff = function () use ($db, $t, $person, $platformId, $noSites): void { $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$platformId, $noSites, $t, $person['id']]); };
    $sitesOn = function () use ($db, $t, $person): void { $db->run('UPDATE users SET plan_tenant_id=NULL,plan_id=NULL WHERE tenant_id=? AND id=?', [$t, $person['id']]); };

    // Ingesta por el agente (plan Completo del cliente: con sitios).
    $key = keypair(); $token = enroll($db, $person, $key); policy($db, $token);
    $device = Util::bin($token['device_id']); $bearer = $token['access_token'];
    $db->run('UPDATE device_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND device_id=?', [$t, $device]);
    $n = 0; $base = time() - 3000;
    $send = function (string $process, ?string $title, int $active) use ($key, $bearer, $base, &$n): string {
        $n++;
        $e = ['event_id' => Util::uuid(), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', $base + $n * 120), 'ended_at' => gmdate('Y-m-d\TH:i:s\Z', $base + $n * 120 + 60),
            'process_name' => $process, 'active_seconds' => $active, 'idle_seconds' => 60 - $active];
        if ($title !== null) { $e['window_title'] = $title; }
        $ack = expect(request('POST', '/client/episodes:batch', ['episodes' => [$e]], $key, $bearer, Util::uuid()), 200, 'title episode ' . $n)['acks'][0];
        check($ack === ['event_id' => $e['event_id'], 'status' => 'accepted', 'retryable' => false], 'title episode accepted ' . $n);
        return $e['event_id'];
    };
    $stored = fn (string $id) => $db->one('SELECT window_title,site FROM episodes WHERE tenant_id=? AND device_id=? AND event_id=?', [$t, $device, Util::bin($id)]);
    $long = 'Informe ' . str_repeat('á', 1016);
    $ids = ['gmail' => $send('chrome', 'Recibidos - Gmail - Google Chrome', 50), 'contrato' => $send('WINWORD', 'Contrato.docx - Word', 50), 'contrato2' => $send('WINWORD', 'Contrato.docx - Word', 40),
        'memorial' => $send('WINWORD', 'Memorial.docx - Word', 30), 'long' => $send('notepad', $long, 20), 'untitled' => $send('WINWORD', null, 10), 'empty' => $send('WINWORD', '', 10)];
    check($stored($ids['contrato'])['window_title'] === 'Contrato.docx - Word' && $stored($ids['gmail'])['window_title'] === 'Recibidos - Gmail - Google Chrome' && $stored($ids['gmail'])['site'] !== null,
        'with sitios the title is stored, next to the site');
    check(mb_strlen($long) === 1024 && strlen($long) === 2040 && $stored($ids['long'])['window_title'] === $long, 'a 1024-character title (agent and contract limit) is accepted and stored whole');
    check($stored($ids['untitled'])['window_title'] === null, 'an episode without title stores NULL');
    $sitesOff();
    $ids['off'] = $send('WINWORD', 'Sin sitios.docx - Word', 45); $ids['offChrome'] = $send('chrome', 'Recibidos - Gmail - Google Chrome', 5);
    check($stored($ids['off']) === ['window_title' => null, 'site' => null] && $stored($ids['offChrome']) === ['window_title' => null, 'site' => null], 'without sitios the episode is stored without title nor site');
    $sitesOn();
    // Once titulos de Excel (directo en la base): solo salen los PanelActivity::TITLES_PER_APP con mas uso.
    $da = $db->one('SELECT id FROM device_assignments WHERE tenant_id=? AND device_id=?', [$t, $device])['id'];
    $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $person['id']])['id'];
    for ($i = 1; $i <= 11; $i++) {
        $s = $base + 1200 + $i * 60;
        $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,window_title,active_seconds,idle_seconds,call_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,0,?)',
            [$t, $device, Util::bin(Util::uuid()), $person['id'], $da, $ua, gmdate('Y-m-d', $s), gmdate('Y-m-d H:i:s', $s), gmdate('Y-m-d H:i:s', $s + 30), 'EXCEL', sprintf('Libro %02d.xlsx - Excel', $i), $i, random_bytes(32)]);
    }

    // Lecturas: cuenta con el permiso (zafra), sin el permiso (juan) y superadmin; todas con alcance de toda la empresa.
    accessResetPreloginQuota();
    $accounts = ['with' => accessAccount($db, $o, 'zafra', ['reportes.ver', 'usuarios.ver', 'actividad.titulos_ver'], AccessScope::all()),
        'without' => accessAccount($db, $o, 'juan', ['reportes.ver', 'usuarios.ver'], AccessScope::all())];
    $tokens = [];
    foreach (['with' => 'zafra', 'without' => 'juan'] as $who => $name) {
        $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$t, $o[$name]['id']]);
        $tokens[$who] = expect(portalLogin($accounts[$who]['email'], $accounts[$who]['password']), 200, 'titles portal login ' . $who)['access_token'];
    }
    $platform = sharedPlatform($db); $platform['tenant'] = $t;
    $zone = new DateTimeZone($db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$t])['timezone']);
    $days = array_values(array_unique(array_map(fn ($s) => (new DateTimeImmutable('@' . $s))->setTimezone($zone)->format('Y-m-d'), [$base, time()])));
    $range = '?from=' . (new DateTimeImmutable($days[0]))->modify('-1 day')->format('Y-m-d') . '&to=' . (new DateTimeImmutable(end($days)))->modify('+1 day')->format('Y-m-d');
    $pairs = 0;
    $both = function (string $who, string $path) use ($accounts, $tokens, &$pairs): array {
        $portal = expect(portalRequest('GET', $path, null, $tokens[$who]), 200, 'portal ' . $who . ' ' . $path);
        $panel = expect(adminRequest($accounts[$who], 'GET', $path), 200, 'panel ' . $who . ' ' . $path);
        check($portal === $panel, 'portal answers like the panel: ' . $who . ' ' . $path);
        $pairs++;
        return $portal;
    };
    $windows = fn (callable $read) => $read("/users/$uid/windows$range")['data'];
    $timeline = function (callable $read) use ($uid, $days): array { $rows = []; foreach ($days as $d) { array_push($rows, ...$read("/users/$uid/timeline?day=$d")['data']); } return $rows; };
    $row = fn (array $rows, string $process, bool $site) => array_values(array_filter($rows, fn ($r) => $r['process_name'] === $process && ($r['site'] !== null) === $site))[0] ?? null;
    $with = fn (string $path) => $both('with', $path); $without = fn (string $path) => $both('without', $path);
    $asPlatform = fn (string $path) => expect(adminRequest($platform, 'GET', $path), 200, 'platform ' . $path);

    // Con el permiso y la funcion: titulos por aplicacion, de mayor a menor tiempo en uso; vacio si no hay guardados.
    $w = $windows($with);
    check($row($w, 'WINWORD', false)['titles'] === [['title' => 'Contrato.docx - Word', 'active_seconds' => 90], ['title' => 'Memorial.docx - Word', 'active_seconds' => 30]],
        'windows: titles of the app ordered by time in use; untitled, empty and unstored ones left out ' . json_encode($row($w, 'WINWORD', false)['titles'] ?? null));
    check($row($w, 'chrome', true)['titles'] === [['title' => 'Recibidos - Gmail - Google Chrome', 'active_seconds' => 50]] && $row($w, 'chrome', false)['titles'] === []
        && $row($w, 'notepad', false)['titles'] === [['title' => $long, 'active_seconds' => 20]], 'windows: titles per app and site; present but empty without stored titles; long title whole');
    $excel = $row($w, 'EXCEL', false)['titles'];
    check(PanelActivity::TITLES_PER_APP === 10 && count($excel) === 10 && $excel[0] === ['title' => 'Libro 11.xlsx - Excel', 'active_seconds' => 11] && end($excel) === ['title' => 'Libro 02.xlsx - Excel', 'active_seconds' => 2],
        'windows: only the 10 titles with most time in use');
    $items = $timeline($with);
    check(count($items) === 20 && !array_filter($items, fn ($r) => !array_key_exists('title', $r)), 'timeline: every entry carries title');
    check(array_map(fn ($r) => $r['title'], array_slice($items, 0, 9)) === ['Recibidos - Gmail - Google Chrome', 'Contrato.docx - Word', 'Contrato.docx - Word', 'Memorial.docx - Word', $long, null, null, null, null],
        'timeline: title per entry, null when none was stored');
    check($windows($asPlatform) === $w && $timeline($asPlatform) === $items, 'superadmin sees the same titles');

    // Sin el permiso: el campo no existe (no vacio), en las dos puertas.
    $wo = $windows($without); $io = $timeline($without);
    check(count($wo) === count($w) && !array_filter($wo, fn ($r) => array_key_exists('titles', $r)) && !array_filter($io, fn ($r) => array_key_exists('title', $r)), 'without actividad.titulos_ver no titles field');
    check(!str_contains(Util::json([$wo, $io]), 'Contrato.docx'), 'without the permission no title text');
    // Con el permiso pero la persona sin «Sitios web visitados»: tampoco, ni para superadmin.
    $sitesOff();
    $wf = $windows($with); $if = $timeline($with);
    check(!array_filter($wf, fn ($r) => array_key_exists('titles', $r)) && !array_filter($if, fn ($r) => array_key_exists('title', $r)) && !str_contains(Util::json([$wf, $if, $windows($asPlatform)]), 'Contrato.docx'),
        'person without sitios: no titles field even with the permission or as superadmin');
    $sitesOn();

    // Reportes de equipo y de la persona fuera de ventanas y linea de tiempo: nunca titulos.
    $secret = ['Contrato.docx', 'Memorial.docx', 'Libro 0', 'Recibidos - Gmail', 'Informe '];
    foreach (['/reports/apps' . $range, '/reports/people' . $range, '/dashboard', '/reports/presence', "/users/$uid/activity" . $range, '/app-classification',
        '/reports/supervisor?tenant_id=' . $tid, "/users/$uid/supervisor-summary?day=" . end($days)] as $path) {
        // Las dos puertas; sin comparar entre si (estos reportes llevan la hora en que se generan).
        $json = Util::json([expect(portalRequest('GET', $path, null, $tokens['with']), 200, 'portal team ' . $path), expect(adminRequest($accounts['with'], 'GET', $path), 200, 'panel team ' . $path)]);
        check(!array_filter($secret, fn ($s) => str_contains($json, $s)), 'no window title in ' . $path);
    }
    echo 'PASS window titles (' . ($GLOBALS['checks'] - $before) . ' assertions; ' . $pairs . " paired requests)\n";
}
