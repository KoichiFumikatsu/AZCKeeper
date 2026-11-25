<?php
declare(strict_types=1);
// Estado de los modulos del motor. Cron: 7-59/10 * * * * (minutos 7, 17, 27...), fuera del calculo de productividad.
// ACCESS_LOG (opcional): registro de accesos del que se cuentan las respuestas a los equipos.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{AccessLogTail,Config,CronRun,Database,EngineHealthWorker,Util};
$db = null;
try {
    $db = new Database(); CronRun::start($db, 'health'); $path = Config::get('ACCESS_LOG');
    $result = (new EngineHealthWorker($db, $path === '' ? null : new AccessLogTail($path, EngineHealthWorker::LOG_BYTES)))->run();
    isset($result['skipped']) ? CronRun::skipped($db, 'health') : CronRun::ok($db, 'health');
    echo Util::json($result) . PHP_EOL;
} catch (Throwable $e) {
    try { CronRun::fail($db ?? new Database(), 'health', $e); } catch (Throwable) {}
    fwrite(STDERR, 'health_failed: ' . get_class($e) . ': ' . CronRun::clean($e->getMessage()) . PHP_EOL); exit(1);
}
