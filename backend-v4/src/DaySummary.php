<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Resumen del dia de una persona (GET /users/{id}/day-summary; contrato acordado con el Portal el 2026-11-17). Pedido del
 * dueno: «bloques de tiempo» en vez del minuto a minuto, con el nombre de la ventana, y un vistazo a la llegada, el
 * tiempo inactivo, el almuerzo y la salida. No calcula de otra manera nada que Keeper ya calcula:
 * - jornada (working_day, non_working_reason), totales, llegada y salida: ActivityReports::readRows y ::day, las mismas
 *   filas que /users/{id}/activity y /reports/presence para ese dia (con el ajuste de festivos y ausencias);
 * - dia local, zona y franja: el calendario del horario efectivo de la asignacion (ActivityCalendar);
 * - bloques: los episodios de la linea de tiempo, sin las ventanas de sistema (pantalla de bloqueo, Keeper), como el uso
 *   por aplicacion (/reports/apps); titulos solo con la regla de siempre (PanelActivity::titles).
 * computer_on no sale: Keeper no guarda un evento real de encendido ni de inicio de sesion de Windows. Presence envia
 * first_login/late_login, pero es el primer arranque de captura del dia (con el equipo encendido de un dia para otro
 * marca la medianoche), no el encendido; el contrato pide omitirlo antes que aproximarlo.
 */
final class DaySummary
{
    /** Hueco sin actividad desde el que se corta el bloque y el rato es «away» (regla nueva del contrato 2026-11-17; cambiar aqui). */
    public const AWAY_GAP_SECONDS = 600;
    /** Aplicaciones por bloque, las de mas tiempo en uso (regla nueva del contrato 2026-11-17; cambiar aqui). */
    public const APPS_PER_BLOCK = 3;

    public function __construct(private Database $db, private array $c, private AdminAccess $access) {}

