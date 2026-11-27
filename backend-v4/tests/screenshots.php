<?php
declare(strict_types=1);
use Keeper\{Config,Database,Features,PolicyCompiler,Util,Validator};

// Pantallazos (decisiones de Koichi 2026-11-27). Plan: docs/superpowers/plans/2026-11-27-pantallazos.md
function screenshotTests(Database $db): void
{
    screenshotSchemaTests($db);
    screenshotPolicyTests($db);
}

/** Fila minima de screenshots para probar el esquema. */
function screenshotRow(Database $db, string $tenant, string $device, array $over = []): array
{
    $row = ['tenant_id' => $tenant, 'id' => Util::bin(Util::uuid()), 'device_id' => $device, 'user_id' => null, 'event_id' => Util::bin(Util::uuid()),
        'taken_at' => '2026-11-27 15:00:00', 'day' => '2026-11-27', 'monitor' => 0, 'width' => 1280, 'height' => 720, 'quality' => 60, 'grayscale' => 0,
        'interval_minutes' => 10, 'bytes' => 1000, 'sha256' => random_bytes(32), 'received_at' => '2026-11-27 15:00:05', 'expires_at' => '2026-12-07 15:00:00'] + [];
    $row = $over + $row;
    $db->run('INSERT INTO screenshots (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
    return $row;
}

function screenshotSchemaTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $device = Util::bin(Util::uuid());
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities) VALUES (?,?,?,'PC-SHOT','4.0.31','test','test',1024,'[]')", [$t, $device, $a['id']]);
    foreach (['screenshots', 'screenshot_measures'] as $table) {
        check((bool) $db->one('SELECT 1 x FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table]), "table $table exists");
    }
    $first = screenshotRow($db, $t, $device);
    $fails = function (callable $f): bool { try { $f(); return false; } catch (PDOException) { return true; } };
    check($fails(fn () => screenshotRow($db, $t, $device, ['interval_minutes' => 20])), 'only 10, 15 or 30 minutes');
    check($fails(fn () => screenshotRow($db, $t, $device, ['event_id' => $first['event_id']])), 'the same capture and monitor is stored once');
    check(!$fails(fn () => screenshotRow($db, $t, $device, ['event_id' => $first['event_id'], 'monitor' => 1])), 'the second monitor of the same capture is its own row');
    check((bool) $db->one("SELECT code FROM permissions WHERE code='pantallazos.ver'"), 'the permission to see screenshots exists');
    // La funcion no se enciende en la migracion (secondTenant enciende todas para las pruebas): la enciende Koichi por plan.
    check(!str_contains(file_get_contents(dirname(__DIR__) . '/migrations/0080_screenshots.sql'), 'tenant_features'), 'the migration turns screenshots on for nobody');
    echo 'PASS screenshot schema (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Valores de la regla de pantallazos para las pruebas. */
function screenshotSettings(array $over = []): array
{
    return $over + ['mode' => 'measure', 'interval_minutes' => 10, 'width' => 1280, 'quality' => 60, 'grayscale' => false, 'skip_idle' => true,
        'variants' => [['width' => 1600, 'quality' => 60, 'grayscale' => false]]];
}

/** Plan de persona de la plataforma con todas las funciones de persona, pantallazos incluida (el plan Completo no la trae). */
function screenshotPlan(Database $db): string
{
    $platform = Util::bin('00000000-0000-4000-8000-000000000001'); $plan = Util::bin(Util::uuid());
    $db->run("INSERT INTO person_plans (tenant_id,id,name,badge_label) VALUES (?,?,?,'P')", [$platform, $plan, 'Con pantallazos ' . substr(Util::uuid(), 0, 8)]);
    foreach (Features::codes() as $f) { if (Features::CATALOG[$f]['level'] === 'person') { $db->run('INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,?)', [$platform, $plan, $f]); } }
    return $plan;
}

function screenshotPolicyTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $admin = adminFixture($db, [], [], true); $admin['tenant'] = $t;
    $plan = screenshotPlan($db); $platform = Util::bin('00000000-0000-4000-8000-000000000001');
    $mine = secondTenantMember($db, $a); $other = secondTenantMember($db, $a);
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$platform, $plan, $t, $mine['id']]);
    $body = fn (string $type, string $target, array $s) => ['name' => 'Pantallazos ' . substr(Util::uuid(), 0, 8), 'target_type' => $type, 'target_id' => Util::id($target), 'enabled' => true,
        'rules' => [], 'screenshots' => $s];
    $created = expect(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings())), 201, 'a firm screenshot rule');
    check(($created['screenshots']['mode'] ?? null) === 'measure', 'the rule answers with its screenshot settings');
    $doc = fn (array $u) => compilerDocument($db, (new PolicyCompiler($db))->recompile(Util::id($u['device']), Util::id($t)));
    check(!isset($doc($mine)->screenshots), 'an agent 4.0.30 never gets screenshots');
    $db->run("UPDATE devices SET agent_version='4.0.31' WHERE tenant_id=? AND id IN (?,?)", [$t, $mine['device'], $other['device']]);
    $got = $doc($mine)->screenshots ?? null;
    check(($got->mode ?? null) === 'measure' && $got->interval_minutes === 10 && $got->width === 1280 && count($got->variants) === 1, 'a 4.0.31 agent of the firm gets the firm settings');
    check(!isset($doc($other)->screenshots), 'without the function in her plan there is no capture');
    expect(adminRequest($admin, 'POST', '/policies', $body('user', $mine['id'], screenshotSettings(['mode' => 'send', 'interval_minutes' => 30]))), 201, 'a person rule');
    $got = $doc($mine)->screenshots ?? null;
    check(($got->mode ?? null) === 'send' && $got->interval_minutes === 30, 'the person rule beats the firm rule');
    expect(adminRequest($admin, 'POST', '/policies', $body('user', $mine['id'], screenshotSettings(['mode' => 'off']))), 201, 'a later person rule that turns it off');
    check(!isset($doc($mine)->screenshots), 'off removes the section');
    check(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings(['interval_minutes' => 20])))[0] === 422, 'only 10, 15 or 30 minutes');
    check(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings(['width' => 2400])))[0] === 422, 'width up to 1920');
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='pantallazos'", [$t]);
    $r = adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings()));
    check($r[0] === 403 && ($r[1]['detail'] ?? '') === 'feature_not_contracted:pantallazos', 'without the function contracted the rule is refused');
    check(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings(['mode' => 'off'])))[0] === 201, 'turning it off never needs the function');
    echo 'PASS screenshot policy (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
