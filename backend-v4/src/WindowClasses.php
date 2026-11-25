<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Como cuenta un programa o un sitio para una persona y quien lo decidio: el mismo orden del calculo
 * (ProductivityWorker::prepare). Si cambia alla cambia aqui; tests/engine.php compara los dos segundo por segundo.
 */
final class WindowClasses
{
    private array $company; private array $base; private array $area; private array $position;

    public function __construct(Database $db, string $tenant, ?string $area, ?string $position)
    {
        $load = static function (string $sql, array $args) use ($db): array {
            $out = [];
            foreach ($db->run($sql, $args)->fetchAll() as $r) { $out[self::key($r['process_name'])] = $r['category']; }
            return $out;
        };
        $this->company = $load('SELECT process_name,category FROM app_classification WHERE tenant_id=?', [$tenant]);
        $this->base = $load('SELECT process_name,category FROM app_classification WHERE tenant_id=?', [Util::bin(AdminAuth::PLATFORM)]);
        $this->area = $area === null ? [] : $load('SELECT process_name,category FROM app_classification_overrides WHERE tenant_id=? AND area_id=?', [$tenant, $area]);
        $this->position = $position === null ? [] : $load('SELECT process_name,category FROM app_classification_overrides WHERE tenant_id=? AND position_id=?', [$tenant, $position]);
    }

    /** Comparable como la compara la base: sin mayusculas ni tildes. */
    private static function key(string $name): string { return AccessScope::cityKey($name); }

    /** @return array{0:string,1:string} categoria y quien la decidio (position, area, company, base, browser o nobody) */
    public function of(string $process, ?string $site): array
    {
        $browser = self::key($process); $unknown = $site === Ingest::UNKNOWN_SITE;
        $key = $site === null || $unknown ? $browser : self::key('site:' . $site);
        if (($this->base[$key] ?? null) === 'system') { return ['system', 'base']; }
        $set = static fn (?string $v): ?string => $v === 'unclassified' ? null : $v;
        foreach (['position' => $this->position[$key] ?? null, 'area' => $this->area[$key] ?? null, 'company' => $set($this->company[$key] ?? null), 'base' => $set($this->base[$key] ?? null)] as $who => $v) {
            if ($v !== null) { return [$v, $unknown ? 'browser' : $who]; }
        }
        $v = $site === null ? null : $set($this->company[$browser] ?? null) ?? $set($this->base[$browser] ?? null);
        return $v === null ? ['unclassified', 'nobody'] : [$v, 'browser'];
    }
}
