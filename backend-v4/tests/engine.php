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

function engineTests(Database $db): void
{
    engineContractTests();
    engineCompaniesTests($db);
}
