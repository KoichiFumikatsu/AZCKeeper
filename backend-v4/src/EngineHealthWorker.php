<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Estado de los modulos del motor (docs/superpowers/plans/2026-11-25-motor-fase-2-modulos.md): lee la base sin bloqueos,
 * calcula y guarda en module_health y module_health_devices. No recorre los episodios: la ultima ventana por equipo tardaba
 * mas de 10 s (2026-11-25), asi que las ventanas se miden por persona con el resumen diario.
 *
 * Cada modulo de EngineModules se calcula con su familia (un metodo) y se guarda por separado: si uno falla queda unknown y
 * los demas siguen. Una familia devuelve [estado del modulo, filas por equipo o null]; una fila es [estado, motivo, cantidad,
 * ultimo dato] y un modulo falla con un solo equipo fallando.
 */
final class EngineHealthWorker
{
    /** Limites aprobados por el dueno el 2026-11-25: segundos por consulta, horas de avisos y final del registro de accesos. */
    public const SECONDS = 10;
    public const HOURS = 24;
    public const LOG_BYTES = 8388608;
    private const OFF = ['disabled', 'waiting_panel'];
    private const WARN = ['audit_not_blocking', 'pending_logoff', 'creating'];
    /** Primer agente que manda el tiempo de llamada por aplicacion. */
    private const CALLS_AGENT = '4.0.31';

    public function __construct(private Database $db, private ?AccessLogTail $log = null) {}

    public function run(?string $tenant = null): array
    {
        $start = microtime(true); $n = ['tenants' => 0, 'modules' => 0, 'failed' => 0];
        if (!(int) $this->db->one("SELECT GET_LOCK('engine-health',0) l")['l']) { return $n + ['skipped' => true, 'elapsed_seconds' => 0.0]; }
        // devkeep es MariaDB (segundos); la base de pruebas, MySQL (milisegundos).
        [$limit, $value] = str_contains($this->db->one('SELECT VERSION() v')['v'], 'MariaDB') ? ['max_statement_time', self::SECONDS] : ['max_execution_time', self::SECONDS * 1000];
        $this->db->run("SET SESSION $limit=$value");
        try {
            $tenants = $this->db->run("SELECT tenant_id,timezone FROM tenants WHERE status='active' AND deleted_at IS NULL AND archived_at IS NULL AND tenant_id<>?" . ($tenant === null ? '' : ' AND tenant_id=?') . ' ORDER BY tenant_id',
                [Util::bin(AdminAuth::PLATFORM), ...($tenant === null ? [] : [Util::bin($tenant)])])->fetchAll();
            foreach ($tenants as $t) {
                $n['tenants']++; $f = $this->fleet($t['tenant_id'], $t['timezone']);
                foreach (EngineModules::LIST as $code => $def) {
                    try { [$health, $devices] = $this->{$def['family']}($def, $f); }
                    catch (\Throwable $e) {
                        error_log("keeper engine_health_failed module=$code class=" . get_class($e) . ' driver=' . ($e instanceof \PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0));
                        $n['failed']++; [$health, $devices] = $this->unknown($def, 'not_calculated');
                    }
                    $this->save($t['tenant_id'], $code, $health, $devices); $n['modules']++;
                }
            }
        } finally { $this->db->run("SET SESSION $limit=DEFAULT"); $this->db->run("DO RELEASE_LOCK('engine-health')"); }
        return $n + ['elapsed_seconds' => round(microtime(true) - $start, 3)];
    }

