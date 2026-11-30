<?php
declare(strict_types=1);
// Ajustes del puntaje del Portal (decision de Koichi 2026-11-30). Los cambia Koichi en el servidor como el usuario keeper:
//   php config/score-settings.php show --tenant=<uuid>
//   php config/score-settings.php set --tenant=<uuid> --from=AAAA-MM-DD --attendance=30 --productive=50 --punctuality=20 --limit=60
// Cada cambio rige desde --from; los dias anteriores conservan sus ajustes. La tolerancia es el margen de puntualidad de la empresa.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{ApiError,Database,ScoreSettings,Util,Validator};
$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (!preg_match('/^--(tenant|from|attendance|productive|punctuality|limit)=(.*)$/sD', $a, $m)) { fwrite(STDERR, "argumento desconocido: $a\n"); exit(2); }
    $args[$m[1]] = $m[2];
}
try {
    (new Validator())->check(['type' => 'string', 'format' => 'uuid'], $args['tenant'] ?? '');
    $tenant = Util::bin(strtolower($args['tenant'])); $db = new Database();
    switch ($argv[1] ?? '') {
        case 'show':
            echo Util::json(['defaults' => ScoreSettings::DEFAULTS, 'history' => ScoreSettings::history($db, $tenant)]) . "\n"; exit(0);
        case 'set':
            foreach (['from', 'attendance', 'productive', 'punctuality', 'limit'] as $k) {
                if (!isset($args[$k]) || ($k !== 'from' && !ctype_digit($args[$k]))) { fwrite(STDERR, "falta o no es un numero: --$k\n"); exit(2); }
            }
            ScoreSettings::set($db, $tenant, $args['from'], (int) $args['attendance'], (int) $args['productive'], (int) $args['punctuality'], (int) $args['limit']);
            echo "guardado desde {$args['from']}\n"; exit(0);
        default:
            fwrite(STDERR, "uso: show|set --tenant=<uuid> [--from=AAAA-MM-DD --attendance=N --productive=N --punctuality=N --limit=N]\n"); exit(2);
    }
} catch (ApiError $e) { fwrite(STDERR, 'score_settings_invalid: ' . ($e->detail ?? $e->errorCode) . "\n"); exit(1); }
catch (Throwable $e) { fwrite(STDERR, 'score_settings_failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n"); exit(1); }
