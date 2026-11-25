<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Motor (docs/superpowers/specs/2026-11-25-keeper-motor-design.md): lecturas de varias empresas a la vez, solo GET. Cada
 * empresa se lee con su propio permiso y alcance (AdminAuth::supervisorContexts y AdminAccess). Si una no se puede leer,
 * las demas se muestran y esa se nombra en failed.
 */
final class EngineApi
{
    /** Limites aprobados por el dueno el 2026-11-25: segundos por consulta y filas por pagina. */
    public const SECONDS = 10;
    public const PAGE = 50;
    /** Uso fuera de horario de ayer desde el que se marca a la persona (decision del dueno 2026-11-25: 1 hora). */
    public const AFTER_HOURS = 3600;
    /** Orden de la lista: primero quien no envia datos. */
    private const ORDER = ['silent' => 0, 'no_device' => 1, 'sending' => 2];
    private const UNITS = ['firm', 'company', 'site', 'area', 'position'];

    public function __construct(private Database $db, private array $c, private Request $r) {}

    public function dispatch(string $op): array
    {
        // devkeep es MariaDB (segundos); la base de pruebas, MySQL (milisegundos).
        [$limit, $value] = str_contains($this->db->one('SELECT VERSION() v')['v'], 'MariaDB') ? ['max_statement_time', self::SECONDS] : ['max_execution_time', self::SECONDS * 1000];
        $this->db->run("SET SESSION $limit=$value");
        try {
            return AdminApi::response(match ($op) { 'getEngineCompanies' => $this->companies(), 'getEnginePeople' => $this->people() }, 200, ['Cache-Control' => 'no-store']);
        } finally { $this->db->run("SET SESSION $limit=DEFAULT"); }
    }

    /** @return list<array> un contexto por empresa legible, con su acceso (access) y su nombre (tenant_name); $only la acota */
    private function contexts(?string $only = null): array
    {
        $out = [];
        foreach ((new AdminAuth($this->db, new RateLimiter()))->supervisorContexts($this->c) as $c) {
            if ($only !== null && $c['tenant_id'] !== $only) { continue; }
            try { $c['access'] = new AdminAccess($this->db, $c, 'usuarios.ver', 'listUsers'); }
            catch (ApiError $e) { if ($e->status !== 403) { throw $e; } continue; }
            $out[] = $c;
        }
        if ($only !== null && !$out) { throw new ApiError(404, 'resource_not_found'); }
        return $out;
    }

    private static function today(array $c): string { return (new \DateTimeImmutable('now', new \DateTimeZone($c['timezone'])))->format('Y-m-d'); }

    private static function yesterday(array $c): string { return (new \DateTimeImmutable('yesterday', new \DateTimeZone($c['timezone'])))->format('Y-m-d'); }

    /** Medianoche local de hoy en UTC: «envio hoy» es haber tenido contacto desde esa hora. */
    private static function midnight(array $c): string { return Util::sqlTime((new \DateTimeImmutable('today', new \DateTimeZone($c['timezone'])))->format('c')); }

