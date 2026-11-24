<?php
declare(strict_types=1);
/**
 * Llena el uso por app de la clasificacion (app_usage_daily, 0074) con los episodios de los ultimos 31 dias de cada cliente.
 * Se corre una vez, justo despues de desplegar 0074 y el codigo que la usa; desde ahi la mantiene el calculo de productividad.
 *
 * Desde backend-v4/, con las mismas credenciales que migrations/run.php (KEEPER_DB_DSN, KEEPER_DB_USER y
 * KEEPER_DB_PASSWORD_FILE o KEEPER_DB_PASSWORD; si no estan en el entorno, las del .env del backend):
 *   php tools/backfill-app-usage.php                   todos los clientes
 *   php tools/backfill-app-usage.php --tenant=<uuid>   un cliente
 *
 * Una fecha de un cliente por vez: la suma en una tabla temporal (lectura consistente, sin bloqueos) y la reemplaza en una
 * transaccion corta con el orden de bloqueos del calculo (tenants en compartido, app_usage_days, app_usage_daily). Si el
 * calculo ya escribio esa fecha con datos mas nuevos, la deja como esta. Repetible y reanudable: cada fecha queda confirmada
 * al terminarla y volver a correrlo reescribe lo mismo. Se puede correr con el calculo de productividad andando.
 * Solo escribe app_usage_daily, page_usage_daily y app_usage_days: no toca episodes, episode_daily, day_summary, focus_daily ni los dias
 * importados de K3 (k3-import-*).
 * Fechas (event_date, UTC): desde UTC_DATE()-30, la primera que suma la clasificacion, hasta hoy o la ultima con episodios.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/config/bootstrap.php';
use Keeper\{AppUsage, CronRun, Database, Util, Validator};

try {
    $tenant = getopt('', ['tenant:'])['tenant'] ?? null;
    if ($tenant !== null) { (new Validator())->check(['type' => 'string', 'format' => 'uuid'], $tenant); }
    $db = new Database();
    $tenants = array_column($db->run('SELECT tenant_id FROM tenants WHERE deleted_at IS NULL' . ($tenant === null ? '' : ' AND tenant_id=?') . ' ORDER BY tenant_id',
        $tenant === null ? [] : [Util::bin($tenant)])->fetchAll(), 'tenant_id');
    if ($tenant !== null && $tenants === []) { throw new InvalidArgumentException('Unknown tenant'); }
    $start = microtime(true); $total = ['days' => 0, 'rows' => 0, 'kept' => 0];
    echo 'app_usage_daily: ' . count($tenants) . " clientes\n";
    foreach ($tenants as $n => $t) {
        $range = $db->one('SELECT UTC_DATE()-INTERVAL 30 DAY f,GREATEST(UTC_DATE(),COALESCE((SELECT MAX(event_date) FROM episodes WHERE tenant_id=?),UTC_DATE())) t', [$t]);
        for ($d = $range['f']; $d <= $range['t']; $d = (new DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
            $began = microtime(true);
            // Antes de leer: todo lo confirmado hasta este instante entra en la suma (AppUsage::write compara contra esto).
            $through = $db->one('SELECT UTC_TIMESTAMP(6) t')['t'];
            AppUsage::collect($db, $t, $d, $d, 'app_usage_backfill');
            $written = $db->transaction(function () use ($db, $t, $d, $through): array {
                $db->run('SELECT tenant_id FROM tenants WHERE tenant_id=? LOCK IN SHARE MODE', [$t]);
                return AppUsage::write($db, $t, $d, $d, $through, 'app_usage_backfill');
            });
            $total['days']++; $total['rows'] += $written['rows']; $total['kept'] += $written['days'] === [] ? 1 : 0;
            printf("[%d/%d] %s %s: %s (%d ms)\n", $n + 1, count($tenants), Util::id($t), $d,
                $written['days'] === [] ? 'sin cambios, el calculo ya la escribio con datos mas nuevos' : $written['rows'] . ' filas', (int) round(1000 * (microtime(true) - $began)));
        }
    }
    foreach (['app_usage_backfill', 'app_usage_backfill_pages'] as $x) { $db->run("DROP TEMPORARY TABLE IF EXISTS $x"); }
    printf("listo: %d clientes, %d fechas, %d filas, %d fechas ya al dia por el calculo, %.1f s\n", count($tenants), $total['days'], $total['rows'], $total['kept'], microtime(true) - $start);
} catch (Throwable $e) {
    fwrite(STDERR, 'backfill_failed: ' . get_class($e) . ': ' . CronRun::clean($e->getMessage()) . PHP_EOL);
    exit(1);
}
