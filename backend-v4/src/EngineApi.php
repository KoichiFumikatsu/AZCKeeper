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
    /** Limite aprobado por el dueno el 2026-11-25: segundos por consulta. */
    public const SECONDS = 10;

    public function __construct(private Database $db, private array $c, private Request $r) {}

    public function dispatch(string $op): array
    {
        // devkeep es MariaDB (segundos); la base de pruebas, MySQL (milisegundos).
        [$limit, $value] = str_contains($this->db->one('SELECT VERSION() v')['v'], 'MariaDB') ? ['max_statement_time', self::SECONDS] : ['max_execution_time', self::SECONDS * 1000];
        $this->db->run("SET SESSION $limit=$value");
        try {
            return AdminApi::response(match ($op) { 'getEngineCompanies' => $this->companies() }, 200, ['Cache-Control' => 'no-store']);
        } finally { $this->db->run("SET SESSION $limit=DEFAULT"); }
    }

    /** @return list<array> un contexto por empresa legible, con su acceso (access) y su nombre (tenant_name) */
    private function contexts(): array
    {
        $out = [];
        foreach ((new AdminAuth($this->db, new RateLimiter()))->supervisorContexts($this->c) as $c) {
            try { $c['access'] = new AdminAccess($this->db, $c, 'usuarios.ver', 'listUsers'); }
            catch (ApiError $e) { if ($e->status !== 403) { throw $e; } continue; }
            $out[] = $c;
        }
        return $out;
    }

    private static function today(array $c): string { return (new \DateTimeImmutable('now', new \DateTimeZone($c['timezone'])))->format('Y-m-d'); }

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