    private function companies(): array
    {
        $data = []; $failed = [];
        foreach ($this->contexts() as $c) {
            try {
                [$where, $args] = $c['access']->usersSql('u');
                $n = $this->db->one("SELECT COUNT(*) people,COALESCE(SUM(devices),0) devices,COALESCE(SUM(devices>0),0) with_device,COALESCE(SUM(seen>=?),0) sending
                    FROM (SELECT u.id,COUNT(d.id) devices,MAX(d.last_seen_at) seen FROM users u
                    LEFT JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active'
                    WHERE u.tenant_id=? AND u.status='active' AND $where GROUP BY u.id) x", [self::midnight($c), $c['tenant_id'], ...$args]);
                $firms = $this->units($c['tenant_id'], 'firm');
                $data[] = ['id' => Util::id($c['tenant_id']), 'name' => $c['tenant_name'], 'timezone' => $c['timezone'], 'today' => self::today($c),
                    'people' => (int) $n['people'], 'devices' => (int) $n['devices'], 'people_with_device' => (int) $n['with_device'], 'sending_today' => (int) $n['sending'],
                    'companies' => count($this->units($c['tenant_id'], 'company')),
                    'firms' => array_map(static fn (array $f): array => ['id' => Util::id($f['id']), 'name' => $f['name']], $firms)];
            } catch (\PDOException $e) { $failed[] = $this->failure($c, $e); }
        }
        return ['generated_at' => Util::now(), 'data' => $data, 'failed' => $failed];
    }

    private function people(): array
    {
        foreach (['firm_id', 'user_id'] as $k) { if (isset($_GET[$k]) && !isset($_GET['tenant_id'])) { throw new ApiError(422, 'validation_failed'); } }
        $rows = []; $failed = [];
        foreach ($this->contexts(isset($_GET['tenant_id']) ? Util::bin($_GET['tenant_id']) : null) as $c) {
            try { foreach ($this->roster($c) as $r) { $rows[] = $r + ['context' => $c, 'sort' => [self::ORDER[$r['state']], mb_strtolower($r['display_name'], 'UTF-8'), Util::id($r['id'])]]; } }
            catch (\PDOException $e) { $failed[] = $this->failure($c, $e); }
        }
        $counts = ['total' => count($rows), 'sending' => 0, 'silent' => 0, 'no_device' => 0, 'after_hours' => 0];
        foreach ($rows as $r) { $counts[$r['state']]++; $counts['after_hours'] += (int) ($r['after'] >= self::AFTER_HOURS); }
        if (isset($_GET['state'])) { $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['state'] === $_GET['state'])); }
        if (($_GET['after_hours'] ?? 'false') === 'true') { $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['after'] >= self::AFTER_HOURS)); }
        usort($rows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        [$page, $next] = $this->cut($rows);
        return ['generated_at' => Util::now(), 'counts' => $counts, 'data' => $this->enrich($page), 'next_cursor' => $next, 'failed' => $failed];
    }

    /** Personas activas del alcance con su equipo de contacto mas reciente: solo users, devices y org_units, sin episodios. */
    private function roster(array $c): array
    {
        [$where, $args] = $c['access']->usersSql('u');
        if (isset($_GET['firm_id'])) {
            $firm = Util::bin($_GET['firm_id']);
            if (!$this->db->one("SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind='firm'", [$c['tenant_id'], $firm])) { throw new ApiError(404, 'resource_not_found'); }
            $where .= ' AND u.firm_id=?'; $args[] = $firm;
        }
        if (isset($_GET['user_id'])) { $where .= ' AND u.id=?'; $args[] = Util::bin($_GET['user_id']); }
        if (trim($_GET['q'] ?? '') !== '') {
            $like = '%' . strtr(trim($_GET['q']), ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
            $where .= " AND (u.display_name LIKE ? ESCAPE '=' OR EXISTS (SELECT 1 FROM devices q WHERE q.tenant_id=u.tenant_id AND q.user_id=u.id AND q.status='active' AND q.hostname LIKE ? ESCAPE '='))";
            array_push($args, $like, $like);
        }
        $names = implode(',', array_map(static fn (string $k): string => "u.{$k}_id,(SELECT o.name FROM org_units o WHERE o.tenant_id=u.tenant_id AND o.id=u.{$k}_id) {$k}_name", self::UNITS));
        $rows = $this->db->run("SELECT u.id,u.display_name,$names,d.id device_id,d.hostname,d.agent_version,d.last_seen_at,COUNT(d.id) OVER (PARTITION BY u.id) devices,
                ROW_NUMBER() OVER (PARTITION BY u.id ORDER BY d.last_seen_at IS NULL,d.last_seen_at DESC,d.id) newest
            FROM users u LEFT JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active'
            WHERE u.tenant_id=? AND u.status='active' AND $where", [$c['tenant_id'], ...$args])->fetchAll();
        // Fuera de horario de ayer, como lo informa /users/{id}/activity: en un dia sin jornada (festivo, ausencia) todo lo es.
        $after = array_column($this->db->run('SELECT user_id,SUM(after_hours_active_seconds+IF(expected_seconds=0,work_hours_active_seconds+lunch_active_seconds,0)) seconds FROM day_summary WHERE tenant_id=? AND day=? GROUP BY user_id', [$c['tenant_id'], self::yesterday($c)])->fetchAll(), 'seconds', 'user_id');
        $midnight = self::midnight($c); $out = [];
        foreach ($rows as $r) {
            if ((int) $r['newest'] !== 1) { continue; }
            $r['after'] = isset($after[$r['id']]) ? (int) $after[$r['id']] : null;
            $r['state'] = $r['device_id'] === null ? 'no_device' : ($r['last_seen_at'] !== null && $r['last_seen_at'] >= $midnight ? 'sending' : 'silent');
            $out[] = $r;
        }
        return $out;
    }

    /** Solo las personas de la pagina: uso de hoy con las mismas filas de /users/{id}/activity, ultima puerta y endurecimiento. */
    private function enrich(array $page): array
    {
        $facts = [];
        foreach ($page as $r) {
            $f = &$facts[$r['context']['tenant_id']];
            $f['context'] = $r['context']; $f['users'][] = $r['id'];
            if ($r['device_id'] !== null) { $f['devices'][] = $r['device_id']; }
            unset($f);
        }
        foreach ($facts as $tenant => &$f) {
            $tenant = (string) $tenant; $today = self::today($f['context']); $next = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
            $marks = static fn (array $v): string => implode(',', array_fill(0, count($v), '?'));
            $f['today'] = array_column((new ActivityReports($this->db, $f['context'], $f['context']['access']))->readRows($today, $next, ['user_ids' => $f['users'], 'current_scope' => true]), null, 'user_id');
            $f['door'] = array_column($this->db->run('SELECT user_id,MAX(occurred_at) last_at FROM check_ins WHERE tenant_id=? AND source=\'door\' AND user_id IN (' . $marks($f['users']) . ') GROUP BY user_id', [$tenant, ...$f['users']])->fetchAll(), 'last_at', 'user_id');
            $f['hardening'] = isset($f['devices']) ? array_column($this->db->run('SELECT device_id,state,last_step FROM device_hardening_status WHERE tenant_id=? AND device_id IN (' . $marks($f['devices']) . ')', [$tenant, ...$f['devices']])->fetchAll(), null, 'device_id') : [];
        } unset($f);
        return array_map(fn (array $r): array => $this->personDto($r, $facts[$r['context']['tenant_id']]), $page);
    }

    private function personDto(array $r, array $f): array
    {
        $row = $f['today'][$r['id']] ?? null; $reported = (bool) ($row['reported'] ?? false); $hard = $f['hardening'][$r['device_id'] ?? ''] ?? null; $door = $f['door'][$r['id']] ?? null;
        $out = ['tenant_id' => Util::id($r['context']['tenant_id']), 'tenant_name' => $r['context']['tenant_name'], 'id' => Util::id($r['id']), 'display_name' => $r['display_name']];
        foreach (self::UNITS as $k) { $out[$k] = $r["{$k}_id"] === null || $r["{$k}_name"] === null ? null : ['id' => Util::id($r["{$k}_id"]), 'name' => $r["{$k}_name"]]; }
        return $out + ['state' => $r['state'],
            'device' => $r['device_id'] === null ? null : ['id' => Util::id($r['device_id']), 'hostname' => $r['hostname'], 'agent_version' => $r['agent_version'], 'last_seen_at' => $r['last_seen_at'] === null ? null : Util::time($r['last_seen_at'])],
            'devices' => (int) $r['devices'],
            'today' => ['day' => self::today($r['context']), 'reported' => $reported, 'active_seconds' => $reported ? (int) $row['active_seconds'] : null,
                'productivity_percent' => $row === null ? null : ProductivityFormula::percents($row)['productivity_percent']],
            'after_hours' => ['day' => self::yesterday($r['context']), 'seconds' => $r['after'], 'marked' => $r['after'] !== null && $r['after'] >= self::AFTER_HOURS],
            'last_door_at' => $door === null ? null : Util::time($door),
            'hardening' => $hard === null ? null : ['state' => $hard['state'], 'last_step' => PersonFunctions::step($hard['last_step'])]];
    }

    /** Pagina y cursor: guarda el orden de la ultima persona mostrada (no su lugar), firmado con la cuenta y los filtros. */
    private function cut(array $rows): array
    {
        $query = $_GET; unset($query['cursor']); ksort($query);
        $resources = new Resources($this->db, ['cursor_context' => Util::json(['engine', bin2hex($this->c['admin_tenant_id']), bin2hex($this->c['admin_id']), $query])], new Validator());
        if (isset($_GET['cursor'])) {
            $after = $resources->decodeCursor($_GET['cursor'])['after'];
            $rows = array_values(array_filter($rows, static fn (array $r): bool => ($r['sort'] <=> $after) > 0));
        }
        $limit = (int) ($_GET['limit'] ?? self::PAGE); $page = array_slice($rows, 0, $limit);
        return [$page, count($rows) > $limit ? $resources->encodeCursor(['after' => end($page)['sort'], 'exp' => time() + 900]) : null];
    }

    private function units(string $tenant, string $kind): array
    {
        return $this->db->run('SELECT id,name FROM org_units WHERE tenant_id=? AND kind=? AND deleted_at IS NULL AND active=TRUE AND placeholder=FALSE ORDER BY name,id', [$tenant, $kind])->fetchAll();
    }

    /** La empresa que fallo se nombra en la respuesta; el registro solo lleva la operacion y el numero del error. */
    private function failure(array $c, \PDOException $e): array
    {
        error_log('keeper engine_failed operation=' . $this->r->operation['operationId'] . ' driver=' . (int) ($e->errorInfo[1] ?? 0));
        return ['id' => Util::id($c['tenant_id']), 'name' => $c['tenant_name']];
    }
}