    /** Lo que comparten los modulos, leido una sola vez por empresa. */
    private function fleet(string $tenant, string $zone): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); $today = $now->setTimezone(new \DateTimeZone($zone))->format('Y-m-d');
        $back = static fn (string $s): string => $now->modify("-$s")->format('Y-m-d H:i:s.u');
        $devices = array_column($this->db->run("SELECT id,user_id,hostname,agent_version,last_seen_at,encryption_state,cpu,ram_bytes,disk_bytes,os_edition,JSON_UNQUOTE(JSON_EXTRACT(specs,'$.serial_number')) serial
            FROM devices WHERE tenant_id=? AND status='active'", [$tenant])->fetchAll(), null, 'id');
        $controls = $seen = [];
        foreach ($this->db->run("SELECT r.device_id,r.observed_at,r.controls FROM devices d JOIN security_reports r ON r.tenant_id=d.tenant_id AND r.device_id=d.id
            AND r.event_id=(SELECT x.event_id FROM security_reports x WHERE x.tenant_id=d.tenant_id AND x.device_id=d.id ORDER BY x.observed_at DESC,x.event_id DESC LIMIT 1)
            WHERE d.tenant_id=? AND d.status='active'", [$tenant])->fetchAll() as $r) {
            $seen[$r['device_id']] = true;
            foreach (json_decode($r['controls'], true, 64, JSON_THROW_ON_ERROR) as $c) { $controls[$r['device_id']][$c['control_id']] = ['state' => $c['state'], 'code' => $c['error_code'] ?? null, 'at' => $r['observed_at']]; }
        }
        $notices = [];
        foreach ($this->db->run('SELECT device_id,component,code,COUNT(*) n,MAX(at) last_at FROM client_logs WHERE tenant_id=? AND received_at>=? GROUP BY device_id,component,code', [$tenant, $back(self::HOURS . ' hours')])->fetchAll() as $r) {
            if (isset($devices[$r['device_id']])) { $notices[$r['component']][$r['code']][$r['device_id']] = [(int) $r['n'], $r['last_at']]; }
        }
        return ['tenant' => $tenant, 'today' => $today, 'online' => $back('15 minutes'), 'two_hours' => $back('2 hours'), 'day_ago' => $back('1 day'), 'month_ago' => $back('30 days'), 'devices' => $devices, 'controls' => $controls, 'reported' => $seen, 'notices' => $notices,
            'snapshots' => array_column($this->db->run('SELECT device_id,user_id,received_at,call_seconds,first_activity_at FROM activity_snapshots WHERE tenant_id=? AND day=?', [$tenant, $today])->fetchAll(), null, 'device_id')];
    }

    // ---- Estado del modulo ------------------------------------------------------------------------------------------------
    private static function failure(array $def, string $code, ?int $amount, bool $warn = false): array { return ['code' => $code, 'step' => $def['fail_step'], 'warn' => $warn, 'amount' => $amount]; }

    /** Pasos del modulo con su estado: el de la falla (o el aviso) o, apagado, todos los que existen. */
    private static function steps(array $def, string $state, array $failures): array
    {
        $steps = $def['steps'];
        if ($state === 'unknown') { return array_map(static fn (string $s): string => $s === 'na' ? 'na' : 'unknown', $steps); }
        if ($state === 'off') { return array_map(static fn (string $s): string => $s === 'na' ? 'na' : 'off', $steps); }
        foreach ($failures as $f) { if ($f['warn'] && $steps[$f['step']] !== 'failing') { $steps[$f['step']] = 'warn'; } elseif (!$f['warn']) { $steps[$f['step']] = 'failing'; } }
        return $steps;
    }
    private static function module(array $def, string $state, array $failures, ?string $last = null, array $facts = [], ?int $with = null, ?int $expected = null): array
    {
        return ['state' => $state, 'with_data' => $with, 'expected' => $expected, 'last_data_at' => $last, 'steps' => self::steps($def, $state, $failures), 'failures' => $failures, 'facts' => $facts];
    }
    private function unknown(array $def, string $code): array { return [self::module($def, 'unknown', [self::failure($def, $code, null)]), null]; }

    /** A partir de las filas por equipo: falla con una sola; apagado si ninguna trae dato bueno. */
    private static function summary(array $def, array $devices, array $facts = [], array $extra = [], ?int $expected = null): array
    {
        $fails = $warns = []; $count = ['ok' => 0, 'failing' => 0, 'off' => 0, 'missing' => 0]; $last = null;
        foreach ($devices as [$state, $reason, , $at]) {
            $count[$state]++;
            if ($state === 'failing') { $fails[$reason] = ($fails[$reason] ?? 0) + 1; }
            elseif ($state === 'ok' && in_array($reason, [...self::WARN, 'in_progress'], true)) { $warns[$reason] = ($warns[$reason] ?? 0) + 1; }
            if ($at !== null && ($last === null || $at > $last)) { $last = $at; }
        }
        $failures = $extra;
        foreach ($fails as $code => $n) { $failures[] = self::failure($def, (string) $code, $n); }
        foreach ($warns as $code => $n) { $failures[] = self::failure($def, (string) $code, $n, true); }
        // Nadie reporta: falla, no es que este apagado. Con cualquier otro motivo (sin la orden, apagado por regla, agente que no
        // lo trae, todavia sin dato de hoy) queda apagado y dice el motivo mas repetido.
        $silent = $devices !== [] && $count['missing'] === count($devices) && !array_filter($devices, static fn (array $d): bool => !in_array($d[1], ['no_report', 'unknown'], true));
        if ($silent) { $failures[] = self::failure($def, 'no_report', $count['missing']); }
        $bad = array_filter($failures, static fn (array $f): bool => !$f['warn']);
        $state = $bad !== [] ? 'failing' : ($count['ok'] > 0 ? 'ok' : 'off');
        if ($state === 'off') {
            $why = []; foreach ($devices as [$s, $reason]) { if ($s === 'off' || $s === 'missing') { $why[$reason] = ($why[$reason] ?? 0) + 1; } }
            arsort($why); if ($why !== []) { array_unshift($failures, self::failure($def, (string) array_key_first($why), reset($why), true)); }
        }
        return self::module($def, $state, $failures, $last, $facts + ['devices' => $count], count($devices) - $count['missing'], $expected ?? count($devices));
    }

    // ---- Reporte del equipo -----------------------------------------------------------------------------------------------
    /** Estado de un control en el ultimo reporte de cada equipo, y los avisos de 24 h que tambien son falla suya. */
    private function rows(array $def, array $f): array
    {
        $out = [];
        foreach ($f['devices'] as $id => $d) {
            $c = $f['controls'][$id][$def['control']] ?? null;
            if ($c === null) { $out[$id] = ['missing', isset($f['reported'][$id]) ? 'agent_old' : 'no_report', null, null]; continue; }
            [$state, $reason] = match ($c['state']) {
                'failed' => ['failing', $c['code'] ?? 'failed'], 'applied' => ['ok', 'applied'], 'unsupported' => ['off', 'unsupported'],
                default => in_array($c['code'], self::OFF, true) ? ['off', $c['code']] : (in_array($c['code'], self::WARN, true) ? ['ok', $c['code']] : ['missing', 'unknown']),
            };
            $out[$id] = [$state, self::code($reason), null, $c['at']];
        }
        foreach ($def['notices'] ?? [] as $code) { foreach ($f['notices'][$def['control']][$code] ?? [] as $id => [$n, $at]) { $out[$id] = ['failing', $code, $n, $at]; } }
        return $out;
    }
    /** Codigo apto para la columna (ascii, 80): los del agente ya lo son; cualquier otra cosa queda en failed. */
    private static function code(string $code): string { return preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $code) ? $code : 'failed'; }

    private function control(array $def, array $f): array { $rows = $this->rows($def, $f); return [self::summary($def, $rows), $rows]; }

    private function updates(array $def, array $f): array
    {
        $rows = $this->rows($def, $f); $versions = array_count_values(array_column($f['devices'], 'agent_version')); ksort($versions);
        return [self::summary($def, $rows, ['versions' => (object) $versions]), $rows];
    }

    private function power(array $def, array $f): array
    {
        $rows = $this->rows($def, $f);
        $runs = (int) $this->db->one('SELECT COUNT(*) n FROM power_schedule_runs WHERE tenant_id=? AND occurrence_at>=?', [$f['tenant'], $f['month_ago']])['n'];
        $h = self::summary($def, $rows, ['runs_30d' => $runs]);
        if ($h['state'] === 'ok' && $runs === 0) { $h = self::module($def, 'off', [...$h['failures'], self::failure($def, 'no_runs', null, true)], $h['last_data_at'], $h['facts'], $h['with_data'], $h['expected']); }
        return [$h, $rows];
    }

    private function location(array $def, array $f): array
    {
        $rows = $this->rows($def, $f);
        $p = $this->db->one("SELECT COUNT(*) n,COALESCE(SUM(latitude IS NULL),0) blank,COALESCE(SUM(result='fuera'),0) outside FROM device_locations WHERE tenant_id=? AND received_at>=?", [$f['tenant'], $f['day_ago']]);
        $extra = [];
        if ((int) $p['outside'] > 0) { $extra[] = ['step' => 3] + self::failure($def, 'outside', (int) $p['outside'], true); }
        if ((int) $p['blank'] > 0) { $extra[] = self::failure($def, 'no_coordinate', (int) $p['blank'], true); }
        return [self::summary($def, $rows, ['points_24h' => (int) $p['n']], $extra), $rows];
    }

    private function hardening(array $def, array $f): array
    {
        $saved = array_column($this->db->run('SELECT device_id,state,last_step,reported_at FROM device_hardening_status WHERE tenant_id=?', [$f['tenant']])->fetchAll(), null, 'device_id');
        $rows = [];
        foreach ($f['devices'] as $id => $d) {
            $h = $saved[$id] ?? null; $step = PersonFunctions::step($h['last_step'] ?? null); $code = $f['controls'][$id][$def['control']]['code'] ?? null; $at = $h['reported_at'] ?? null;
            $rows[$id] = match ($h['state'] ?? null) {
                'hardened' => ['ok', $code === 'pending_logoff' ? 'pending_logoff' : 'done', $step, $at], 'recovery_required' => ['failing', 'recovery_required', $step, $at],
                'pending' => ['ok', 'in_progress', $step, $at], null => isset($f['controls'][$id][$def['control']]) ? ['off', 'waiting_order', null, $f['controls'][$id][$def['control']]['at']] : ['missing', 'no_report', null, null],
                default => ['off', 'waiting_order', $step, $at],
            };
        }
        return [self::summary($def, $rows), $rows];
    }

    /** Campos del inventario: el que no llega de ningun equipo falla; el que falta en algunos, avisa y marca a esos equipos. */
    private function inventory(array $def, array $f): array
    {
        $has = ['cpu' => fn ($d) => $d['cpu'] !== null && $d['cpu'] !== '', 'ram' => fn ($d) => (int) $d['ram_bytes'] > 0, 'disk' => fn ($d) => (int) $d['disk_bytes'] > 0, 'windows' => fn ($d) => $d['os_edition'] !== null && $d['os_edition'] !== '',
            'serial' => fn ($d) => $d['serial'] !== null && $d['serial'] !== '' && $d['serial'] !== 'null', 'encryption' => fn ($d) => $d['encryption_state'] !== null && $d['encryption_state'] !== 'unknown'];
        $all = count($f['devices']); $missing = [];
        foreach ($has as $field => $test) { $n = count(array_filter($f['devices'], static fn (array $d): bool => !$test($d))); if ($n > 0) { $missing[$field] = $n; } }
        $rows = []; $extra = []; $facts = [];
        foreach ($f['devices'] as $id => $d) {
            $first = null; foreach ($missing as $field => $n) { if ($n < $all && !$has[$field]($d)) { $first = $field; break; } }
            $rows[$id] = $first === null ? ['ok', 'complete', null, $d['last_seen_at']] : ['failing', "missing_$first", null, $d['last_seen_at']];
        }
        foreach ($missing as $field => $n) { if ($n === $all) { $extra[] = self::failure($def, "missing_$field", $n); } }
        foreach ($has as $field => $_) { $facts[$field] = $all - ($missing[$field] ?? 0); }
        return [self::summary($def, $rows, ['fields' => $facts], $extra), $rows];
    }

    // ---- Avisos y actividad del equipo ------------------------------------------------------------------------------------
    private function notices(array $def, array $f): array
    {
        $rows = []; $total = 0; $expected = 0;
        foreach ($f['devices'] as $id => $d) {
            $n = 0; $last = null; $first = null;
            foreach ($def['codes'] as $code) { if (isset($f['notices'][$def['component']][$code][$id])) { [$x, $at] = $f['notices'][$def['component']][$code][$id]; $n += $x; $first ??= $code; $last = max($last ?? $at, $at); } }
            $total += $n; $expected += (int) ($d['last_seen_at'] !== null && $d['last_seen_at'] >= $f['day_ago']);
            $rows[$id] = $n > 0 ? [$def['bad'] ? 'failing' : 'ok', $first, $n, $last] : ($def['bad'] ? ['ok', 'none', null, null] : ['missing', 'no_notice', null, null]);
        }
        return [self::summary($def, $rows, ['notices' => $total], [], $def['bad'] ? null : $expected), $rows];
    }

    private function activity(array $def, array $f): array
    {
        $rows = []; $expected = 0; $gaps = 0;
        foreach ($f['devices'] as $id => $d) {
            $s = $f['snapshots'][$id] ?? null; $gap = $f['notices']['ActivityTracker']['capture_gap'][$id][0] ?? 0; $gaps += $gap;
            $online = $d['last_seen_at'] !== null && $d['last_seen_at'] >= $f['online']; $expected += (int) ($d['last_seen_at'] !== null && $d['last_seen_at'] >= $f['day_ago']);
            $rows[$id] = $gap > 0 ? ['failing', 'capture_gap', $gap, $s['received_at'] ?? null] : ($s === null ? ['missing', 'no_data_today', null, null]
                : ($online && $s['received_at'] < $f['two_hours'] ? ['failing', 'stale', null, $s['received_at']] : ['ok', 'today', null, $s['received_at']]));
        }
        $h = self::summary($def, $rows, ['notices' => $gaps], [], $expected); $h['with_data'] = count($f['snapshots']);
        return [$h, $rows];
    }

    private function calls(array $def, array $f): array
    {
        $rows = []; $new = false;
        foreach ($f['devices'] as $id => $d) {
            $s = $f['snapshots'][$id] ?? null; $new = $new || version_compare($d['agent_version'], self::CALLS_AGENT, '>=');
            $rows[$id] = $s === null || $s['call_seconds'] === null ? ['missing', 'no_data_today', null, null] : ['ok', 'today', (int) $s['call_seconds'], $s['received_at']];
        }
        return [self::summary($def, $rows, [], $new ? [] : [self::failure($def, 'per_app_missing', null)], count($f['snapshots'])), $rows];
    }

    // ---- Servidor: por persona o por empresa ------------------------------------------------------------------------------
    /** Ventanas de hoy por persona (resumen diario): falla quien lleva mas de dos horas de actividad y ninguna ventana. */
    private function people(array $def, array $f): array
    {
        $with = array_column($this->db->run('SELECT user_id,MAX(last_activity) last_at FROM episode_daily WHERE tenant_id=? AND day=? GROUP BY user_id', [$f['tenant'], $f['today']])->fetchAll(), 'last_at', 'user_id');
        $expected = []; $without = [];
        foreach ($f['snapshots'] as $s) {
            $expected[$s['user_id']] = true;
            if (!isset($with[$s['user_id']]) && $s['first_activity_at'] !== null && $s['first_activity_at'] < $f['two_hours']) { $without[$s['user_id']] = true; }
        }
        $fails = $without === [] ? [] : [self::failure($def, 'no_windows', count($without))];
        if ($with === [] && $fails === []) { $fails[] = self::failure($def, 'no_data_today', null, true); }
        return [self::module($def, $without !== [] ? 'failing' : ($with === [] ? 'off' : 'ok'), $fails, $with === [] ? null : max($with), [], count($with), count($expected + $with)), null];
    }
    private function sites(array $def, array $f): array
    {
        $s = $this->db->one("SELECT COALESCE(SUM(active_seconds),0) total,COALESCE(SUM(IF(app_key=?,active_seconds,0)),0) unknown,COUNT(DISTINCT user_id) people FROM app_usage_daily WHERE tenant_id=? AND day=UTC_DATE() AND app_key LIKE 'site:%'", ['site:' . Ingest::UNKNOWN_SITE, $f['tenant']]);
        $share = (int) $s['total'] > 0 ? (int) round(100 * $s['unknown'] / $s['total']) : 0;
        return [self::module($def, (int) $s['total'] > 0 ? 'ok' : 'off', $share > 0 ? [self::failure($def, 'unknown_pages', $share, true)] : ((int) $s['total'] > 0 ? [] : [self::failure($def, 'no_data_today', null, true)]), null, [], (int) $s['people'], null), null];
    }
    private function classes(array $def, array $f): array
    {
        $s = $this->db->one("SELECT COALESCE(SUM(active_seconds),0) total,COALESCE(SUM(IF(category='unclassified',active_seconds,0)),0) loose,MAX(last_activity) last_at FROM episode_daily WHERE tenant_id=? AND day=?", [$f['tenant'], $f['today']]);
        $share = (int) $s['total'] > 0 ? (int) round(100 * $s['loose'] / $s['total']) : 0;
        return [self::module($def, (int) $s['total'] > 0 ? 'ok' : 'off', $share > 0 ? [self::failure($def, 'unclassified', $share, true)] : ((int) $s['total'] > 0 ? [] : [self::failure($def, 'no_data_today', null, true)]), $s['last_at']), null];
    }
    private function commands(array $def, array $f): array
    {
        $by = array_map('intval', array_column($this->db->run('SELECT status,COUNT(*) n FROM device_command WHERE tenant_id=? AND created_at>=? GROUP BY status', [$f['tenant'], $f['month_ago']])->fetchAll(), 'n', 'status'));
        $fails = [];
        foreach (['failed', 'expired'] as $s) { if (($by[$s] ?? 0) > 0) { $fails[] = self::failure($def, "command_$s", $by[$s]); } }
        if ($by === []) { $fails[] = self::failure($def, 'no_orders', null, true); }
        $last = $this->db->one('SELECT MAX(created_at) v FROM device_command WHERE tenant_id=? AND created_at>=?', [$f['tenant'], $f['month_ago']])['v'];
        return [self::module($def, $by === [] ? 'off' : ($fails === [] ? 'ok' : 'failing'), $fails, $last, $by), null];
    }
    private function reception(array $def, array $f): array
    {
        if ($this->log === null) { return $this->unknown($def, 'not_configured'); }
        $c = $this->log->count(new \DateTimeImmutable('-10 minutes'));
        if ($c === null) { return $this->unknown($def, 'log_unreadable'); }
        $fails = [];
        foreach ($c['rejected'] as $code => $n) { $fails[] = self::failure($def, "http_$code", $n, $code < 500); }
        return [self::module($def, array_filter($fails, static fn (array $x): bool => !$x['warn']) !== [] ? 'failing' : 'ok', $fails, $c['last_at'], ['accepted' => $c['accepted']]), null];
    }
    /** El mismo criterio de Salud del servidor. */
    private function productivity(array $def, array $f): array
    {
        $job = array_column(CronRun::health($this->db), null, 'job')['productivity']; $last = $job['last_success_at'] === null ? null : Util::sqlTime($job['last_success_at']);
        $bad = in_array($job['status'], ['failed', 'stale', 'never'], true) ? [self::failure($def, 'cron_' . $job['status'], null)] : [];
        return [self::module($def, $bad === [] ? 'ok' : 'failing', $bad, $last), null];
    }
    /** Ultima vuelta real (no simulada) de las fuentes de la empresa; null si nunca hubo. */
    private function sync(array $f): ?array { return $this->db->one("SELECT status,started_at FROM sync_runs WHERE tenant_id=? AND simulate=FALSE AND status<>'running' ORDER BY started_at DESC LIMIT 1", [$f['tenant']]) ?: null; }
    private function doors(array $def, array $f): array
    {
        $sync = $this->sync($f); $p = $this->db->one("SELECT COUNT(*) n,MAX(occurred_at) last_at FROM check_ins WHERE tenant_id=? AND source='door' AND occurred_at>=?", [$f['tenant'], $f['day_ago']]);
        if ($sync === null && (int) $p['n'] === 0) { return [self::module($def, 'off', [self::failure($def, 'no_source', null, true)]), null]; }
        $fails = $sync !== null && in_array($sync['status'], ['failed', 'blocked'], true) ? [self::failure($def, 'sync_' . $sync['status'], null)] : [];
        if ((int) $p['n'] === 0) { $fails[] = self::failure($def, 'no_passes', null, true); }
        return [self::module($def, array_filter($fails, static fn (array $x): bool => !$x['warn']) !== [] ? 'failing' : 'ok', $fails, $p['last_at'], ['passes_24h' => (int) $p['n']]), null];
    }
    private function absences(array $def, array $f): array
    {
        $sync = $this->sync($f); $a = $this->db->one('SELECT COUNT(*) n,MAX(created_at) last_at FROM absences WHERE tenant_id=?', [$f['tenant']]);
        if ($sync === null && (int) $a['n'] === 0) { return [self::module($def, 'off', [self::failure($def, 'no_source', null, true)]), null]; }
        return [self::module($def, (int) $a['n'] > 0 ? 'ok' : 'failing', (int) $a['n'] > 0 ? [] : [self::failure($def, 'empty_source', 0)], $a['last_at'], ['absences' => (int) $a['n']]), null];
    }
    private function compliance(array $def, array $f): array
    {
        $by = array_map('intval', array_column($this->db->run('SELECT alert_type,COUNT(*) n FROM dual_job_alerts WHERE tenant_id=? AND reviewed=FALSE GROUP BY alert_type ORDER BY alert_type', [$f['tenant']])->fetchAll(), 'n', 'alert_type'));
        $list = (bool) $this->db->one('SELECT 1 x FROM suspicious_apps WHERE tenant_id=? AND active=TRUE LIMIT 1', [$f['tenant']]); $fails = [];
        if ($by !== []) { $fails[] = self::failure($def, 'unreviewed', array_sum($by)); if (!$list) { $fails[] = ['step' => 3] + self::failure($def, 'empty_list', null, true); } }
        if ($by === []) { $fails[] = self::failure($def, 'no_alerts', null, true); }
        return [self::module($def, $by === [] ? 'off' : 'failing', $fails, null, $by), null];
    }
    /** Dibujado en el prototipo, todavia sin dato: no existe. */
    private function absent(array $def, array $f): array { return [self::module($def, 'off', [self::failure($def, 'not_built', null, true)]), null]; }

    // ---- Guardado -----------------------------------------------------------------------------------------------------------
    /** Una transaccion corta por modulo; las filas de equipos solo cambian si cambio algo. */
    private function save(string $tenant, string $module, array $h, ?array $devices): void
    {
        $this->db->transaction(function () use ($tenant, $module, $h, $devices): void {
            $this->db->run('INSERT INTO module_health (tenant_id,module,state,with_data,expected,last_data_at,steps,failures,facts,calculated_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))
                ON DUPLICATE KEY UPDATE state=VALUES(state),with_data=VALUES(with_data),expected=VALUES(expected),last_data_at=VALUES(last_data_at),steps=VALUES(steps),failures=VALUES(failures),facts=VALUES(facts),calculated_at=VALUES(calculated_at)',
                [$tenant, $module, $h['state'], $h['with_data'], $h['expected'], $h['last_data_at'], Util::json($h['steps']), Util::json($h['failures']), Util::json((object) $h['facts'])]);
            if ($devices === null) { return; }
            foreach (array_chunk($devices, 200, true) as $chunk) {
                $args = [];
                foreach ($chunk as $id => [$state, $reason, $amount, $at]) { array_push($args, $tenant, $module, (string) $id, $state, $reason, $amount, $at); }
                $this->db->run('INSERT INTO module_health_devices (tenant_id,module,device_id,state,reason,amount,last_data_at) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?)'))
                    . ' ON DUPLICATE KEY UPDATE state=VALUES(state),reason=VALUES(reason),amount=VALUES(amount),last_data_at=VALUES(last_data_at)', $args);
            }
            $keep = array_map('strval', array_keys($devices));
            $this->db->run('DELETE FROM module_health_devices WHERE tenant_id=? AND module=?' . ($keep === [] ? '' : ' AND device_id NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')'), [$tenant, $module, ...$keep]);
        });
    }
}
