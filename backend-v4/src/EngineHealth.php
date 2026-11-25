<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Lecturas del estado de los modulos (motor, fase 2): solo lee lo que dejo EngineHealthWorker. Con varias empresas, cada
 * modulo lleva el peor estado y la suma; cada empresa se autoriza con equipos.ver y su alcance.
 */
final class EngineHealth
{
    /** Minutos desde los que el calculo se da por atrasado (especificacion: 30). */
    public const STALE_MINUTES = 30;
    private const WORST = ['failing' => 0, 'unknown' => 1, 'ok' => 2, 'off' => 3];
    private const STEP_WORST = ['failing' => 0, 'unknown' => 1, 'warn' => 2, 'ok' => 3, 'off' => 4, 'na' => 5];
    private const DEVICE_ORDER = ['failing' => 0, 'missing' => 1, 'off' => 2, 'ok' => 3];

    public function __construct(private Database $db, private array $c) {}

    public function dispatch(string $op, ?string $code): array
    {
        return AdminApi::response($op === 'getEngineModules' ? $this->modules() : $this->module((string) $code), 200, ['Cache-Control' => 'no-store']);
    }

    /** @return list<array> un contexto por empresa legible */
    private function contexts(): array
    {
        $only = isset($_GET['tenant_id']) ? Util::bin($_GET['tenant_id']) : null; $out = [];
        foreach ((new AdminAuth($this->db, new RateLimiter()))->supervisorContexts($this->c) as $c) {
            if ($only !== null && $c['tenant_id'] !== $only) { continue; }
            try { $c['access'] = new AdminAccess($this->db, $c, 'equipos.ver', 'listTenantDevices'); }
            catch (ApiError $e) { if ($e->status !== 403) { throw $e; } continue; }
            $out[] = $c;
        }
        if ($only !== null && !$out) { throw new ApiError(404, 'resource_not_found'); }
        return $out;
    }

    /** Filas guardadas de las empresas, por modulo. */
    private function saved(array $contexts, ?string $code = null): array
    {
        $out = [];
        foreach ($contexts as $c) {
            foreach ($this->db->run('SELECT * FROM module_health WHERE tenant_id=?' . ($code === null ? '' : ' AND module=?'), [$c['tenant_id'], ...($code === null ? [] : [$code])])->fetchAll() as $r) {
                foreach (['steps', 'failures', 'facts'] as $k) { $r[$k] = json_decode($r[$k], true, 16, JSON_THROW_ON_ERROR); }
                $out[$r['module']][] = $r + ['company' => $c];
            }
        }
        return $out;
    }

    /** Un modulo con la suma de sus empresas; null si todavia no se ha calculado en ninguna. */
    private static function merge(string $code, array $rows): ?array
    {
        if ($rows === []) { return null; }
        $def = EngineModules::LIST[$code];
        $worst = static fn (array $values, array $order): string => array_reduce($values, static fn (?string $a, string $b): string => $a === null || $order[$b] < $order[$a] ? $b : $a);
        $sum = static function (string $k) use ($rows): ?int { $v = array_filter(array_column($rows, $k), static fn ($x): bool => $x !== null); return $v === [] ? null : (int) array_sum($v); };
        $failures = [];
        foreach ($rows as $r) {
            foreach ($r['failures'] as $f) {
                $k = $f['code'] . ':' . $f['step'] . ':' . (int) $f['warn'];
                $failures[$k] = isset($failures[$k]) ? ['amount' => $f['amount'] === null ? $failures[$k]['amount'] : (int) $failures[$k]['amount'] + $f['amount']] + $failures[$k] : $f;
            }
        }
        usort($failures, static fn (array $a, array $b): int => [$a['warn'], -(int) $a['amount'], $a['code']] <=> [$b['warn'], -(int) $b['amount'], $b['code']]);
        $steps = [];
        foreach ($def['texts'] as $i => $text) { $steps[] = ['state' => $worst(array_map(static fn (array $r): string => $r['steps'][$i], $rows), self::STEP_WORST), 'text' => $text]; }
        $last = array_filter(array_column($rows, 'last_data_at'));
        return ['code' => $code, 'name' => $def['name'], 'brings' => $def['brings'], 'from' => $def['from'], 'origin' => $def['origin'], 'per_device' => $def['per_device'], 'state' => $worst(array_column($rows, 'state'), self::WORST),
            'with_data' => $sum('with_data'), 'expected' => $sum('expected'), 'last_data_at' => $last === [] ? null : Util::time(max($last)), 'steps' => $steps, 'failures' => array_values($failures),
            'companies' => array_map(static fn (array $r): array => ['id' => Util::id($r['company']['tenant_id']), 'name' => $r['company']['tenant_name'], 'state' => $r['state']], $rows)];
    }

    /** Cuando se calculo (la empresa mas atrasada) y si ya es viejo. */
    private static function when(array $saved): array
    {
        $at = []; foreach ($saved as $rows) { foreach ($rows as $r) { $at[] = $r['calculated_at']; } }
        $oldest = $at === [] ? null : min($at);
        return ['calculated_at' => $oldest === null ? null : Util::time($oldest), 'stale' => $oldest !== null && strtotime($oldest . ' UTC') < time() - self::STALE_MINUTES * 60];
    }

