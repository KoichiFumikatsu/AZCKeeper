<?php
declare(strict_types=1);
namespace Keeper;

// Clasificacion de aplicaciones y sitios (decision 2026-10-01). Tres niveles: base de la plataforma (vale para todas),
// la de la empresa (manda sobre la base) y excepciones por area o cargo (mandan sobre la empresa). Cambiar algo marca
// los ultimos 30 dias para recalcular: el cron de productividad los vuelve a calcular con la clasificacion nueva.
final class AppClassification
{
    public const CATEGORIES = ['productive', 'neutral', 'unproductive', 'unclassified', 'system'];
    /** Clave de la pagina sin reconocer (Ingest::UNKNOWN_SITE): cuenta como su navegador, nadie la puede clasificar aparte. */
    private const UNKNOWN_KEY = 'site:' . Ingest::UNKNOWN_SITE;
    /** Paginas por revisar (decision del dueno 2026-11-24): por privacidad, solo nombres de 3 o mas personas; hasta 100. */
    private const REVIEW_PEOPLE = 3;
    private const REVIEW_LIMIT = 100;
    private string $tenant; private string $platform;
    public function __construct(private Database $db, private array $c, private AdminAccess $access, private Request $r)
    {
        $this->tenant = $c['tenant_id']; $this->platform = Util::bin(AdminAuth::PLATFORM);
    }

    public function dispatch(string $op, ?string $id, ?object $b): array
    {
        $this->access->requireFull();
        return match ($op) {
            'getAppClassification' => $this->overview(),
            'putAppClassification' => $this->classify($b),
            'createAppClassificationOverride' => $this->override($b),
            'deleteAppClassificationOverride' => $this->deleteOverride($id),
            'createAppSite' => $this->site($b),
            default => throw new ApiError(404, 'resource_not_found'),
        };
    }

    private function overview(): array
    {
        $apps = [];
        $put = function (string $key, array $values) use (&$apps): void { $apps[$key] = ($apps[$key] ?? ['key' => $key, 'label' => null, 'base_category' => null, 'company_category' => null, 'active_seconds_30d' => 0, 'people_30d' => 0, 'overrides' => [], 'classifiable' => $key !== self::UNKNOWN_KEY]) + []; foreach ($values as $k => $v) { $apps[$key][$k] = $v; } };
        foreach ($this->db->run('SELECT process_name,category,label FROM app_classification WHERE tenant_id=?', [$this->platform])->fetchAll() as $r) { $put($r['process_name'], ['base_category' => $r['category'], 'label' => $r['label']]); }
        foreach ($this->db->run('SELECT process_name,category,label FROM app_classification WHERE tenant_id=?', [$this->tenant])->fetchAll() as $r) { $put($r['process_name'], ['company_category' => $r['category']] + ($r['label'] ? ['label' => $r['label']] : [])); }
        // Uso real de los ultimos 30 dias: lo que la gente usa aparece aunque nadie lo haya clasificado. Sale de app_usage_daily
        // (AppUsage: lo deja el calculo de productividad por fecha, persona y clave); sumarlo desde episodes tardaba 17 s en un
        // cliente de ~300 personas (2026-11-17). Misma clave, misma fecha (event_date) y mismo tope de 300 que esa consulta.
        foreach ($this->db->run('SELECT app_key k,SUM(active_seconds) a,COUNT(DISTINCT user_id) p FROM app_usage_daily WHERE tenant_id=? AND day>=UTC_DATE()-INTERVAL 30 DAY GROUP BY app_key ORDER BY a DESC LIMIT 300', [$this->tenant])->fetchAll() as $r) {
            $put($r['k'], ['active_seconds_30d' => (int) $r['a'], 'people_30d' => (int) $r['p']]);
        }
        foreach ($this->db->run('SELECT * FROM app_classification_overrides WHERE tenant_id=? ORDER BY process_name', [$this->tenant])->fetchAll() as $o) {
            $put($o['process_name'], []);
            $apps[$o['process_name']]['overrides'][] = ['id' => Util::id($o['id']), 'category' => $o['category'], 'area_id' => $o['area_id'] === null ? null : Util::id($o['area_id']), 'position_id' => $o['position_id'] === null ? null : Util::id($o['position_id'])];
        }
        // Nombre legible (AppNames, 2026-11-17): sin etiqueta propia, la que resuelve AppNames (catalogo sin distinguir
        // mayusculas, luego el diccionario). Un proceso desconocido sigue sin etiqueta (su clave ya es el proceso) y los
        // sitios no cambian (la clave site:<sitio> ya trae su nombre). Ni la clave ni las categorias cambian.
        $names = new AppNames($this->db, $this->tenant);
        foreach ($apps as &$a) { if ($a['label'] === null && !str_starts_with($a['key'], 'site:')) { $a['label'] = $names->label($a['key']); } } unset($a);
        if (isset($apps[self::UNKNOWN_KEY])) { $apps[self::UNKNOWN_KEY]['label'] = Ingest::UNKNOWN_SITE; }
        usort($apps, static fn ($a, $b) => $b['active_seconds_30d'] <=> $a['active_seconds_30d'] ?: strcmp($a['key'], $b['key']));
        $sites = array_map(fn ($s) => ['name' => $s['name'], 'pattern' => $s['pattern'], 'origin' => $s['tenant_id'] === $this->platform ? 'base' : 'company'],
            $this->db->run('SELECT * FROM app_sites WHERE tenant_id IN (?,?) AND active=TRUE ORDER BY name', [$this->tenant, $this->platform])->fetchAll());
        return AdminApi::response(['apps' => array_values($apps), 'sites' => $sites, 'pages_review' => $this->review()]);
    }

