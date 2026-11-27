<?php
declare(strict_types=1);
use Keeper\{Config,Database,Util,Validator};

// Pantallazos (decisiones de Koichi 2026-11-27). Plan: docs/superpowers/plans/2026-11-27-pantallazos.md
function screenshotTests(Database $db): void
{
    screenshotSchemaTests($db);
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
