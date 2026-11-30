<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Pesos del puntaje y limite de la puntualidad (decision de Koichi 2026-11-30): cada cambio rige desde una fecha
 * (score_settings, 0081) y los dias anteriores conservan los suyos. Sin filas, los de por defecto. La tolerancia NO esta
 * aqui: es el margen de la empresa (punctuality_margins, ScheduleSettings), el mismo del reporte de presencia.
 */
final class ScoreSettings
{
    public const DEFAULTS = ['attendance_weight' => 30, 'productive_weight' => 50, 'punctuality_weight' => 20, 'late_limit_minutes' => 60];

    /** @return list<array> filas de la empresa, de la fecha mas vieja a la mas nueva */
    public static function history(Database $db, string $tenant): array
    {
        return $db->run('SELECT from_day,attendance_weight,productive_weight,punctuality_weight,late_limit_minutes FROM score_settings WHERE tenant_id=? ORDER BY from_day', [$tenant])->fetchAll();
    }

    /** Los vigentes el dia $day (AAAA-MM-DD): la ultima fila con from_day <= $day, o los de por defecto. */
    public static function at(array $history, string $day): array
    {
        $out = self::DEFAULTS;
        foreach ($history as $row) {
            if ($row['from_day'] > $day) { break; }
            foreach (array_keys(self::DEFAULTS) as $field) { $out[$field] = (int) $row[$field]; }
        }
        return $out;
    }

    /** Guarda los de una fecha (reemplaza los de esa misma fecha). Pesos de 0 o mas que suman 100; limite mayor que 0. */
    public static function set(Database $db, string $tenant, string $from, int $attendance, int $productive, int $punctuality, int $limit): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        if ($date === false || $date->format('Y-m-d') !== $from || min($attendance, $productive, $punctuality) < 0 || $attendance + $productive + $punctuality !== 100 || $limit < 1) {
            throw new ApiError(422, 'validation_failed', [], 'invalid_score_settings');
        }
        $db->transaction(function () use ($db, $tenant, $from, $attendance, $productive, $punctuality, $limit): void {
            $db->run('DELETE FROM score_settings WHERE tenant_id=? AND from_day=?', [$tenant, $from]);
            $db->run('INSERT INTO score_settings (tenant_id,from_day,attendance_weight,productive_weight,punctuality_weight,late_limit_minutes,created_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6))',
                [$tenant, $from, $attendance, $productive, $punctuality, $limit]);
        });
    }
}
