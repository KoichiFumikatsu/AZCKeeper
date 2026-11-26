<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Lo comun de las lecturas del motor (/engine/...): varias empresas a la vez, cada una con su permiso y alcance, con un
 * tope de segundos por consulta y paginas con cursor firmado.
 */
abstract class EngineReader
{
    /** Limites aprobados por el dueno el 2026-11-25: segundos por consulta y filas por pagina. */
    public const SECONDS = 10;
    public const PAGE = 50;

    public function __construct(protected Database $db, protected array $c, protected Request $r) {}

    /** Responde con el tope de segundos por consulta. devkeep es MariaDB (segundos); la base de pruebas, MySQL (milisegundos). */
    protected function limited(callable $read): array
    {
        [$limit, $value] = str_contains($this->db->one('SELECT VERSION() v')['v'], 'MariaDB') ? ['max_statement_time', self::SECONDS] : ['max_execution_time', self::SECONDS * 1000];
        $this->db->run("SET SESSION $limit=$value");
        try { return AdminApi::response($read(), 200, ['Cache-Control' => 'no-store']); }
        finally { $this->db->run("SET SESSION $limit=DEFAULT"); }
    }

    /** @return list<array> un contexto por empresa legible, con su acceso (access) y su nombre (tenant_name); $only la acota */
    protected function contexts(string $permission, string $operation, ?string $only = null): array
    {
        $out = [];
        foreach ((new AdminAuth($this->db, new RateLimiter()))->supervisorContexts($this->c) as $c) {
            if ($only !== null && $c['tenant_id'] !== $only) { continue; }
            try { $c['access'] = new AdminAccess($this->db, $c, $permission, $operation); }
            catch (ApiError $e) { if ($e->status !== 403) { throw $e; } continue; }
            $out[] = $c;
        }
        if ($only !== null && !$out) { throw new ApiError(404, 'resource_not_found'); }
        return $out;
    }

    /** La empresa pedida con tenant_id, o null si son todas. */
    protected static function only(): ?string { return isset($_GET['tenant_id']) ? Util::bin($_GET['tenant_id']) : null; }

    protected static function today(array $c): string { return (new \DateTimeImmutable('now', new \DateTimeZone($c['timezone'])))->format('Y-m-d'); }

    protected static function yesterday(array $c): string { return (new \DateTimeImmutable('yesterday', new \DateTimeZone($c['timezone'])))->format('Y-m-d'); }

    /** Medianoche local de hoy en UTC: «envio hoy» es haber tenido contacto desde esa hora. */
    protected static function midnight(array $c): string { return Util::sqlTime((new \DateTimeImmutable('today', new \DateTimeZone($c['timezone'])))->format('c')); }

    /** Pagina y cursor: guarda el orden de la ultima fila mostrada (no su lugar), firmado con la cuenta y los filtros. */
    protected function cut(array $rows, string ...$list): array
    {
        $query = $_GET; unset($query['cursor']); ksort($query);
        $resources = new Resources($this->db, ['cursor_context' => Util::json([...$list, bin2hex($this->c['admin_tenant_id']), bin2hex($this->c['admin_id']), $query])], new Validator());
        if (isset($_GET['cursor'])) {
            $after = $resources->decodeCursor($_GET['cursor'])['after'];
            $rows = array_values(array_filter($rows, static fn (array $r): bool => ($r['sort'] <=> $after) > 0));
        }
        $limit = (int) ($_GET['limit'] ?? self::PAGE); $page = array_slice($rows, 0, $limit);
        return [$page, count($rows) > $limit ? $resources->encodeCursor(['after' => end($page)['sort'], 'exp' => time() + 900]) : null];
    }

    /** La empresa que fallo se nombra en la respuesta; el registro solo lleva la operacion y el numero del error. */
    protected function failure(array $c, \PDOException $e): array
    {
        error_log('keeper engine_failed operation=' . $this->r->operation['operationId'] . ' driver=' . (int) ($e->errorInfo[1] ?? 0));
        return ['id' => Util::id($c['tenant_id']), 'name' => $c['tenant_name']];
    }
}
