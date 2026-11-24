<?php
declare(strict_types=1);

/**
 * Copia mensual de los nombres de pagina sin reconocer (page_usage_daily, 0075) antes de que la retencion los borre
 * (decision del dueno 2026-11-24: 90 dias y copia cada mes). Una linea JSON por fila, comprimida, solo legible por la cuenta.
 * Puede traer nombres de clientes: la carpeta no debe ser publica. No borra datos ni toca otras tablas; repetirla reemplaza
 * el archivo del mismo mes. Las copias viven 6 meses: al terminar bien borra las de meses anteriores, solo las suyas.
 *
 * Uso (cuenta keeper): php tools/backup-pages.php <carpeta> [AAAA-MM]   (sin mes: el anterior, UTC)
 */
require dirname(__DIR__) . '/config/bootstrap.php';

[$dir, $month] = [$argv[1] ?? '', $argv[2] ?? gmdate('Y-m', strtotime('first day of last month'))];
if ($dir === '' || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) { fwrite(STDERR, "Uso: backup-pages.php <carpeta> [AAAA-MM]\n"); exit(2); }
if (!is_dir($dir) && !mkdir($dir, 0700, true)) { fwrite(STDERR, "No se pudo crear la carpeta\n"); exit(1); }
$db = new Keeper\Database();
$file = rtrim($dir, '/\\') . "/paginas-$month.jsonl.gz"; $part = $file . '.part'; $rows = 0;
$gz = gzopen($part, 'wb6');
if ($gz === false) { fwrite(STDERR, "No se pudo escribir la copia\n"); exit(1); }
chmod($part, 0600);
$from = new DateTimeImmutable("$month-01"); $to = $from->modify('first day of next month');
// Por fecha: la llave primaria empieza por cliente y fecha, y un dia cabe en memoria.
foreach ($db->run('SELECT tenant_id FROM tenants WHERE deleted_at IS NULL ORDER BY tenant_id')->fetchAll() as $t) {
    for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
        foreach ($db->run('SELECT * FROM page_usage_daily WHERE tenant_id=? AND day=? ORDER BY user_id,page', [$t['tenant_id'], $d->format('Y-m-d')])->fetchAll() as $r) {
            $line = Keeper\Util::json(['tenant_id' => Keeper\Util::id($r['tenant_id']), 'day' => $r['day'], 'user_id' => Keeper\Util::id($r['user_id']), 'page' => $r['page'], 'active_seconds' => (int) $r['active_seconds']]) . "\n";
            if (gzwrite($gz, $line) !== strlen($line)) { gzclose($gz); unlink($part); fwrite(STDERR, "Copia incompleta\n"); exit(1); }
            $rows++;
        }
    }
}
gzclose($gz);
if (!rename($part, $file)) { fwrite(STDERR, "No se pudo guardar la copia\n"); exit(1); }
$oldest = (new DateTimeImmutable(gmdate('Y-m-01')))->modify('-6 month')->format('Y-m'); $deleted = 0;
foreach (scandir($dir) as $name) {
    if (preg_match('/^paginas-(\d{4}-\d{2})\.jsonl\.gz$/D', $name, $m) && $m[1] < $oldest) {
        if (!unlink("$dir/$name")) { fwrite(STDERR, "No se pudo borrar la copia vencida $name\n"); exit(1); }
        $deleted++;
    }
}
echo json_encode(['month' => $month, 'rows' => $rows, 'file' => basename($file), 'bytes' => is_file($file) ? filesize($file) : 0, 'deleted' => $deleted]), "\n";
