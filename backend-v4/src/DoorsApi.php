<?php
declare(strict_types=1);
namespace Keeper;

// Puertas de la empresa (spec de integraciones §7): cada referencia del sistema de acceso (p. ej. el OID de uhppoted)
// se asocia a una sede. Solo las puertas de acceso al edificio cuentan para la presencia.
final class DoorsApi
{
    private const PASSES_LIMIT = 2000;
    private string $tenant;
    public function __construct(private Database $db, private array $c, private AdminAccess $access, private Request $r) { $this->tenant = $c['tenant_id']; }

    public function dispatch(string $op, ?string $id, ?object $b): array
    {
        // Llave del Portal (2026-11-26): firma, jefe y persona ven los pasos y el resumen diario de sus personas. El resto de
        // puertas, y estas mismas para las cuentas del panel, siguen siendo de alcance total.
        if (!(isset($this->c['portal_subject']) && in_array($op, ['listDoorPasses', 'getDoorDaily'], true))) { $this->access->requireFull(); }
        return match ($op) {
            'listDoors' => AdminApi::response(['data' => array_map(fn ($d) => $this->dto($d), $this->db->run('SELECT * FROM doors WHERE tenant_id=? ORDER BY name', [$this->tenant])->fetchAll())]),
            'createDoor' => $this->save(null, $b),
            'patchDoor' => $this->save($id, $b),
            'getDoorQuarantine' => $this->quarantine(),
            'listDoorPasses' => $this->passes(),
            'getDoorDaily' => $this->daily(),
            default => throw new ApiError(404, 'resource_not_found'),
        };
    }
    private function dto(array $d): array
    {
        return ['id' => Util::id($d['id']), 'name' => $d['name'], 'source_ref' => $d['source_ref'], 'site_id' => Util::id($d['site_id']), 'active' => (bool) $d['active'], 'counts_for_presence' => (bool) $d['counts_for_presence']];
    }
    private function save(?string $id, object $b): array
    {
        $old = $id === null ? null : $this->db->one('SELECT * FROM doors WHERE tenant_id=? AND id=? FOR UPDATE', [$this->tenant, $id]);
        if ($id !== null && !$old) { throw new ApiError(404, 'resource_not_found'); }
        $site = isset($b->site_id) ? Util::bin($b->site_id) : $old['site_id'];
        if (!$this->db->one("SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind='site'", [$this->tenant, $site])) { throw new ApiError(422, 'validation_failed', [], 'unknown_site'); }
        $values = ['name' => $b->name ?? $old['name'], 'site_id' => $site, 'active' => (int) ($b->active ?? $old['active'] ?? true), 'counts_for_presence' => (int) ($b->counts_for_presence ?? $old['counts_for_presence'] ?? true)];
        if ($old && $old['site_id'] !== $site && $this->db->one('SELECT id FROM check_ins WHERE tenant_id=? AND door_id=? LIMIT 1', [$this->tenant, $id])) {
            throw new ApiError(409, 'invalid_transition', [], 'door_has_history');
        }
        if ($id === null) {
            if ($this->db->one('SELECT id FROM doors WHERE tenant_id=? AND source_ref=?', [$this->tenant, $b->source_ref])) { throw new ApiError(409, 'invalid_transition', [], 'door_exists'); }
            $id = Util::bin(Util::uuid());
            $this->db->run('INSERT INTO doors (tenant_id,id,site_id,name,source_ref,active,counts_for_presence) VALUES (?,?,?,?,?,?,?)', [$this->tenant, $id, $site, $values['name'], $b->source_ref, $values['active'], $values['counts_for_presence']]);
        } else {
            $this->db->run('UPDATE doors SET name=?,site_id=?,active=?,counts_for_presence=? WHERE tenant_id=? AND id=?', [...array_values($values), $this->tenant, $id]);
        }
        (new Audit($this->db))->record($this->c, $this->r, $this->r->operation['operationId'], 'door', $id, array_keys(get_object_vars($b)));
        // Las entradas que esperaban esta puerta se emparejan ahora.
        (new DoorEvents($this->db))->rematch($this->tenant);
        return AdminApi::response($this->dto($this->db->one('SELECT * FROM doors WHERE tenant_id=? AND id=?', [$this->tenant, $id])), $this->r->method === 'POST' ? 201 : 200);
    }
    /** Dia local de la empresa pedido en ?date= (por defecto hoy): [dia, inicio UTC, fin UTC]. */
    private function window(): array
    {
        $zone = new \DateTimeZone($this->db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$this->tenant])['timezone'] ?? 'UTC');
        $day = (string) ($_GET['date'] ?? (new \DateTimeImmutable('now', $zone))->format('Y-m-d'));
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $zone);
        if (!$start || $start->format('Y-m-d') !== $day) { throw new ApiError(422, 'validation_failed', [], 'invalid_date'); }
        $utc = new \DateTimeZone('UTC');
        return [$day, $start->setTimezone($utc)->format('Y-m-d H:i:s'), $start->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }
    /**
     * Hechos del dia por persona (fichas de modulos §3, piloto 2026-11-13): primer y ultimo paso, cuantos, por que puertas y
     * si ese dia hubo actividad en el computador. Los totales son los indicadores del modulo. La llegada que usa Presencia
     * sale de /reports/presence (arrival_source): aqui no se repite esa regla.
     */
    private function daily(): array
    {
        [$day, $from, $to] = $this->window();
        [$scope, $scopeArgs] = $this->access->usersSql('u');
        $rows = $this->db->run("SELECT c.user_id,u.display_name,MIN(c.occurred_at) first_at,MAX(c.occurred_at) last_at,COUNT(*) n,
                EXISTS(SELECT 1 FROM episodes e WHERE e.tenant_id=? AND e.user_id=c.user_id AND e.started_at>=? AND e.started_at<?) computer
            FROM check_ins c JOIN users u ON u.tenant_id=c.tenant_id AND u.id=c.user_id
            WHERE c.tenant_id=? AND c.source='door' AND c.occurred_at>=? AND c.occurred_at<? AND $scope
            GROUP BY c.user_id,u.display_name ORDER BY first_at,u.display_name", [$this->tenant, $from, $to, $this->tenant, $from, $to, ...$scopeArgs])->fetchAll();
        // Puertas por persona, aparte: un nombre de puerta puede llevar cualquier caracter (sin separadores en GROUP_CONCAT).
        $names = [];
        foreach ($this->db->run("SELECT DISTINCT c.user_id,d.name FROM check_ins c JOIN doors d ON d.tenant_id=c.tenant_id AND d.id=c.door_id JOIN users u ON u.tenant_id=c.tenant_id AND u.id=c.user_id
            WHERE c.tenant_id=? AND c.source='door' AND c.occurred_at>=? AND c.occurred_at<? AND $scope ORDER BY d.name", [$this->tenant, $from, $to, ...$scopeArgs])->fetchAll() as $x) {
            $names[bin2hex($x['user_id'])][] = $x['name'];
        }
        $data = array_map(static fn ($r) => ['user_id' => Util::id($r['user_id']), 'display_name' => $r['display_name'], 'first_pass_at' => Util::time($r['first_at']),
            'last_pass_at' => Util::time($r['last_at']), 'passes' => (int) $r['n'], 'doors' => $names[bin2hex($r['user_id'])] ?? [], 'computer_activity' => (bool) $r['computer']], $rows);
        // Pasos sin persona: son de la empresa, no de las personas del alcance.
        $waiting = $this->access->full() ? (int) $this->db->one('SELECT COUNT(*) n FROM unmatched_check_ins WHERE tenant_id=? AND occurred_at>=? AND occurred_at<?', [$this->tenant, $from, $to])['n'] : 0;
        return AdminApi::response(['date' => $day, 'totals' => ['people' => count($data), 'door_only' => count(array_filter($data, static fn ($p) => !$p['computer_activity'])),
            'passes' => array_sum(array_column($data, 'passes')), 'waiting_passes' => $waiting], 'data' => $data]);
    }
    /** Pasos de un dia local de la empresa; no expone la cedula. */
    private function passes(): array
    {
        [$day, $from, $to] = $this->window();
        $sql = "SELECT c.id,c.occurred_at,c.direction,c.user_id,u.display_name,c.door_id,d.name door_name,c.site_id,s.name site_name FROM check_ins c
            JOIN users u ON u.tenant_id=c.tenant_id AND u.id=c.user_id
            JOIN doors d ON d.tenant_id=c.tenant_id AND d.id=c.door_id
            JOIN org_units s ON s.tenant_id=c.tenant_id AND s.id=c.site_id
            WHERE c.tenant_id=? AND c.source='door' AND c.occurred_at>=? AND c.occurred_at<?";
        $params = [$this->tenant, $from, $to];
        [$scope, $scopeArgs] = $this->access->usersSql('u'); $sql .= " AND $scope"; array_push($params, ...$scopeArgs);
        if (isset($_GET['door_id'])) { $sql .= ' AND c.door_id=?'; $params[] = Util::bin($_GET['door_id']); }
        $rows = $this->db->run($sql . ' ORDER BY c.occurred_at DESC,c.id LIMIT ' . (self::PASSES_LIMIT + 1), $params)->fetchAll();
        $data = array_map(static fn ($p) => ['id' => Util::id($p['id']), 'occurred_at' => Util::time($p['occurred_at']), 'direction' => $p['direction'], 'user_id' => Util::id($p['user_id']), 'display_name' => $p['display_name'],
            'door_id' => Util::id($p['door_id']), 'door_name' => $p['door_name'], 'site_id' => Util::id($p['site_id']), 'site_name' => $p['site_name']], array_slice($rows, 0, self::PASSES_LIMIT));
        return AdminApi::response(['date' => $day, 'truncated' => count($rows) > self::PASSES_LIMIT, 'data' => $data]);
    }
    private function quarantine(): array
    {
        $doors = array_map(static fn ($r) => ['door_ref' => $r['door_ref'], 'events' => (int) $r['n'], 'last_at' => Util::time($r['last_at'])],
            $this->db->run("SELECT door_ref,COUNT(*) n,MAX(occurred_at) last_at FROM unmatched_check_ins WHERE tenant_id=? AND reason='unknown_door' GROUP BY door_ref ORDER BY n DESC LIMIT 200", [$this->tenant])->fetchAll());
        $people = array_map(static fn ($r) => ['document_hint' => $r['document'] === null ? $r['person_external_id'] : '…' . substr($r['document'], -4), 'events' => (int) $r['n'], 'last_at' => Util::time($r['last_at'])],
            $this->db->run("SELECT document,person_external_id,COUNT(*) n,MAX(occurred_at) last_at FROM unmatched_check_ins WHERE tenant_id=? AND reason='unknown_person' GROUP BY document,data_source_id,person_external_id ORDER BY n DESC LIMIT 200", [$this->tenant])->fetchAll());
        return AdminApi::response(['unknown_doors' => $doors, 'unknown_people' => $people]);
    }
}
