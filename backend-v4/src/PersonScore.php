<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Puntaje de 0 a 100 de una persona por la llave del Portal (pedido del Portal y decisiones de Koichi 2026-11-30,
 * docs/superpowers/specs/2026-11-30-puntaje-portal-design.md). Se calcula en cada pedido sobre las filas de los reportes
 * (ActivityReports::readRows): la misma jornada, la misma llegada (equipo o puerta) y el mismo margen de puntualidad que
 * el reporte de presencia. Nada de ventanas, apps ni horas sueltas de llegada o salida sale de aqui.
 */
final class PersonScore
{
    public const MAX_DAYS = 62;
    /** Tabla del area: minimo 7 dias (decision de Koichi 2026-11-30): con menos se deduce la llegada o una ausencia de un companero. */
    public const AREA_MIN_DAYS = 7;

    public function __construct(private Database $db, private array $c) {}

    /** GET /score: el puntaje de la persona que pide. */
    public function mine(): array
    {
        $s = $this->subject(); [$from, $to] = self::period();
        $rows = $this->rows($from, $to, [$s->id], $s);
        return AdminApi::response(['period' => ['from' => $from, 'to' => $to]]
            + self::compute($rows, ScoreSettings::history($this->db, $this->c['tenant_id']), $this->weightsDay($to))
            + ['data_through' => self::dataThrough($rows), 'key' => self::key($this->c['tenant_id'], $s->id)]);
    }

    /**
     * Clave opaca de una persona para el Portal (decision de Koichi 2026-11-30): le permite guardar una sola copia de la tabla
     * del area y reconocer la fila de quien la abre. HMAC con la llave de Keeper: estable, no se puede revertir al id y no
     * sirve en ninguna ruta. Cambia si cambia la llave de Keeper.
     */
    private static function key(string $tenant, string $user): string
    {
        return substr(hash_hmac('sha256', 'keeper:score-key:v1:' . $tenant . $user, Config::key()), 0, 32);
    }