    /**
     * Paginas de navegador sin reconocer de los ultimos 7 dias (page_usage_daily, 0075), las de mas tiempo primero, y en
     * others la suma de todas las demas, sin nombre. null sin actividad.titulos_ver: el nombre sale del titulo de la ventana.
     */
    private function review(): ?array
    {
        if (!$this->access->has('actividad.titulos_ver')) { return null; }
        $rows = $this->db->run('SELECT page,a,p,COUNT(*) OVER () names,SUM(a) OVER () total FROM (SELECT page,SUM(active_seconds) a,COUNT(DISTINCT user_id) p FROM page_usage_daily
            WHERE tenant_id=? AND day>=UTC_DATE()-INTERVAL 7 DAY GROUP BY page) x ORDER BY p>=? DESC,a DESC,page LIMIT ?', [$this->tenant, self::REVIEW_PEOPLE, self::REVIEW_LIMIT])->fetchAll();
        $pages = array_map(static fn (array $r): array => ['name' => $r['page'], 'active_seconds' => (int) $r['a'], 'people' => (int) $r['p']],
            array_values(array_filter($rows, static fn (array $r): bool => (int) $r['p'] >= self::REVIEW_PEOPLE)));
        // Tiempo en navegador del mismo periodo: con sitio (solo lo tienen los navegadores) o el navegador solo.
        $browsers = [...Ingest::BROWSERS, ...array_map(static fn (string $b): string => "$b.exe", Ingest::BROWSERS)];
        $browser = $this->db->one("SELECT SUM(active_seconds) a FROM app_usage_daily WHERE tenant_id=? AND day>=UTC_DATE()-INTERVAL 7 DAY AND (app_key LIKE 'site:%' OR app_key IN (" . implode(',', array_fill(0, count($browsers), '?')) . '))', [$this->tenant, ...$browsers]);
        $total = (int) ($rows[0]['total'] ?? 0);
        return ['active_seconds' => $total, 'browser_seconds' => (int) $browser['a'], 'pages' => $pages,
            'others' => ['names' => (int) ($rows[0]['names'] ?? 0) - count($pages), 'active_seconds' => $total - array_sum(array_column($pages, 'active_seconds'))]];
    }

    /** La pagina sin reconocer no se clasifica; la misma comparacion de la base (sin mayusculas ni tildes). */
    private function reserved(string $value, string $reserved): void
    {
        if ($this->db->one('SELECT ?=? same', [trim($value), $reserved])['same']) { throw new ApiError(422, 'validation_failed', [], 'reserved_site'); }
    }

    private function dirty(): void
    {
        $this->db->run('INSERT INTO rollup_days (tenant_id,day) SELECT ?,d FROM (SELECT UTC_DATE()-INTERVAL n DAY d FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10 UNION SELECT 11 UNION SELECT 12 UNION SELECT 13 UNION SELECT 14 UNION SELECT 15 UNION SELECT 16 UNION SELECT 17 UNION SELECT 18 UNION SELECT 19 UNION SELECT 20 UNION SELECT 21 UNION SELECT 22 UNION SELECT 23 UNION SELECT 24 UNION SELECT 25 UNION SELECT 26 UNION SELECT 27 UNION SELECT 28 UNION SELECT 29 UNION SELECT 30) x) days ON DUPLICATE KEY UPDATE dirty=TRUE,input_revision=input_revision+1,finalized_at=NULL', [$this->tenant]);
    }
    private function audit(string $type, string $id, array $fields): void { (new Audit($this->db))->record($this->c, $this->r, $this->r->operation['operationId'], $type, $id, $fields); }

