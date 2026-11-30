<?php
declare(strict_types=1);
use Keeper\{ApiError,Database,PersonScore,PortalKeys,ScoreSettings,Util};

/** Puntaje de la persona por la llave del Portal (docs/superpowers/specs/2026-11-30-puntaje-portal-design.md). */
function portalScoreTests(Database $db): void
{
    scoreSettingsTests($db);
}

/** Comando de ajustes: salida y codigo de salida. */
function scoreCli(array $args): array
{
    $proc = proc_open(array_merge([PHP_BINARY, dirname(__DIR__) . '/config/score-settings.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($proc), $out];
}

function scoreSettingsTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $t = secondTenant($db)['tenant_id'];
    check(ScoreSettings::at(ScoreSettings::history($db, $t), '2026-11-30') === ScoreSettings::DEFAULTS, 'without rows the score uses 30/50/20 and 60');
    ScoreSettings::set($db, $t, '2026-12-01', 40, 40, 20, 45);
    $h = ScoreSettings::history($db, $t);
    check(ScoreSettings::at($h, '2026-11-30') === ScoreSettings::DEFAULTS, 'a change does not reach the days before it');
    check(ScoreSettings::at($h, '2026-12-01') === ['attendance_weight' => 40, 'productive_weight' => 40, 'punctuality_weight' => 20, 'late_limit_minutes' => 45], 'and rules from its date');
    ScoreSettings::set($db, $t, '2026-12-01', 30, 50, 20, 50);
    check(count(ScoreSettings::history($db, $t)) === 1 && ScoreSettings::at(ScoreSettings::history($db, $t), '2026-12-05')['late_limit_minutes'] === 50, 'the same date is replaced, not duplicated');
    foreach ([[50, 50, 10, 60, '2026-12-02'], [30, 50, 20, 0, '2026-12-02'], [30, 50, 20, 60, '2026-13-40']] as [$a, $p, $q, $l, $from]) {
        try { ScoreSettings::set($db, $t, $from, $a, $p, $q, $l); check(false, 'invalid settings are refused'); }
        catch (ApiError $e) { check($e->detail === 'invalid_score_settings', "settings $a/$p/$q/$l from $from are refused"); }
    }
    $tid = Util::id($t);
    [$rc, $out] = scoreCli(['set', "--tenant=$tid", '--from=2026-12-10', '--attendance=20', '--productive=60', '--punctuality=20', '--limit=60']);
    check($rc === 0, 'the server command saves settings ' . $out);
    [$rc, $out] = scoreCli(['show', "--tenant=$tid"]);
    check($rc === 0 && str_contains($out, '2026-12-10'), 'and shows them ' . $out);
    [$rc] = scoreCli(['set', "--tenant=$tid", '--from=2026-12-11', '--attendance=20', '--productive=60', '--punctuality=30', '--limit=60']);
    check($rc === 1, 'a bad sum fails in the command too');
    echo 'PASS score settings (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
