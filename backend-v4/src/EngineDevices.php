<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Equipos del motor (fase 3): lista, solicitudes por aprobar y quien ha tenido un equipo. Solo lecturas; las fallas son las
 * que dejo EngineHealthWorker.
 */
final class EngineDevices extends EngineReader
{
    /** Segundos desde el ultimo contacto en los que un equipo esta conectado: los del panel (k3.js). */
    public const ONLINE = 300;
    /** Una falla es comun si la tiene mas de esta parte de los equipos activos de la empresa (limite aprobado el 2026-11-25). */
    public const COMMON = 0.5;
    private const SERIAL = "JSON_UNQUOTE(JSON_EXTRACT(d.specs,'$.serial_number'))";

    public function dispatch(string $op): array
    {
        return $this->limited(fn (): array => $op === 'getEngineDevices' ? $this->devices() : $this->requests());
    }

    private function devices(): array
    {
        foreach (['firm_id', 'device_id'] as $k) { if (isset($_GET[$k]) && !isset($_GET['tenant_id'])) { throw new ApiError(422, 'validation_failed'); } }
        $rows = []; $failed = []; $at = []; $days = [];
        foreach ($this->contexts('equipos.ver', 'listTenantDevices', self::only()) as $c) {
            try {
                [$list, $calculated, $silent] = $this->roster($c);
                $days[] = $silent; if ($calculated !== null) { $at[] = $calculated; }
                foreach ($list as $r) { $rows[] = $r + ['context' => $c]; }
            } catch (\PDOException $e) { $failed[] = $this->failure($c, $e); }
        }
        $counts = ['total' => count($rows), 'online' => 0, 'day' => 0, 'silent' => 0, 'rolled_back' => 0, 'lost' => 0, 'paused' => 0]; $versions = [];
        foreach ($rows as $r) {
            foreach (['online', 'day', 'silent', 'rolled_back', 'lost', 'paused'] as $k) { $counts[$k] += (int) $r['is'][$k]; }
            $versions[$r['agent_version']] = ($versions[$r['agent_version']] ?? 0) + 1;
        }
        $counts['pending_requests'] = $this->pending();
        uksort($versions, static fn (string|int $a, string|int $b): int => version_compare((string) $b, (string) $a));
        if (isset($_GET['filter'])) { $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['is'][$_GET['filter']])); }
        usort($rows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        [$page, $next] = $this->cut($rows, 'engine-devices');
        return ['generated_at' => Util::now(), 'calculated_at' => $at === [] ? null : Util::time(min($at)), 'silent_days' => $days === [] ? 7 : min($days), 'counts' => $counts,
            'versions' => array_map(static fn (string|int $v, int $n): array => ['version' => (string) $v, 'devices' => $n], array_keys($versions), $versions),
            'data' => $this->page($page), 'next_cursor' => $next, 'failed' => $failed];
    }

    /** @return array{0:list<array>,1:?string,2:int} equipos activos del alcance con sus fallas, hora del calculo y dias para «no envia» */
    private function roster(array $c): array
    {
        $t = $c['tenant_id']; [$where, $args] = $c['access']->usersSql('u');
        if (isset($_GET['firm_id'])) {
            $firm = Util::bin($_GET['firm_id']);
            if (!$this->db->one("SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind='firm'", [$t, $firm])) { throw new ApiError(404, 'resource_not_found'); }
            $where .= ' AND u.firm_id=?'; $args[] = $firm;
        }
        if (isset($_GET['device_id'])) { $where .= ' AND d.id=?'; $args[] = Util::bin($_GET['device_id']); }
        if (trim($_GET['q'] ?? '') !== '') {
            $like = '%' . strtr(trim($_GET['q']), ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
            $where .= " AND (d.hostname LIKE ? ESCAPE '=' OR d.asset_code LIKE ? ESCAPE '=' OR u.display_name LIKE ? ESCAPE '=')"; array_push($args, $like, $like, $like);
        }
        $silent = (int) ($this->db->one('SELECT install_coverage_heartbeat_days n FROM panel_settings WHERE tenant_id=?', [$t])['n'] ?? 7);
        $list = $this->db->run("SELECT d.id,d.hostname,d.asset_code,d.agent_version,d.last_seen_at,d.release_ring,d.release_pause_reason,d.lost_at,d.lost_reason,
                u.id user_id,u.display_name,u.firm_id,f.name firm_name,u.site_id,s.name site_name,TIMESTAMPDIFF(SECOND,d.last_seen_at,UTC_TIMESTAMP(6)) ago
            FROM devices d JOIN users u ON u.tenant_id=d.tenant_id AND u.id=d.user_id
            LEFT JOIN org_units f ON f.tenant_id=u.tenant_id AND f.id=u.firm_id LEFT JOIN org_units s ON s.tenant_id=u.tenant_id AND s.id=u.site_id
            WHERE d.tenant_id=? AND d.status='active' AND $where", [$t, ...$args])->fetchAll();
        // Lo comun se mide sobre toda la empresa, no sobre lo que se este filtrando.
        $fleet = (int) $this->db->one("SELECT COUNT(*) n FROM devices WHERE tenant_id=? AND status='active'", [$t])['n']; $failures = []; $many = [];
        foreach ($this->db->run("SELECT h.device_id,h.module,h.reason,h.amount FROM module_health_devices h JOIN devices d ON d.tenant_id=h.tenant_id AND d.id=h.device_id AND d.status='active' WHERE h.tenant_id=? AND h.state='failing'", [$t])->fetchAll() as $h) {
            if (!isset(EngineModules::LIST[$h['module']])) { continue; }
            $failures[$h['device_id']][] = $h; $many[$h['module']] = ($many[$h['module']] ?? 0) + 1;
        }
        $out = [];
        foreach ($list as $r) {
            $ago = $r['ago'] === null ? null : (int) $r['ago'];
            $r['state'] = $ago === null || $ago >= $silent * 86400 ? 'silent' : ($ago <= self::ONLINE ? 'online' : 'recent');
            $r['failures'] = []; $own = false; $rolled = false;
            foreach ($failures[$r['id']] ?? [] as $h) {
                $common = $many[$h['module']] > $fleet * self::COMMON; $own = $own || !$common; $rolled = $rolled || $h['reason'] === 'release_rolled_back';
                $r['failures'][] = ['module' => $h['module'], 'name' => EngineModules::LIST[$h['module']]['name'], 'reason' => $h['reason'], 'amount' => $h['amount'] === null ? null : (int) $h['amount'], 'common' => $common];
            }
            usort($r['failures'], static fn (array $a, array $b): int => [$a['common'], $a['name']] <=> [$b['common'], $b['name']]);
            $r['is'] = ['online' => $r['state'] === 'online', 'day' => $ago !== null && $ago < 86400, 'silent' => $r['state'] === 'silent', 'rolled_back' => $rolled, 'lost' => $r['lost_at'] !== null, 'paused' => $r['release_ring'] === 'pausado'];
            $r['sort'] = [$r['lost_at'] !== null ? 0 : ($r['state'] === 'silent' ? 1 : ($own ? 2 : 3)), mb_strtolower($r['hostname'], 'UTF-8'), Util::id($r['id'])];
            $out[] = $r;
        }
        return [$out, $this->db->one('SELECT MIN(calculated_at) v FROM module_health WHERE tenant_id=?', [$t])['v'], $silent];
    }

    /** Solo los equipos de la pagina: si su ultima politica publicada pide ubicacion. */
    private function page(array $rows): array
    {
        $location = [];
        foreach (array_unique(array_map(static fn (array $r): string => $r['context']['tenant_id'], $rows)) as $t) {
            $ids = array_column(array_filter($rows, static fn (array $r): bool => $r['context']['tenant_id'] === $t), 'id');
            foreach ($this->db->run('SELECT p.device_id,JSON_EXTRACT(p.document,\'$.location_tracking\') v FROM effective_policies p WHERE p.tenant_id=? AND p.device_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND p.policy_version=(SELECT MAX(x.policy_version) FROM effective_policies x WHERE x.tenant_id=p.tenant_id AND x.device_id=p.device_id)', [$t, ...$ids])->fetchAll() as $p) { $location[$p['device_id']] = $p['v'] === 'true'; }
        }
        $ref = static fn (?string $id, ?string $name): ?array => $id === null || $name === null ? null : ['id' => Util::id($id), 'name' => $name];
        $time = static fn (?string $v): ?string => $v === null ? null : Util::time($v);
        return array_map(static fn (array $r): array => ['tenant_id' => Util::id($r['context']['tenant_id']), 'tenant_name' => $r['context']['tenant_name'], 'id' => Util::id($r['id']), 'hostname' => $r['hostname'], 'asset_code' => $r['asset_code'],
            'agent_version' => $r['agent_version'], 'last_seen_at' => $time($r['last_seen_at']), 'state' => $r['state'], 'user' => ['id' => Util::id($r['user_id']), 'name' => $r['display_name']],
            'firm' => $ref($r['firm_id'], $r['firm_name']), 'site' => $ref($r['site_id'], $r['site_name']), 'release_ring' => $r['release_ring'], 'release_pause_reason' => $r['release_pause_reason'],
            'lost_at' => $time($r['lost_at']), 'lost_reason' => $r['lost_reason'], 'location_on' => $location[$r['id']] ?? false, 'failures' => $r['failures']], $rows);
    }

    /** Empresas donde la cuenta puede aprobar: equipos.enrolar con alcance total, como en /enrollments/requests. */
    private function approvers(): array
    {
        return array_values(array_filter($this->contexts('equipos.enrolar', 'listEnrollmentRequests'), static fn (array $c): bool => (self::only() === null || $c['tenant_id'] === self::only()) && $c['access']->full()));
    }

    private function pending(): ?int
    {
        $contexts = $this->approvers(); if ($contexts === []) { return null; }
        return array_sum(array_map(fn (array $c): int => (int) $this->db->one("SELECT COUNT(*) n FROM enrollment_requests WHERE tenant_id=? AND status='pending'", [$c['tenant_id']])['n'], $contexts));
    }

    private function requests(): array
    {
        $contexts = $this->approvers(); $status = $_GET['status'] ?? 'pending';
        if (self::only() !== null && $contexts === []) { throw new ApiError(404, 'resource_not_found'); }
        $rows = []; $failed = []; $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        foreach ($contexts as $c) {
            try {
                foreach ($this->db->run("SELECT status,COUNT(*) n FROM enrollment_requests WHERE tenant_id=? AND status IN ('pending','approved','rejected') GROUP BY status", [$c['tenant_id']])->fetchAll() as $n) { $counts[$n['status']] += (int) $n['n']; }
                foreach ($this->db->run('SELECT * FROM enrollment_requests WHERE tenant_id=? AND status=?', [$c['tenant_id'], $status])->fetchAll() as $r) { $rows[] = $r + ['context' => $c, 'sort' => [$r['created_at'], Util::id($r['id'])]]; }
            } catch (\PDOException $e) { $failed[] = $this->failure($c, $e); }
        }
        usort($rows, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        [$page, $next] = $this->cut($rows, 'engine-requests'); $intake = new DeviceIntake($this->db); $data = [];
        foreach ($page as $r) {
            $same = $r['serial_number'] === null ? [] : $this->db->run('SELECT d.id,d.hostname,d.last_seen_at,u.id user_id,u.display_name FROM devices d JOIN users u ON u.tenant_id=d.tenant_id AND u.id=d.user_id WHERE d.tenant_id=? AND d.status=\'active\' AND ' . self::SERIAL . '=? ORDER BY d.last_seen_at IS NULL,d.last_seen_at DESC,d.id', [$r['tenant_id'], $r['serial_number']])->fetchAll();
            // La misma condicion con la que DeviceIntake::ticket() recupera el equipo en vez de crear otro.
            $mine = array_filter($same, static fn (array $d): bool => $d['user_id'] === $r['suggested_user_id']);
            // La misma regla con la que DeviceIntake::handOver() pasa el equipo al aprobar: uno solo, de otra persona y callado
            // desde antes de la solicitud (lo formatearon). Si sigue conectandose es otro computador con la misma serie.
            $moves = $mine === [] && count($same) === 1 && $r['suggested_user_id'] !== null && ($same[0]['last_seen_at'] === null || $same[0]['last_seen_at'] < $r['created_at']);
            $data[] = ['tenant_id' => Util::id($r['tenant_id']), 'tenant_name' => $r['context']['tenant_name'],
                'same_device' => $same === [] ? null : ['id' => Util::id($same[0]['id']), 'hostname' => $same[0]['hostname'], 'user' => ['id' => Util::id($same[0]['user_id']), 'name' => $same[0]['display_name']], 'last_seen_at' => $same[0]['last_seen_at'] === null ? null : Util::time($same[0]['last_seen_at'])],
                'recovers' => count($mine) === 1, 'moves_device' => $moves] + $intake->requestDto($r);
        }
        return ['generated_at' => Util::now(), 'counts' => $counts, 'data' => $data, 'next_cursor' => $next, 'failed' => $failed];
    }

    /** Quien ha tenido un equipo, de lo mas reciente a lo mas viejo. Fuera del alcance de la cuenta, sin nombre. */
    public static function assignments(Database $db, array $c, AdminAccess $access, string $id): array
    {
        $d = $db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$c['tenant_id'], $id]);
        if (!$d) { throw new ApiError(404, 'resource_not_found'); }
        $access->user($d['user_id']); [$where, $args] = $access->usersSql('u');
        $rows = $db->run("SELECT a.starts_at,a.ends_at,a.reason,u.id user_id,u.display_name FROM device_assignments a LEFT JOIN users u ON u.tenant_id=a.tenant_id AND u.id=a.user_id AND $where
            WHERE a.tenant_id=? AND a.device_id=? ORDER BY a.starts_at DESC,a.id", [...$args, $c['tenant_id'], $id])->fetchAll();
        return AdminApi::response(['device_id' => Util::id($id), 'data' => array_map(static fn (array $r): array => ['user' => $r['user_id'] === null ? null : ['id' => Util::id($r['user_id']), 'name' => $r['display_name']],
            'starts_at' => Util::time($r['starts_at']), 'ends_at' => $r['ends_at'] === null ? null : Util::time($r['ends_at']), 'reason' => $r['reason'], 'origin' => $r['reason'] === 'enrollment' ? 'enrollment' : (str_starts_with($r['reason'], DeviceIntake::HANDOVER_REASON) ? 'handover' : 'panel')], $rows)], 200, ['Cache-Control' => 'no-store']);
    }
}