    /** GET /score/area: nombre y total de las personas activas del area de quien pide, en toda la empresa (todas las firmas). */
    public function area(): array
    {
        $s = $this->subject(); [$from, $to] = self::period(); $t = $this->c['tenant_id'];
        if ((new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days < self::AREA_MIN_DAYS) { throw new ApiError(422, 'validation_failed', [], 'area_period_too_short'); }
        $period = ['from' => $from, 'to' => $to];
        $area = $this->db->one('SELECT u.area_id,o.placeholder FROM users u JOIN org_units o ON o.tenant_id=u.tenant_id AND o.id=u.area_id WHERE u.tenant_id=? AND u.id=?', [$t, $s->id]);
        if (!$area || $area['placeholder']) { return AdminApi::response(['period' => $period, 'data' => []]); }
        $people = $this->db->run("SELECT id,display_name FROM users WHERE tenant_id=? AND area_id=? AND status='active' ORDER BY id", [$t, $area['area_id']])->fetchAll();
        $ids = array_column($people, 'id');
        $byPerson = [];
        foreach ($this->rows($from, $to, $ids, $s->withPeople($ids)) as $r) { $byPerson[$r['user_id']][] = $r; }
        $history = ScoreSettings::history($this->db, $t); $day = $this->weightsDay($to);
        $data = array_map(function (array $p) use ($byPerson, $history, $day, $s, $t): array {
            $score = self::compute($byPerson[$p['id']] ?? [], $history, $day);
            return ['name' => $p['display_name'], 'total' => $score['total'], 'scaled' => $score['scaled'], 'self' => $p['id'] === $s->id, 'key' => self::key($t, $p['id'])];
        }, $people);
        // Mayor total primero, los vacios al final, empate por nombre.
        usort($data, static fn (array $a, array $b): int => [$a['total'] === null, -($a['total'] ?? 0), $a['name']] <=> [$b['total'] === null, -($b['total'] ?? 0), $b['name']]);
        return AdminApi::response(['period' => $period, 'data' => $data]);
    }

    /** from incluido y to excluido (como todos los reportes), de 1 a 62 dias. El contrato ya valido que son fechas. */
    public static function period(): array
    {
        $from = $_GET['from']; $to = $_GET['to'];
        if ($from >= $to || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > self::MAX_DAYS) {
            throw new ApiError(422, 'validation_failed', [], 'invalid_period');
        }
        return [$from, $to];
    }

    /** Persona que pide: solo con la llave a nombre de una persona; el panel y la sesion del Portal no tienen estas rutas. */
    private function subject(): PortalSubject
    {
        $s = $this->c['portal_subject'] ?? null;
        if (!$s instanceof PortalSubject || $s->kind !== 'person') { throw new ApiError(404, 'resource_not_found'); }
        return $s;
    }

    /** Filas de los reportes de $people, leidas con el alcance de $subject. */
    private function rows(string $from, string $to, array $people, PortalSubject $subject): array
    {
        if ($people === []) { return []; }
        $c = ['portal_subject' => $subject] + $this->c;
        return (new ActivityReports($this->db, $c, new AdminAccess($this->db, $c, 'reportes.ver')))->readRows($from, $to, ['user_ids' => $people]);
    }

    /** Dia de los pesos: el ultimo del periodo, o hoy si el periodo sigue abierto. */
    private function weightsDay(string $to): string
    {
        $last = (new \DateTimeImmutable($to))->modify('-1 day')->format('Y-m-d');
        return min($last, (new \DateTimeImmutable('now', new \DateTimeZone($this->c['timezone'])))->format('Y-m-d'));
    }

    /** Hasta donde llegan los datos (el mas reciente de las filas). */
    private static function dataThrough(array $rows): ?string
    {
        $max = null;
        foreach ($rows as $r) { if ($r['data_through'] !== null && ($max === null || $r['data_through'] > $max)) { $max = $r['data_through']; } }
        return $max === null ? null : Util::time($max);
    }

    /** Valor de puntualidad de un dia, de 0 a 1: completo hasta el margen, 0 desde el limite, en linea recta en medio. */
    public static function punctuality(int $lateSeconds, int $marginMinutes, int $limitMinutes): float
    {
        $late = $lateSeconds / 60;
        if ($late <= $marginMinutes) { return 1.0; }
        if ($late >= $limitMinutes || $limitMinutes <= $marginMinutes) { return 0.0; }
        return ($limitMinutes - $late) / ($limitMinutes - $marginMinutes);
    }

    /**
     * Puntaje de un periodo con las filas de readRows de UNA persona (una por dia).
     * @param list<array> $history ScoreSettings::history; $weightsDay dia de los pesos (el ultimo del periodo o hoy)
     */
    public static function compute(array $rows, array $history, string $weightsDay): array
    {
        $w = ScoreSettings::at($history, $weightsDay);
        $counted = 0; $attended = 0; $j = 0; $p = 0; $timed = 0; $punctual = 0.0;
        foreach ($rows as $r) {
            // Festivo, ausencia de jornada completa, dia sin franja o futuro: jornada 0, el dia no cuenta.
            if ((int) $r['workday_seconds'] <= 0) { continue; }
            $counted++;
            // Solo puerta: asistio con el equipo apagado (la llegada de los reportes ya incluye la puerta).
            $doorOnly = !$r['measured'] && $r['first_activity'] !== null;
            // Tiempo productivo (decision de Koichi 2026-11-30): con datos del equipo, su jornada y su tiempo productivo; sin equipo
            // ni puerta (no asistio), su jornada con 0 (P de un dia sin datos es 0, ProductivityFormula::day); solo puerta, fuera.
            // Por eso no coincide con el % del panel, que deja fuera todos los dias sin datos (decision 2026-11-24).
            if (!$doorOnly) { $j += (int) $r['workday_seconds']; $p += (int) $r['workday_productive_seconds']; }
            if (!$r['measured'] && !$doorOnly) { continue; }
            $attended++;
            // Sin hora de llegada no hay puntualidad que medir: asistio, pero no entra en el promedio.
            if ($r['late_seconds'] === null) { continue; }
            $timed++;
            $punctual += self::punctuality((int) $r['late_seconds'], max(0, (int) $r['margin_minutes']), ScoreSettings::at($history, (string) $r['day'])['late_limit_minutes']);
        }
        // Sin jornada esperada (todos los dias que cuentan fueron solo con puerta): tiempo productivo vacio, no 0.
        $raw = $counted === 0 ? [null, null, null] : [$w['attendance_weight'] * $attended / $counted,
            $j > 0 ? $w['productive_weight'] * min(1, $p / $j) : null, $w['punctuality_weight'] * ($timed > 0 ? $punctual / $timed : 0)];
        $points = array_map(static fn (int|float|null $x): ?float => $x === null ? null : round($x, 1), $raw);
        // Total (decision de Koichi 2026-11-30): suma de las tres partes. Sin tiempo productivo se escala a 100 con los pesos de
        // asistencia y puntualidad vigentes y se marca scaled; si esos dos pesos son 0 no hay con que escalar: vacio.
        $total = null; $scaled = false;
        if ($counted > 0 && $raw[1] !== null) { $total = round($raw[0] + $raw[1] + $raw[2], 1); }
        elseif ($counted > 0 && $w['attendance_weight'] + $w['punctuality_weight'] > 0) {
            $total = round(($raw[0] + $raw[2]) / ($w['attendance_weight'] + $w['punctuality_weight']) * 100, 1); $scaled = true;
        }
        $last = $rows === [] ? null : $rows[array_key_last($rows)];
        return ['days' => ['counted' => $counted, 'attended' => $attended],
            'total' => $total, 'scaled' => $scaled,
            'attendance' => ['achieved' => $attended, 'expected' => $counted, 'points' => $points[0], 'max' => $w['attendance_weight']],
            'productive' => ['achieved_seconds' => $p, 'expected_seconds' => $j, 'points' => $points[1], 'max' => $w['productive_weight']],
            'punctuality' => ['achieved' => round($punctual, 2), 'expected' => $timed, 'points' => $points[2], 'max' => $w['punctuality_weight']],
            'settings' => ['margin_minutes' => $last === null ? null : max(0, (int) $last['margin_minutes']), 'limit_minutes' => $w['late_limit_minutes']]];
    }
}