    /** Clasificacion de la empresa para una app o sitio; "unclassified" la quita (vuelve a la base). */
    private function classify(object $b): array
    {
        $this->reserved($b->key, self::UNKNOWN_KEY);
        // Sistema (0056: Keeper, pantalla de bloqueo) queda fuera de todas las medidas; solo la plataforma lo pone, en la base.
        if ($b->category === 'system' && $this->tenant !== $this->platform) { throw new ApiError(422, 'validation_failed', [], 'system_platform_only'); }
        if ($b->category === 'unclassified') { $this->db->run('DELETE FROM app_classification WHERE tenant_id=? AND process_name=?', [$this->tenant, $b->key]); }
        else {
            $this->db->run('INSERT INTO app_classification (tenant_id,id,process_name,category,label) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE category=VALUES(category),label=COALESCE(VALUES(label),label),version=version+1',
                [$this->tenant, Util::bin(Util::uuid()), $b->key, $b->category, $b->label ?? null]);
        }
        $this->dirty(); $this->audit('app_classification', substr(hash('sha256', $b->key, true), 0, 16), ['key', 'category']);
        return $this->overview();
    }
    private function override(object $b): array
    {
        $this->reserved($b->key, self::UNKNOWN_KEY);
        $area = $b->area_id === null ? null : Util::bin($b->area_id); $position = $b->position_id === null ? null : Util::bin($b->position_id);
        if (($area === null) === ($position === null)) { throw new ApiError(422, 'validation_failed', [], 'one_target'); }
        foreach ([['area', $area], ['position', $position]] as [$kind, $unit]) {
            if ($unit !== null && !$this->db->one('SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind=?', [$this->tenant, $unit, $kind])) { throw new ApiError(422, 'validation_failed', [], 'unknown_' . $kind); }
        }
        $old = $this->db->one('SELECT id FROM app_classification_overrides WHERE tenant_id=? AND process_name=? AND area_id<=>? AND position_id<=>?', [$this->tenant, $b->key, $area, $position]);
        if ($old) { $this->db->run('UPDATE app_classification_overrides SET category=? WHERE tenant_id=? AND id=?', [$b->category, $this->tenant, $old['id']]); $id = $old['id']; }
        else { $id = Util::bin(Util::uuid()); $this->db->run('INSERT INTO app_classification_overrides (tenant_id,id,process_name,category,area_id,position_id) VALUES (?,?,?,?,?,?)', [$this->tenant, $id, $b->key, $b->category, $area, $position]); }
        $this->dirty(); $this->audit('app_classification_override', $id, ['key', 'category', 'area_id', 'position_id']);
        return $this->overview();
    }
    private function deleteOverride(?string $id): array
    {
        if (!$this->db->one('SELECT id FROM app_classification_overrides WHERE tenant_id=? AND id=?', [$this->tenant, $id])) { throw new ApiError(404, 'resource_not_found'); }
        $this->db->run('DELETE FROM app_classification_overrides WHERE tenant_id=? AND id=?', [$this->tenant, $id]);
        $this->dirty(); $this->audit('app_classification_override', $id, ['deleted']);
        return $this->overview();
    }
    /** Sitio propio de la empresa (p. ej. el sistema de gestion de casos en el navegador). */
    private function site(object $b): array
    {
        $this->reserved($b->name, Ingest::UNKNOWN_SITE);
        $this->db->run('INSERT INTO app_sites (tenant_id,id,name,pattern) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE pattern=VALUES(pattern),active=TRUE', [$this->tenant, Util::bin(Util::uuid()), $b->name, $b->pattern]);
        if (isset($b->category) && $b->category !== 'unclassified') {
            $this->db->run('INSERT INTO app_classification (tenant_id,id,process_name,category,label) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE category=VALUES(category),label=VALUES(label)', [$this->tenant, Util::bin(Util::uuid()), 'site:' . $b->name, $b->category, $b->name]);
        }
        $this->audit('app_site', substr(hash('sha256', $b->name, true), 0, 16), ['name', 'pattern']);
        return $this->overview();
    }
}