    private function modules(): array
    {
        $saved = $this->saved($this->contexts()); $data = [];
        foreach (array_keys(EngineModules::LIST) as $code) { if ($m = self::merge($code, $saved[$code] ?? [])) { $data[] = $m; } }
        return ['generated_at' => Util::now()] + self::when($saved) + ['data' => $data];
    }

    private function module(string $code): array
    {
        if (!isset(EngineModules::LIST[$code])) { throw new ApiError(404, 'resource_not_found'); }
        $contexts = $this->contexts(); $saved = $this->saved($contexts, $code); $m = self::merge($code, $saved[$code] ?? []);
        if ($m === null) { throw new ApiError(404, 'resource_not_found'); }
        $facts = []; foreach ($saved[$code] as $r) { $facts[] = ['tenant_id' => Util::id($r['tenant_id']), 'facts' => (object) $r['facts']]; }
        $rows = [];
        if (EngineModules::LIST[$code]['per_device']) {
            foreach ($contexts as $c) {
                [$where, $args] = $c['access']->usersSql('u');
                foreach ($this->db->run("SELECT h.device_id,h.state,h.reason,h.amount,h.last_data_at,d.hostname,u.id user_id,u.display_name FROM module_health_devices h JOIN devices d ON d.tenant_id=h.tenant_id AND d.id=h.device_id
                    JOIN users u ON u.tenant_id=d.tenant_id AND u.id=d.user_id WHERE h.tenant_id=? AND h.module=? AND $where", [$c['tenant_id'], $code, ...$args])->fetchAll() as $r) {
                    $rows[] = $r + ['tenant_id' => $c['tenant_id'], 'sort' => [self::DEVICE_ORDER[$r['state']], -(int) $r['amount'], mb_strtolower($r['display_name'], 'UTF-8'), Util::id($r['device_id'])]];
                }
            }
            usort($rows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        }
        $count = array_count_values(array_column($rows, 'state')); [$page, $next] = $this->cut($rows, $code);
        return ['generated_at' => Util::now()] + self::when($saved) + ['module' => $m, 'facts' => $facts,
            'counts' => ['failing' => $count['failing'] ?? 0, 'missing' => $count['missing'] ?? 0, 'off' => $count['off'] ?? 0, 'ok' => $count['ok'] ?? 0],
            'devices' => array_map(static fn (array $r): array => ['tenant_id' => Util::id($r['tenant_id']), 'device_id' => Util::id($r['device_id']), 'hostname' => $r['hostname'], 'user' => ['id' => Util::id($r['user_id']), 'name' => $r['display_name']],
                'state' => $r['state'], 'reason' => $r['reason'], 'amount' => $r['amount'] === null ? null : (int) $r['amount'], 'last_data_at' => $r['last_data_at'] === null ? null : Util::time($r['last_data_at'])], $page),
            'next_cursor' => $next];
    }

    private function cut(array $rows, string $code): array
    {
        $query = $_GET; unset($query['cursor']); ksort($query);
        $resources = new Resources($this->db, ['cursor_context' => Util::json(['engine-module', $code, bin2hex($this->c['admin_tenant_id']), bin2hex($this->c['admin_id']), $query])], new Validator());
        if (isset($_GET['cursor'])) { $after = $resources->decodeCursor($_GET['cursor'])['after']; $rows = array_values(array_filter($rows, static fn (array $r): bool => ($r['sort'] <=> $after) > 0)); }
        $limit = (int) ($_GET['limit'] ?? EngineApi::PAGE); $page = array_slice($rows, 0, $limit);
        return [$page, count($rows) > $limit ? $resources->encodeCursor(['after' => end($page)['sort'], 'exp' => time() + 900]) : null];
    }

    /** Diagnostico de una persona: el estado de su equipo en cada modulo que se mide por equipo. */
    public static function diagnosis(Database $db, array $c, AdminAccess $access, string $id): array
    {
        $access->user($id); $tenant = $c['tenant_id'];
        $device = $db->one("SELECT id FROM devices WHERE tenant_id=? AND user_id=? AND status='active' ORDER BY last_seen_at IS NULL,last_seen_at DESC,id LIMIT 1", [$tenant, $id]);
        $at = $db->one('SELECT MIN(calculated_at) v FROM module_health WHERE tenant_id=?', [$tenant])['v'];
        $rows = $device ? array_column($db->run('SELECT module,state,reason,amount,last_data_at FROM module_health_devices WHERE tenant_id=? AND device_id=?', [$tenant, $device['id']])->fetchAll(), null, 'module') : [];
        $data = [];
        foreach (EngineModules::LIST as $code => $def) {
            if (!isset($rows[$code])) { continue; }
            $r = $rows[$code];
            $data[] = ['code' => $code, 'name' => $def['name'], 'state' => $r['state'], 'reason' => $r['reason'], 'amount' => $r['amount'] === null ? null : (int) $r['amount'], 'last_data_at' => $r['last_data_at'] === null ? null : Util::time($r['last_data_at'])];
        }
        usort($data, static fn (array $a, array $b): int => self::DEVICE_ORDER[$a['state']] <=> self::DEVICE_ORDER[$b['state']]);
        return AdminApi::response(['user_id' => Util::id($id), 'device_id' => $device ? Util::id($device['id']) : null, 'calculated_at' => $at === null ? null : Util::time($at), 'stale' => $at !== null && strtotime($at . ' UTC') < time() - self::STALE_MINUTES * 60, 'data' => $data], 200, ['Cache-Control' => 'no-store']);
    }
}