    public function read(string $user): array
    {
        $this->access->user($user);
        $tenant = $this->c['tenant_id']; $day = $_GET['day'];
        $next = (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $reports = new ActivityReports($this->db, $this->c, $this->access);
        $row = $reports->readRows($day, $next, ['user_ids' => [$user]])[0] ?? null;
        $activity = $row === null ? null : $reports->day($row, false);
        $presence = $row === null ? null : $reports->day($row, true);
        $calendar = $this->calendar($user, $day, $next);
        $zone = new \DateTimeZone($calendar['timezone'] ?? $this->c['timezone']);
        $from = self::micro($calendar['starts_at'] ?? (new \DateTimeImmutable($day, $zone))->format('c'));
        $to = self::micro($calendar['ends_at'] ?? (new \DateTimeImmutable($next, $zone))->format('c'));
        $working = $activity !== null && $activity['expected_seconds'] > 0;

        // Franja del dia en hora local: la del horario aunque sea festivo o ausencia («la que tendria»); null sin franja.
        $schedule = null;
        if ($calendar !== null && (int) $calendar['expected_seconds'] > 0) {
            $local = static fn (int $at) => (new \DateTimeImmutable('@' . intdiv($at, 1000000)))->setTimezone($zone)->format('H:i');
            $start = self::micro($calendar['work_start']);
            $schedule = ['start_local' => $local($start), 'end_local' => $local($start + (int) $calendar['expected_seconds'] * 1000000),
                'lunch_start_local' => $calendar['lunch_start'] === null ? null : $local(self::micro($calendar['lunch_start'])),
                'lunch_end_local' => $calendar['lunch_end'] === null ? null : $local(self::micro($calendar['lunch_end']))];
        }
        $totals = ['active_seconds' => $activity['active_seconds'] ?? 0, 'idle_seconds' => $activity['idle_seconds'] ?? 0, 'locked_seconds' => $activity['locked_seconds'] ?? null];
        foreach (['work_hours_active_seconds', 'lunch_active_seconds', 'after_hours_active_seconds'] as $field) { $totals[$field] = $activity[$field] ?? null; }

        // Cortes del horario (inicio, almuerzo, fin) de los reportes: work_periods y lunch de readRows. En un dia no laborable
        // no hay cortes: todo es fuera del horario, como el reparto de los totales en festivos y ausencias.
        $work = []; $lunch = null; $cuts = [];
        if ($working) {
            foreach ($row['work_periods'] as $p) { $work[] = [self::micro($p['start_at']), self::micro($p['end_at'])]; }
            if ($row['lunch'] !== null) { $lunch = [self::micro($row['lunch']['start_at']), self::micro($row['lunch']['end_at'])]; }
            foreach ([...$work, ...($lunch === null ? [] : [$lunch])] as [$a, $b]) { $cuts[] = $a; $cuts[] = $b; }
            sort($cuts);
        }
        $period = static function (int $at) use ($work, $lunch): string {
            foreach ($work as [$a, $b]) {
                // Como el agente: el almuerzo solo cuenta dentro de la franja.
                if ($at >= $a && $at < $b) { return $lunch !== null && $at >= $lunch[0] && $at < $lunch[1] ? 'lunch' : 'work_hours'; }
            }
            return 'after_hours';
        };

        $lunchOut = null;
        if ($lunch !== null) {
            // Solo la parte de la franja que ya paso (como la jornada esperada): hoy a las 12:30 el almuerzo lleva 30 min.
            $elapsed = intdiv(max(0, min(self::micro(gmdate('c')), $lunch[1]) - $lunch[0]), 1000000);
            $active = $totals['lunch_active_seconds'];
            $lunchOut = ['scheduled_start' => self::iso($lunch[0]), 'scheduled_end' => self::iso($lunch[1]),
                'away_seconds' => $active === null ? null : max(0, $elapsed - $active), 'active_seconds' => $active];
        }

        $first = $presence['first_activity'] ?? null; $last = $presence['last_activity'] ?? null;
        $arrival = $presence['arrival_source'] ?? null; $departure = $row['departure_source'] ?? null;
        $moments = ['arrival' => $first === null ? null : ['at' => $first, 'source' => $arrival],
            'first_activity' => $arrival === 'computer' ? $first : null, 'last_activity' => $departure === 'computer' ? $last : null,
            'departure' => $last === null ? null : ['at' => $last, 'source' => $departure]];

        return AdminApi::response(['user_id' => Util::id($user), 'day' => $day, 'timezone' => $zone->getName(), 'working_day' => $working,
            'non_working_reason' => $activity === null ? 'no_schedule' : $activity['non_working_reason'], 'schedule' => $schedule, 'moments' => $moments,
            'lunch' => $lunchOut, 'totals' => $totals, 'blocks' => $this->blocks($user, $from, $to, $cuts, $period)]);
    }

    /** Calendario del dia del horario efectivo de la ultima asignacion que toca el dia (la misma union que readRows). */
    private function calendar(string $user, string $day, string $next): ?array
    {
        ActivityCalendar::create($this->db, $this->c['tenant_id'], $day, $next);
        try {
            return $this->db->one('SELECT c.timezone,c.starts_at,c.ends_at,c.work_start,c.expected_seconds,c.lunch_start,c.lunch_end FROM user_assignments a
                JOIN activity_calendar c ON c.schedule_id=COALESCE(a.schedule_id,(SELECT default_schedule_id FROM tenants WHERE tenant_id=a.tenant_id)) AND a.starts_at<c.ends_at AND (a.ends_at IS NULL OR a.ends_at>c.starts_at)
                WHERE a.tenant_id=? AND a.user_id=? ORDER BY a.starts_at DESC LIMIT 1', [$this->c['tenant_id'], $user]);
        } finally { $this->db->run('DROP TEMPORARY TABLE IF EXISTS activity_calendar'); }
    }

    /**
     * Bloques del dia [$from, $to) (microsegundos): un bloque de actividad une los episodios con tiempo en uso mientras el
     * hueco entre uno y otro sea menor que AWAY_GAP_SECONDS; un hueco de AWAY_GAP_SECONDS o mas es un bloque away. Un
     * episodio solo inactivo (el agente lo marca tras 10 min sin teclado ni raton) no alarga el bloque: es tiempo sin
     * actividad. Cada bloque se corta en los limites del horario ($cuts) y lleva su periodo. Los segundos de un episodio
     * que cae en parte en un bloque se reparten en proporcion, como al recortar los episodios al dia (ActivityReports::apps).
     */
    private function blocks(string $user, int $from, int $to, array $cuts, callable $period): array
    {
        $titles = (new PanelActivity($this->db, $this->c, $this->access))->titles($user);
        $sql = static fn (int $at) => gmdate('Y-m-d H:i:s', intdiv($at, 1000000)) . sprintf('.%06d', $at % 1000000);
        // Como la linea de tiempo (episode_member_time y retencion del crudo). Un episodio dura como mucho 24 h (CHECK de
        // episodes), asi que empieza despues de $from - 24 h: el rango del indice queda acotado a un dia y poco.
        $rows = $this->db->run("SELECT e.process_name,e.started_at,e.ended_at,e.active_seconds,e.idle_seconds" . ($titles ? ",NULLIF(e.window_title,'') title" : '') . "
            FROM episodes e JOIN retention_settings r ON r.tenant_id=e.tenant_id
            WHERE e.tenant_id=? AND e.user_id=? AND e.started_at>=? AND e.started_at<? AND e.ended_at>?
              AND e.event_date BETWEEN DATE(?)-INTERVAL 1 DAY AND DATE(?) AND e.event_date>=UTC_DATE()-INTERVAL r.raw_days DAY
              AND NOT EXISTS (SELECT 1 FROM app_classification k WHERE k.tenant_id=? AND k.process_name=e.process_name AND k.category='system')
            ORDER BY e.started_at,e.device_id,e.event_id",
            [$this->c['tenant_id'], $user, $sql($from - 86400000000), $sql($to), $sql($from), $sql($from), $sql($to), Util::bin(AdminAuth::PLATFORM)])->fetchAll();
        $episodes = []; $spans = [];
        foreach ($rows as $r) {
            $e = ['s' => self::micro($r['started_at']), 'e' => self::micro($r['ended_at']), 'active' => (int) $r['active_seconds'], 'idle' => (int) $r['idle_seconds'],
                'process' => $r['process_name'], 'title' => $titles ? $r['title'] : null];
            $a = max($e['s'], $from); $b = min($e['e'], $to);
            if (self::part($e, 'active', $a, $b) > 0) { $spans[] = [$a, $b]; }
            $episodes[] = $e;
        }
        usort($spans, static fn ($x, $y) => $x[0] <=> $y[0] ?: $x[1] <=> $y[1]);
        $activity = [];
        foreach ($spans as [$a, $b]) {
            $n = count($activity) - 1;
            if ($n >= 0 && $a - $activity[$n][1] < self::AWAY_GAP_SECONDS * 1000000) { $activity[$n][1] = max($activity[$n][1], $b); }
            else { $activity[] = [$a, $b]; }
        }
        // Fin mas tardio hasta cada episodio (orden por inicio): los que terminan antes de un tramo se saltan sin recorrerlos.
        $reach = []; $max = PHP_INT_MIN;
        foreach ($episodes as $i => $e) { $reach[$i] = $max = max($max, $e['e']); }
        $names = new AppNames($this->db, $this->c['tenant_id']);
        $out = []; $lo = 0;
        foreach ($activity as $k => [$a, $b]) {
            if ($k > 0) { foreach (self::cut($activity[$k - 1][1], $a, $cuts) as [$x, $y]) { $out[] = ['kind' => 'away', 'started_at' => self::iso($x), 'ended_at' => self::iso($y), 'period' => $period($x)]; } }
            foreach (self::cut($a, $b, $cuts) as [$x, $y]) {
                while ($lo < count($episodes) && $reach[$lo] <= $x) { $lo++; }
                $active = 0; $idle = 0; $apps = [];
                for ($i = $lo; $i < count($episodes) && $episodes[$i]['s'] < $y; $i++) {
                    $e = $episodes[$i];
                    if ($e['e'] <= $x) { continue; }
                    $used = self::part($e, 'active', $x, $y); $active += $used; $idle += self::part($e, 'idle', $x, $y);
                    if ($used === 0) { continue; }
                    $key = mb_strtolower($e['process'], 'UTF-8');
                    $apps[$key] ??= ['process_name' => $e['process'], 'active_seconds' => 0, 'titles' => []];
                    $apps[$key]['active_seconds'] += $used;
                    if ($e['title'] !== null) { $apps[$key]['titles'][$e['title']] = ($apps[$key]['titles'][$e['title']] ?? 0) + $used; }
                }
                // Las de mas tiempo en uso (empate: por proceso); titulo: el de mas tiempo en uso de esa app en el bloque.
                uasort($apps, static fn ($p, $q) => $q['active_seconds'] <=> $p['active_seconds'] ?: strcmp(mb_strtolower($p['process_name'], 'UTF-8'), mb_strtolower($q['process_name'], 'UTF-8')));
                $list = [];
                foreach (array_slice($apps, 0, self::APPS_PER_BLOCK) as $app) {
                    $item = ['app' => $names->name($app['process_name']), 'process_name' => $app['process_name'], 'active_seconds' => $app['active_seconds']];
                    if ($titles) {
                        $best = null;
                        foreach ($app['titles'] as $title => $seconds) { if ($best === null || $seconds > $app['titles'][$best] || $seconds === $app['titles'][$best] && strcmp((string) $title, (string) $best) < 0) { $best = $title; } }
                        $item['title'] = $best === null ? null : (string) $best;
                    }
                    $list[] = $item;
                }
                $out[] = ['kind' => 'activity', 'started_at' => self::iso($x), 'ended_at' => self::iso($y), 'active_seconds' => $active, 'idle_seconds' => $idle, 'period' => $period($x), 'apps' => $list];
            }
        }
        return $out;
    }

    /** [$a, $b) partido en los cortes que caen dentro. */
    private static function cut(int $a, int $b, array $cuts): array
    {
        $out = [];
        foreach ($cuts as $at) { if ($at > $a && $at < $b) { $out[] = [$a, $at]; $a = $at; } }
        $out[] = [$a, $b];
        return $out;
    }

    /** Segundos de $field del episodio que caen en [$a, $b), en proporcion (FLOOR como el recorte de los reportes). */
    private static function part(array $e, string $field, int $a, int $b): int
    {
        $d = $e['e'] - $e['s']; $lo = max($a, $e['s']) - $e['s']; $hi = min($b, $e['e']) - $e['s'];
        return $hi <= $lo || $d <= 0 ? 0 : intdiv($e[$field] * $hi, $d) - intdiv($e[$field] * $lo, $d);
    }

    private static function micro(string $at): int
    {
        $d = new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
        return (int) $d->format('U') * 1000000 + (int) $d->format('u');
    }

    private static function iso(int $at): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($at, 1000000)) . sprintf('.%06d', $at % 1000000) . 'Z';
    }
}
