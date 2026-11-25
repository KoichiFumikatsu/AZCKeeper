<?php
declare(strict_types=1);
use Keeper\{AccessScope,AdminAuth,Database,Portal,Util,Validator};

// Motor (fase 1, plan 2026-11-25): lecturas de varias empresas, alcance y entrega de una persona, y como cuenta cada ventana.
function engineContractTests(): void
{
    $before = $GLOBALS['checks'];
    $v = new Validator(); $marked = [];
    foreach ($v->contract['paths'] as $path => $ops) {
        foreach ($ops as $method => $op) { if (is_array($op) && ($op['x-multi-tenant'] ?? false)) { $marked[$op['operationId']] = [$method, $path]; } }
    }
    check(isset($marked['getSupervisorOverview']), 'Supervisor is multi tenant by mark, not by name');
    foreach ($marked as $op => [$method, $path]) {
        check($method === 'get', "$op: a multi tenant operation only reads");
        if (str_starts_with($path, '/engine/')) {
            $o = $v->contract['paths'][$path]['get'];
            check(($o['x-platform-only'] ?? false) === true && $o['security'] === [['adminSession' => []]] && !Portal::allowed('GET', $path), "$op: platform only, never by the Portal");
        }
    }
    echo 'PASS engine contract (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineCompaniesTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db);
    // ag808 sin contacto desde antier, jur808 sin equipo, juan inactivo.
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND user_id=?', [$t, $o['ag808']['id']]);
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND user_id=?", [$t, $o['jur808']['id']]);
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, $o['juan']['id']]);
    $n = fn (string $sql): int => (int) $db->one($sql, [$t])['n'];
    $people = $n("SELECT COUNT(*) n FROM users WHERE tenant_id=? AND status='active'");
    $with = $n("SELECT COUNT(DISTINCT u.id) n FROM users u JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active' WHERE u.tenant_id=? AND u.status='active'");
    $zero = $n("SELECT COUNT(DISTINCT u.id) n FROM users u JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active' AND d.last_seen_at>=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE u.tenant_id=? AND u.status='active'");
    $read = fn (): array => expect(adminRequest($platform, 'GET', '/engine/companies'), 200, 'companies of the platform');
    $body = $read(); $mine = array_column($body['data'], null, 'id')[$tid] ?? null;
    check($mine !== null && $mine['people'] === $people && $mine['people_with_device'] === $with && $mine['sending_today'] === $zero && $with > 2 && $zero < $with && $with < $people,
        'people, with device and sending today ' . json_encode([$mine, $people, $with, $zero]));
    check($mine['companies'] === 2 && $mine['timezone'] === 'America/Bogota' && $mine['today'] === (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d'), 'internal companies and local day');
    check(in_array(Util::id($o['base']['firm_id']), array_column($mine['firms'], 'id'), true), 'firms of the company');
    check(!isset(array_column($body['data'], null, 'id')[AdminAuth::PLATFORM]) && $body['failed'] === [], 'the platform tenant is not a company');
    $db->run('UPDATE org_units SET active=FALSE WHERE tenant_id=? AND id=?', [$t, $o['bl']]);
    check(array_column($read()['data'], null, 'id')[$tid]['companies'] === 1, 'an inactive unit is not counted');
    $db->run('UPDATE tenants SET archived_at=UTC_TIMESTAMP(6) WHERE tenant_id=?', [$t]);
    check(!isset(array_column($read()['data'], null, 'id')[$tid]), 'an archived company is not listed');
    $db->run('UPDATE tenants SET archived_at=NULL WHERE tenant_id=?', [$t]);
    accessResetPreloginQuota();
    $client = accessAccount($db, $o, 'zafra', ['usuarios.ver', 'equipos.ver', 'reportes.ver'], AccessScope::all());
    check(adminRequest($client, 'GET', '/engine/companies')[0] === 403, 'a client account cannot read the engine');
    check(request('GET', '/engine/companies')[0] === 401, 'nor without a session');
    echo 'PASS engine companies (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function enginePeopleTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $admin = ['tenant' => $t] + $platform;
    $zone = new DateTimeZone('America/Bogota'); $today = (new DateTimeImmutable('now', $zone))->format('Y-m-d'); $next = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND user_id=?', [$t, $o['ag808']['id']]);
    $db->run("UPDATE devices SET status='decommissioned' WHERE tenant_id=? AND user_id=?", [$t, $o['jur808']['id']]);
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,'PC-viejo','4.0','test','test',1024,'[]',UTC_TIMESTAMP(6)-INTERVAL 5 DAY)", [$t, Util::bin(Util::uuid()), $o['zafra']['id']]);
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,'PC-nunca','4.0','test','test',1024,'[]',NULL)", [$t, Util::bin(Util::uuid()), $o['zafra']['id']]);
    // Uso de hoy de bl1; los demas, sin datos.
    $ua = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $o['bl1']['id']])['id'];
    $db->run("INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through,window_active_seconds,unproductive_seconds,unclassified_seconds,sample_count)
        VALUES (?,?,?,?,3600,60,1800,28800,0,NULL,'engine-test','America/Bogota',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),3600,0,0,10)", [$t, $today, $o['bl1']['id'], $ua]);
    $device = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o['bl1']['id']])['id'];
    $db->run("INSERT INTO device_hardening_status (tenant_id,device_id,state,last_step,detail,reported_at) VALUES (?,?,'hardened',7,'ok',UTC_TIMESTAMP(6))", [$t, $device]);

    $list = fn (string $q = ''): array => expect(adminRequest($platform, 'GET', "/engine/people?tenant_id=$tid$q"), 200, "people $q");
    $all = $list(); $by = array_column($all['data'], null, 'display_name');
    check([$by['ag808']['state'], $by['jur808']['state'], $by['bl1']['state']] === ['silent', 'no_device', 'sending'] && $by['jur808']['device'] === null && $by['jur808']['devices'] === 0, 'states ' . json_encode(array_column($all['data'], 'state', 'display_name')));
    check($by['zafra']['devices'] === 3 && $by['zafra']['device']['hostname'] === 'PC-zafra', 'one row per person, with the device seen last ' . json_encode($by['zafra']['device']));
    $active = (int) $db->one("SELECT COUNT(*) n FROM users WHERE tenant_id=? AND status='active'", [$t])['n'];
    check($all['counts']['total'] === $active && count($all['data']) === $active && array_sum($all['counts']) === 2 * $active && $all['next_cursor'] === null && $all['failed'] === [], 'every active person once ' . json_encode($all['counts']));
    $states = array_column($all['data'], 'state'); $order = ['silent' => 0, 'no_device' => 1, 'sending' => 2]; $sorted = $states; usort($sorted, fn ($a, $b) => $order[$a] <=> $order[$b]);
    check($states === $sorted, 'those that do not send go first');
    foreach (['sending', 'silent', 'no_device'] as $state) { $x = $list("&state=$state"); check(count($x['data']) === $all['counts'][$state] && $x['counts'] === $all['counts'], "filter $state keeps the counts"); }
    // Uso de hoy: el mismo numero que la ficha; sin datos no es cero.
    check($by['bl1']['today']['reported'] === true && $by['bl1']['today']['active_seconds'] === 3600 && $by['bl1']['hardening'] === ['state' => 'hardened', 'last_step' => 7] && $by['ag808']['hardening'] === null, 'use of today and hardening ' . json_encode($by['bl1']));
    check($by['ag808']['today'] === ['day' => $today, 'reported' => false, 'active_seconds' => null, 'productivity_percent' => null], 'no data is not zero ' . json_encode($by['ag808']['today']));
    foreach ($all['data'] as $p) {
        $totals = expect(adminRequest($admin, 'GET', "/users/{$p['id']}/activity?from=$today&to=$next"), 200, 'activity of today')['totals'];
        check($p['today']['productivity_percent'] === $totals['productivity_percent'] && ($p['today']['active_seconds'] ?? 0) === $totals['active_seconds'], 'same numbers as the person page: ' . $p['display_name']);
    }
    // Busqueda por persona y por equipo, con comodines literales.
    check(array_column($list('&q=PC-bl1')['data'], 'display_name') === ['bl1'] && array_column($list('&q=BL2')['data'], 'display_name') === ['bl2'], 'search by device and by name');
    check($list('&q=' . rawurlencode('%'))['data'] === [] && $list('&q=' . rawurlencode('_'))['data'] === [] && $list('&q=' . rawurlencode('='))['data'] === [], 'wildcards are literal');
    check($list('&q=PC-viejo')['data'][0]['device']['hostname'] === 'PC-zafra', 'search by any device, shown with the newest one');
    // Firma y persona: exigen empresa, y deben ser de ella.
    $get = fn (string $path): array => adminRequest($platform, 'GET', $path);
    check($get('/engine/people?firm_id=' . Util::id($o['base']['firm_id']))[0] === 422 && $get('/engine/people?user_id=' . Util::id($o['bl1']['id']))[0] === 422, 'firm or person without company: 422');
    $other = secondTenant($db);
    check($get("/engine/people?tenant_id=$tid&firm_id=" . Util::id($other['firm_id']))[0] === 404 && $get("/engine/people?tenant_id=" . AdminAuth::PLATFORM)[0] === 404 && $get('/engine/people?tenant_id=' . Util::uuid())[0] === 404, 'firm or company that is not: 404');
    check($list('&user_id=' . Util::id($other['id']))['data'] === [], 'a person of another company is not found');
    $one = $list('&user_id=' . Util::id($o['bl1']['id']))['data'];
    check(count($one) === 1 && $one[0]['site']['name'] === 'Tequendama' && $one[0]['company']['name'] === 'BilingueLaw' && $one[0]['area']['name'] === 'Agentes de servicio' && $one[0]['firm']['id'] === Util::id($o['base']['firm_id']), 'one person with its place');
    check(count($list('&firm_id=' . Util::id($o['base']['firm_id']))['data']) === $active, 'filter by firm');
    // Paginas: no repiten ni pierden a nadie, aunque la ultima persona mostrada deje de estar activa; el cursor es de esos filtros.
    $a = $list('&limit=3'); $seen = array_column($a['data'], 'id');
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, Util::bin($seen[2])]);
    for ($cursor = $a['next_cursor']; $cursor !== null; $cursor = $x['next_cursor']) { $x = $list('&limit=3&cursor=' . rawurlencode($cursor)); array_push($seen, ...array_column($x['data'], 'id')); }
    sort($seen); $ids = array_column($all['data'], 'id'); sort($ids);
    check($seen === $ids, 'pages neither repeat nor lose anybody');
    check($get("/engine/people?tenant_id=$tid&limit=3&state=sending&cursor=" . rawurlencode($a['next_cursor']))[0] === 404 && $get("/engine/people?tenant_id=$tid&limit=51")[0] === 422, 'cursor of other filters rejected, 50 at most');
    // Todas las empresas a la vez, y solo para la plataforma.
    $tenants = []; for ($cursor = ''; $cursor !== null; $cursor = $x['next_cursor']) { $x = expect($get('/engine/people' . ($cursor === '' ? '' : '?cursor=' . rawurlencode($cursor))), 200, 'all companies'); foreach ($x['data'] as $p) { $tenants[$p['tenant_id']] = true; } }
    check(isset($tenants[$tid], $tenants[Util::id($other['tenant_id'])]) && !isset($tenants[AdminAuth::PLATFORM]), 'several companies in one list');
    accessResetPreloginQuota();
    check(adminRequest(accessAccount($db, $o, 'bl1', ['usuarios.ver'], AccessScope::all()), 'GET', '/engine/people')[0] === 403, 'client account: 403');
    echo 'PASS engine people (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineTests(Database $db): void
{
    engineContractTests();
    engineCompaniesTests($db);
    enginePeopleTests($db);
}
