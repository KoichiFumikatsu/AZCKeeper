<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Uso por aplicacion por fecha, persona y clave (app_usage_daily, 0074) para la clasificacion: GET /app-classification suma
 * 30 dias de esta tabla en vez de recorrer episodes (17 s para un cliente de ~300 personas, 2026-11-17). Mismos numeros que
 * la consulta anterior: misma clave, misma fecha (episodes.event_date, UTC) y todas las apps, tambien las de sistema.
 *
 * El calculo de productividad trabaja por dia LOCAL (rollup_days) y un dia local cae en tres fechas UTC posibles (zonas de
 * -12 a +14 h): recalcular el dia D reescribe completas las fechas D-1, D y D+1. Un episodio, aunque llegue tarde, marca su
 * dia local de inicio y el recalculo de ese dia reescribe su fecha UTC (con una sola fecha por dia local, el uso de la noche
 * en America, que ya es la fecha UTC siguiente, se perdia si nadie trabajaba al dia siguiente).
 * Dos recalculos vecinos comparten fechas. La fila de cada fecha en app_usage_days se toma en exclusivo (fechas en orden
 * ascendente, antes de app_usage_daily) y guarda data_through: el instante desde el cual los datos escritos ya incluian todo
 * lo confirmado. Una escritura con datos de antes no pisa la fecha: lo que llego despues dejo su dia local pendiente y ese
 * recalculo, con datos mas nuevos, la escribe.
 */
final class AppUsage
{
    /** Paso sin transaccion ni bloqueos (lectura consistente): suma por fecha, persona y clave en una tabla temporal. */
    public static function collect(Database $db, string $tenant, string $from, string $to, string $table): void
    {
        $db->run("DROP TEMPORARY TABLE IF EXISTS $table");
        $db->run("CREATE TEMPORARY TABLE $table ENGINE=InnoDB AS
            SELECT e.event_date day,e.user_id,IF(e.site IS NULL,e.process_name,CONCAT('site:',e.site)) app_key,SUM(e.active_seconds) active_seconds
            FROM episodes e FORCE INDEX (episode_rollup_day) WHERE e.tenant_id=? AND e.event_date BETWEEN ? AND ?
            GROUP BY e.event_date,e.user_id,app_key", [$tenant, $from, $to]);
    }

    /**
     * Dentro de la transaccion del llamador, con la fila de tenants ya tomada en compartido y antes de otras tablas: reemplaza
     * las fechas $from..$to con la tabla temporal, salvo las que ya tienen datos mas nuevos que $through.
     * @return array{days: list<string>, rows: int} fechas escritas y filas insertadas
     */
    public static function write(Database $db, string $tenant, string $from, string $to, string $through, string $table): array
    {
        $days = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) { $days[] = $d->format('Y-m-d'); }
        // Una sentencia, fechas en orden ascendente: dos recalculos toman sus fechas comunes en el mismo orden (sin ciclo).
        $db->run('INSERT INTO app_usage_days (tenant_id,day,data_through) VALUES ' . implode(',', array_fill(0, count($days), '(?,?,?)'))
            . ' ON DUPLICATE KEY UPDATE data_through=GREATEST(data_through,VALUES(data_through))', array_merge(...array_map(fn (string $d): array => [$tenant, $d, $through], $days)));
        $fresh = array_column($db->run('SELECT day FROM app_usage_days WHERE tenant_id=? AND day BETWEEN ? AND ? AND data_through=? ORDER BY day', [$tenant, $from, $to, $through])->fetchAll(), 'day');
        if ($fresh === []) { return ['days' => [], 'rows' => 0]; }
        $in = implode(',', array_fill(0, count($fresh), '?'));
        $db->run("DELETE FROM app_usage_daily WHERE tenant_id=? AND day IN ($in)", [$tenant, ...$fresh]);
        $rows = $db->run("INSERT INTO app_usage_daily (tenant_id,day,user_id,app_key,active_seconds) SELECT ?,day,user_id,app_key,active_seconds FROM $table WHERE day IN ($in)", [$tenant, ...$fresh])->rowCount();
        return ['days' => $fresh, 'rows' => $rows];
    }
}
