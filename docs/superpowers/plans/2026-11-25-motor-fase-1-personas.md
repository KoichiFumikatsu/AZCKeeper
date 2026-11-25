# Motor de Keeper, fase 1: Personas y ficha. Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** abrir `/motor/`, ver todas las empresas, buscar a una persona y leer su ficha completa, sin diagnóstico ni controles.

**Architecture:** páginas sin herramientas de construcción en `public/motor/`, con la sesión y la API del panel actual. Tres lecturas nuevas (`/engine/companies`, `/engine/people`, `/users/{id}/functions` con `/users/{id}/delivery`) y un parámetro nuevo en `/users/{id}/windows`. Nada escribe y nada cambia en la base de datos.

**Tech Stack:** PHP 8.3, MariaDB 11.4, JavaScript de módulos sin librerías, OpenAPI exportado con `python tests/export-contract.py`, suite `tests/mysql-smoke.ps1`, Playwright con Firefox.

**Especificación:** `docs/superpowers/specs/2026-11-25-keeper-motor-design.md`. **Referencia visual:** `C:\Users\FumiWork\Documents\keeper-motor-prototipo\aprobado-2026-11-25.html` (MD5 `653c9f5c1ecdfeb27ff37b30bb5e84e9`); sus fuentes están en `src\` (en adelante, «proto»).

## Global Constraints

- Nada se publica en devkeep sin la frase literal del dueño. Sin push. Todo en la rama local `motor-1125`, worktree `C:\Users\FumiWork\Documents\AZCKeeper-motor`.
- Fase 1 sin migraciones y sin escrituras.
- Ninguna lectura usa `FOR UPDATE` ni `LOCK IN SHARE MODE`.
- Ninguna lectura nueva recorre `episodes`. La única que lo hace es `/users/{id}/windows`, que ya existe y es de una sola persona.
- Una ficha abre con 9 llamadas o menos (límite de la cuenta: 120 por minuto, ráfaga 30).
- Límites aprobados por el dueño: solo cuenta de plataforma, 10 s por consulta, 50 filas por página.
- Un cero nunca reemplaza a «sin datos»: `null` se pinta «Sin datos».
- Los números de actividad salen de las mismas funciones que usa el Portal.
- «Veces al frente» no se muestra.
- Textos en español, sin correos ni IP. Nunca se imprime el título de una ventana en un registro.
- Firefox es el navegador de prueba. Computador (1366×900) y 375 px, sin desbordes y con teclado.
- Commits con `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Diferencias con la especificación

| Punto | Especificación | Este plan | Motivo |
|---|---|---|---|
| Ventanas y cómo cuentan | «Existe: `/windows`» | `/windows` gana el parámetro `classes=true` | Hoy no dice cómo cuenta cada ventana ni quién lo decidió, y el prototipo lo muestra |
| Historial | Incluye registro del agente | Fase 1: asignaciones, órdenes y puertas. El registro del agente entra en la fase 3 | El registro del agente vive en Equipos, que es la fase 3 |
| Equipo: estado físico, One y cifrado | Dibujado | No se pinta hasta que exista el dato | Fase 7 o sin autorizar |

## Archivos

| Archivo | Qué hace |
|---|---|
| `backend-v4/src/EngineApi.php` (nuevo) | Empresas y personas de varias empresas. Solo GET |
| `backend-v4/src/PersonFunctions.php` (nuevo) | Alcance: qué tiene la persona, si funciona y quién lo decide |
| `backend-v4/src/PersonDelivery.php` (nuevo) | Qué se entrega al Portal de esa persona |
| `backend-v4/src/WindowClasses.php` (nuevo) | Cómo cuenta cada programa o sitio y quién lo decidió |
| `backend-v4/src/AdminAuth.php`, `AdminApi.php`, `Application.php`, `PanelActivity.php` (cambian) | Enrutan lo nuevo |
| `docs/architecture/openapi-v4.yaml`, `backend-v4/config/contract.json`, `tests/export-contract.py` (cambian) | Contrato |
| `backend-v4/public/motor/index.php` (nuevo), `public/index.php` (cambia) | Entrada y cabeceras |
| `backend-v4/public/assets/motor/{ruta,datos,piezas,personas,ficha}.js`, `motor.css` (nuevos) | Pantallas |
| `backend-v4/tests/engine.php` (nuevo), `tests/motor-panel.cjs` (nuevo), `tests/smoke.php` (cambia) | Pruebas |

---

### Task 1: lecturas de varias empresas por marca del contrato

**Files:** Modify `docs/architecture/openapi-v4.yaml` (operación `getSupervisorOverview`), `backend-v4/tests/export-contract.py:12`, `backend-v4/src/AdminAuth.php:57`, `backend-v4/src/AdminApi.php:18`, `backend-v4/src/Application.php:141`. Create `backend-v4/tests/engine.php`. Modify `backend-v4/tests/smoke.php:200`.

**Interfaces:**
- Produces: marca `x-multi-tenant: true` en el contrato. `AdminAuth::multiTenant(Request $r): bool`. `Application::READ_ONLY` (lista de operaciones que no compilan reglas pendientes).

- [ ] **Step 1: prueba que falla.** `tests/engine.php`:

```php
<?php
declare(strict_types=1);
use Keeper\{AccessScope,AdminAuth,Database,Portal,Util,Validator};

// Motor (fase 1): lecturas de varias empresas, alcance y entrega de una persona, y como cuenta cada ventana.
function engineContractTests(): void
{
    $v = new Validator(); $marked = [];
    foreach ($v->contract['paths'] as $path => $ops) { foreach ($ops as $method => $op) { if (is_array($op) && ($op['x-multi-tenant'] ?? false)) { $marked[$op['operationId']] = [$method, $path]; } } }
    check(isset($marked['getSupervisorOverview']), 'Supervisor is multi tenant by mark, not by name');
    foreach ($marked as $op => [$method, $path]) {
        check($method === 'get', "$op: a multi tenant operation only reads");
        if (str_starts_with($path, '/engine/')) {
            $o = $v->contract['paths'][$path]['get'];
            check(($o['x-platform-only'] ?? false) === true && $o['security'] === [['adminSession' => []]] && !Portal::allowed('GET', $path), "$op: platform only, never by the Portal");
        }
    }
    echo "PASS engine contract\n";
}
function engineTests(Database $db): void
{
    engineContractTests();
}
```

En `tests/smoke.php`, junto a `KEEPER_TEST_SITES_ONLY`:

```php
    if (getenv('KEEPER_TEST_ENGINE_ONLY')==='1') { engineTests($db); echo "ENGINE SMOKE PASS: $checks assertions\n"; exit(0); }
```

y `engineTests($db);` después de `supervisorTests($db);`. Cargar el archivo donde se cargan los demás (`require __DIR__.'/engine.php';`).

- [ ] **Step 2: verla fallar.** `KEEPER_TEST_ENGINE_ONLY=1 powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090`. Esperado: `FAIL: Supervisor is multi tenant by mark, not by name`.

- [ ] **Step 3: implementar.** En el YAML, dentro de `getSupervisorOverview`: `x-multi-tenant: true`. En `export-contract.py:12` agregar `"engine"` a `admin_roots`. En `AdminAuth`:

```php
    /** Lectura de varias empresas (marca x-multi-tenant del contrato): el contexto es el de la cuenta, no X-Tenant-ID. */
    public static function multiTenant(Request $r): bool { return $r->method === 'GET' && ($r->operation['x-multi-tenant'] ?? false) === true; }
```

y en `context()`: `$tenant = self::multiTenant($r) ? $s['tenant_id'] : (...)`. En `AdminApi::__construct`, la lista de la línea 18 queda:

```php
        if (AdminAuth::multiTenant($r) || in_array($r->operation['operationId'],['getMyAccess','getMe',...PanelNotifications::OPERATIONS],true)) { return; }
```

En `Application.php:141`, sacar la lista a constante y sumar las nuevas:

```php
    /** Lecturas que no aplican cambios de reglas pendientes: una pantalla que se mira no compila politicas. */
    private const READ_ONLY = ['getSupervisorOverview','getSupervisorPersonSummary','getMe','getMyAccess','getUserWindows','getUserTimeline','getUserDaySummary','getUserRules','getUserEffectivePlan','listUserEffectivePlans',
        'getEngineCompanies','getEnginePeople','getUserFunctions','getUserDelivery'];
```

- [ ] **Step 4: exportar y verla pasar.** `python tests/export-contract.py` y la prueba. Además `KEEPER_TEST_SUPERVISOR_ONLY=1` completo: Supervisor no cambia.
- [ ] **Step 5: commit** `Motor: lecturas de varias empresas por marca del contrato`.

---

### Task 2: `GET /engine/companies`

**Files:** Create `backend-v4/src/EngineApi.php`. Modify `AdminApi.php` (dispatch), YAML, `tests/engine.php`.

**Interfaces:**
- Produces: `EngineApi::__construct(Database $db, array $c, Request $r)`, `dispatch(string $op): array`. Respuesta: `{generated_at, data:[{id,name,timezone,today,people,devices,people_with_device,sending_today,companies,firms:[{id,name}]}], failed:[{id,name}]}`.

- [ ] **Step 1: prueba que falla.** En `tests/engine.php`:

```php
function engineCompaniesTests(Database $db): void
{
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db);
    // ag808 sin contacto desde ayer, jur808 sin equipo, juan inactivo.
    $db->run("UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND user_id=?", [$t, $o['ag808']['id']]);
    $db->run("UPDATE devices SET status='retired' WHERE tenant_id=? AND user_id=?", [$t, $o['jur808']['id']]);
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, $o['juan']['id']]);
    $body = expect(adminRequest($platform, 'GET', '/engine/companies'), 200, 'companies of the platform');
    $mine = array_values(array_filter($body['data'], fn ($x) => $x['id'] === $tid))[0] ?? null;
    $n = fn (string $sql): int => (int) $db->one($sql, [$t])['n'];
    $people = $n("SELECT COUNT(*) n FROM users WHERE tenant_id=? AND status='active'");
    $with = $n("SELECT COUNT(DISTINCT u.id) n FROM users u JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active' WHERE u.tenant_id=? AND u.status='active'");
    check($mine !== null && $mine['people'] === $people && $mine['people_with_device'] === $with && $mine['sending_today'] === $with - 1 && $with > 2,
        'people, with device and sending today ' . json_encode($mine));
    check(array_column($mine['firms'], 'id') === [Util::id($o['base']['firm_id'])] && $mine['companies'] === 2, 'firms and internal companies');
    check(!in_array(AdminAuth::PLATFORM, array_column($body['data'], 'id'), true) && $body['failed'] === [], 'the platform tenant is not a company');
    $db->run("UPDATE tenants SET archived_at=UTC_TIMESTAMP(6) WHERE tenant_id=?", [$t]);
    check(!in_array($tid, array_column(expect(adminRequest($platform, 'GET', '/engine/companies'), 200, 'archived')['data'], 'id'), true), 'an archived company is not listed');
    $db->run("UPDATE tenants SET archived_at=NULL WHERE tenant_id=?", [$t]);
    accessResetPreloginQuota();
    $client = accessAccount($db, $o, 'zafra', ['usuarios.ver', 'equipos.ver', 'reportes.ver'], AccessScope::all());
    check(adminRequest($client, 'GET', '/engine/companies')[0] === 403, 'a client account cannot read the engine');
}
```

- [ ] **Step 2: verla fallar** (`404 resource_not_found`).
- [ ] **Step 3: implementar.** `src/EngineApi.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Motor (fase 1): lecturas de varias empresas a la vez, solo GET. Cada empresa se lee con su propio permiso y alcance
 * (AdminAuth::supervisorContexts + AdminAccess); si una falla, las demas se muestran y esa se nombra en failed.
 */
final class EngineApi
{
    /** Limites aprobados por el dueno el 2026-11-25: segundos por consulta y filas por pagina. */
    public const SECONDS = 10;
    public const PAGE = 50;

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

    /** @return list<array> contextos con access y tenant_name; $only acota a una empresa (404 si no es de la cuenta) */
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
    /** Medianoche local de hoy, en UTC: «envio hoy» es haber tenido contacto desde esa hora. */
    private static function midnight(array $c): string { return Util::sqlTime((new \DateTimeImmutable('today', new \DateTimeZone($c['timezone'])))->format('c')); }

    private function companies(): array
    {
        $data = []; $failed = [];
        foreach ($this->contexts() as $c) {
            try {
                [$where, $args] = $c['access']->usersSql('u');
                $n = $this->db->one("SELECT COUNT(*) people,COALESCE(SUM(devices),0) devices,COALESCE(SUM(devices>0),0) with_device,COALESCE(SUM(seen>=?),0) sending
                    FROM (SELECT u.id,COUNT(d.id) devices,MAX(d.last_seen_at) seen FROM users u LEFT JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active'
                    WHERE u.tenant_id=? AND u.status='active' AND $where GROUP BY u.id) x", [self::midnight($c), $c['tenant_id'], ...$args]);
                $units = fn (string $kind): array => $this->db->run('SELECT id,name FROM org_units WHERE tenant_id=? AND kind=? AND deleted_at IS NULL AND active=TRUE AND placeholder=FALSE ORDER BY name,id', [$c['tenant_id'], $kind])->fetchAll();
                $data[] = ['id' => Util::id($c['tenant_id']), 'name' => $c['tenant_name'], 'timezone' => $c['timezone'], 'today' => self::today($c),
                    'people' => (int) $n['people'], 'devices' => (int) $n['devices'], 'people_with_device' => (int) $n['with_device'], 'sending_today' => (int) $n['sending'],
                    'companies' => count($units('company')), 'firms' => array_map(static fn (array $f): array => ['id' => Util::id($f['id']), 'name' => $f['name']], $units('firm'))];
            } catch (\PDOException $e) { $failed[] = $this->failure($c, $e); }
        }
        return ['generated_at' => Util::now(), 'data' => $data, 'failed' => $failed];
    }
    private function failure(array $c, \PDOException $e): array
    {
        error_log('keeper engine_failed operation=' . $this->r->operation['operationId'] . ' driver=' . (int) ($e->errorInfo[1] ?? 0));
        return ['id' => Util::id($c['tenant_id']), 'name' => $c['tenant_name']];
    }
}
```

En `AdminApi::handle`: `'getEngineCompanies','getEnginePeople'=>(new EngineApi($this->db,$this->c,$this->r))->dispatch($op),`. En el YAML, `/engine/companies` con `operationId: getEngineCompanies`, `x-permission: usuarios.ver`, `x-platform-only: true`, `x-multi-tenant: true`, `security: [adminSession]`, respuestas comunes y esquema `EngineCompanies` con todos los campos de arriba `required` y `additionalProperties: false`.

- [ ] **Step 4: verla pasar** y **Step 5: commit** `Motor: empresas de la cuenta`.

---

### Task 3: `GET /engine/people`

**Files:** Modify `EngineApi.php`, YAML, `tests/engine.php`.

**Interfaces:**
- Consumes: `EngineApi::contexts()`, `ActivityReports::readRows()`, `ProductivityFormula::percents()`.
- Produces: parámetros `tenant_id`, `firm_id` (exige `tenant_id`), `user_id` (exige `tenant_id`), `state` (`sending|silent|no_device`), `q` (hasta 120), `limit` (1 a 50), `cursor`. Respuesta: `{generated_at, counts:{total,sending,silent,no_device}, data:[EnginePerson], next_cursor, failed}`. `EnginePerson`: `{tenant_id,tenant_name,id,display_name,firm,company,site,area,position,state,device:{id,hostname,agent_version,last_seen_at}|null,devices,today:{day,reported,active_seconds,productivity_percent}|null,last_door_at,hardening:{state,last_step}|null}`; `firm`, `company`, `site`, `area` y `position` son `{id,name}` o `null`.

- [ ] **Step 1: pruebas que fallan.** Casos: (1) los tres estados y sus cuentas; (2) `q` busca por persona y por equipo, con `%` y `_` literales; (3) `firm_id` de otra empresa da 404; (4) `firm_id` o `user_id` sin `tenant_id` da 422; (5) 50 por página y la segunda página no repite; (6) una persona con dos equipos sale una vez, con el de contacto más reciente y `devices: 2`; (7) `today.reported=false` cuando no hay resumen del día, y entonces `active_seconds` es `null`; (8) `today.productivity_percent` es igual al de `/users/{id}/activity` del mismo día para cada persona de la página; (9) cuenta de cliente: 403.

```php
function enginePeopleTests(Database $db): void
{
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $admin = ['tenant' => $t] + $platform;
    $db->run("UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND user_id=?", [$t, $o['ag808']['id']]);
    $db->run("UPDATE devices SET status='retired' WHERE tenant_id=? AND user_id=?", [$t, $o['jur808']['id']]);
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,'PC-viejo','4.0','test','test',1024,'[]',UTC_TIMESTAMP(6)-INTERVAL 5 DAY)", [$t, Util::bin(Util::uuid()), $o['zafra']['id']]);
    $list = fn (string $q): array => expect(adminRequest($platform, 'GET', "/engine/people?tenant_id=$tid$q"), 200, "people $q");
    $all = $list(''); $by = array_column($all['data'], null, 'display_name');
    check([$by['ag808']['state'], $by['jur808']['state'], $by['bl1']['state']] === ['silent', 'no_device', 'sending'], 'states ' . json_encode(array_column($all['data'], 'state', 'display_name')));
    check($by['zafra']['devices'] === 2 && $by['zafra']['device']['hostname'] === 'PC-zafra', 'one row per person, newest device');
    check($all['counts']['total'] === count($all['data']) && array_sum(array_diff_key($all['counts'], ['total' => 1])) === $all['counts']['total'], 'counts add up');
    foreach (['sending', 'silent', 'no_device'] as $state) { check(count($list("&state=$state")['data']) === $all['counts'][$state], "filter $state"); }
    check(array_column($list('&q=PC-bl1')['data'], 'display_name') === ['bl1'] && $list('&q=' . rawurlencode('%'))['data'] === [] && $list('&q=' . rawurlencode('_'))['data'] === [], 'search by device, wildcards literal');
    check(adminRequest($platform, 'GET', '/engine/people?firm_id=' . Util::id($o['base']['firm_id']))[0] === 422 && adminRequest($platform, 'GET', '/engine/people?user_id=' . Util::id($o['bl1']['id']))[0] === 422, 'firm or person without company: 422');
    $other = secondTenant($db);
    check(adminRequest($platform, 'GET', "/engine/people?tenant_id=$tid&firm_id=" . Util::id($other['firm_id']))[0] === 404, 'firm of another company: 404');
    $one = $list('&user_id=' . Util::id($o['bl1']['id']));
    check(count($one['data']) === 1 && $one['data'][0]['site']['name'] === 'Tequendama' && $one['data'][0]['company']['name'] === 'BilingueLaw', 'one person with its place');
    $a = $list('&limit=3'); $b = $list('&limit=3&cursor=' . rawurlencode($a['next_cursor']));
    check(count($a['data']) === 3 && !array_intersect(array_column($a['data'], 'id'), array_column($b['data'], 'id')), 'second page does not repeat');
    foreach (array_slice($all['data'], 0, 4) as $p) {
        $day = $p['today']['day']; $next = (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
        $report = expect(adminRequest($admin, 'GET', "/users/{$p['id']}/activity?from=$day&to=$next"), 200, 'activity of the day')['totals'];
        check($p['today']['productivity_percent'] === $report['productivity_percent'] && ($p['today']['reported'] || $p['today']['active_seconds'] === null), 'same number as the person page: ' . $p['display_name']);
    }
    accessResetPreloginQuota();
    check(adminRequest(accessAccount($db, $o, 'bl1', ['usuarios.ver'], AccessScope::all()), 'GET', '/engine/people')[0] === 403, 'client account: 403');
}
```

- [ ] **Step 2: verlas fallar.**
- [ ] **Step 3: implementar** en `EngineApi`:

```php
    private function people(): array
    {
        foreach (['firm_id', 'user_id'] as $k) { if (isset($_GET[$k]) && !isset($_GET['tenant_id'])) { throw new ApiError(422, 'validation_failed'); } }
        $contexts = $this->contexts(isset($_GET['tenant_id']) ? Util::bin($_GET['tenant_id']) : null);
        $rows = []; $failed = []; $state = $_GET['state'] ?? null;
        foreach ($contexts as $c) {
            try { foreach ($this->roster($c) as $r) { $rows[] = $r + ['context' => $c]; } }
            catch (\PDOException $e) { $failed[] = $this->failure($c, $e); }
        }
        $counts = ['total' => count($rows), 'sending' => 0, 'silent' => 0, 'no_device' => 0];
        foreach ($rows as $r) { $counts[$r['state']]++; }
        if ($state !== null) { $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['state'] === $state)); }
        $order = ['silent' => 0, 'no_device' => 1, 'sending' => 2];
        usort($rows, static fn (array $a, array $b): int => [$order[$a['state']], mb_strtolower($a['display_name']), $a['id']] <=> [$order[$b['state']], mb_strtolower($b['display_name']), $b['id']]);
        [$page, $next] = $this->cut($rows);
        return ['generated_at' => Util::now(), 'counts' => $counts, 'data' => $this->enrich($page), 'next_cursor' => $next, 'failed' => $failed];
    }
    /** Personas activas del alcance con su equipo de contacto mas reciente. Sin episodios: solo users, devices y org_units. */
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
        $names = implode(',', array_map(static fn (string $k): string => "(SELECT o.name FROM org_units o WHERE o.tenant_id=u.tenant_id AND o.id=u.{$k}_id) {$k}_name", ['firm', 'company', 'site', 'area', 'position']));
        $midnight = self::midnight($c);
        $rows = $this->db->run("SELECT u.id,u.display_name,u.firm_id,u.company_id,u.site_id,u.area_id,u.position_id,$names,d.id device_id,d.hostname,d.agent_version,d.last_seen_at,
                COUNT(*) OVER (PARTITION BY u.id) n,ROW_NUMBER() OVER (PARTITION BY u.id ORDER BY d.last_seen_at IS NULL,d.last_seen_at DESC,d.id) k
            FROM users u LEFT JOIN devices d ON d.tenant_id=u.tenant_id AND d.user_id=u.id AND d.status='active'
            WHERE u.tenant_id=? AND u.status='active' AND $where", [$c['tenant_id'], ...$args])->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            if ((int) $r['k'] !== 1) { continue; }
            $r['devices'] = $r['device_id'] === null ? 0 : (int) $r['n'];
            $r['state'] = $r['device_id'] === null ? 'no_device' : ($r['last_seen_at'] !== null && $r['last_seen_at'] >= $midnight ? 'sending' : 'silent');
            $out[] = $r;
        }
        return $out;
    }
    /** Solo las personas de la pagina: uso de hoy con las funciones del panel, ultima puerta y endurecimiento. */
    private function enrich(array $page): array
    {
        $facts = [];
        foreach ($page as $r) { $facts[$r['context']['tenant_id']]['c'] = $r['context']; $facts[$r['context']['tenant_id']]['ids'][] = $r['id']; }
        foreach ($facts as $tenant => &$f) {
            $in = implode(',', array_fill(0, count($f['ids']), '?')); $today = self::today($f['c']); $next = (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
            $f['today'] = [];
            foreach ((new ActivityReports($this->db, $f['c'], $f['c']['access']))->readRows($today, $next, ['user_ids' => $f['ids'], 'current_scope' => true]) as $row) { $f['today'][$row['user_id']] = $row; }
            $f['door'] = array_column($this->db->run("SELECT user_id,MAX(occurred_at) at FROM check_ins WHERE tenant_id=? AND source='door' AND user_id IN ($in) GROUP BY user_id", [$tenant, ...$f['ids']])->fetchAll(), 'at', 'user_id');
            $f['hard'] = []; $devices = array_values(array_filter(array_column(array_filter($page, static fn (array $r): bool => $r['context']['tenant_id'] === $tenant), 'device_id')));
            if ($devices) { foreach ($this->db->run('SELECT device_id,state,last_step FROM device_hardening_status WHERE tenant_id=? AND device_id IN (' . implode(',', array_fill(0, count($devices), '?')) . ')', [$tenant, ...$devices])->fetchAll() as $h) { $f['hard'][$h['device_id']] = $h; } }
        } unset($f);
        return array_map(function (array $r) use ($facts): array {
            $f = $facts[$r['context']['tenant_id']]; $row = $f['today'][$r['id']] ?? null; $h = $f['hard'][$r['device_id'] ?? ''] ?? null; $door = $f['door'][$r['id']] ?? null;
            $unit = static fn (string $k): ?array => $r["{$k}_id"] === null || $r["{$k}_name"] === null ? null : ['id' => Util::id($r["{$k}_id"]), 'name' => $r["{$k}_name"]];
            return ['tenant_id' => Util::id($r['context']['tenant_id']), 'tenant_name' => $r['context']['tenant_name'], 'id' => Util::id($r['id']), 'display_name' => $r['display_name'],
                'firm' => $unit('firm'), 'company' => $unit('company'), 'site' => $unit('site'), 'area' => $unit('area'), 'position' => $unit('position'), 'state' => $r['state'],
                'device' => $r['device_id'] === null ? null : ['id' => Util::id($r['device_id']), 'hostname' => $r['hostname'], 'agent_version' => $r['agent_version'], 'last_seen_at' => $r['last_seen_at'] === null ? null : Util::time($r['last_seen_at'])],
                'devices' => $r['devices'], 'today' => ['day' => self::today($r['context']), 'reported' => (bool) ($row['reported'] ?? false),
                    'active_seconds' => ($row['reported'] ?? false) ? (int) $row['active_seconds'] : null,
                    'productivity_percent' => $row === null ? null : ProductivityFormula::percents($row)['productivity_percent']],
                'last_door_at' => $door === null ? null : Util::time($door), 'hardening' => $h === null ? null : ['state' => $h['state'], 'last_step' => $h['last_step'] === null ? null : (int) $h['last_step']]];
        }, $page);
    }
    /** Cursor firmado contra la cuenta y los filtros: la persona siguiente a la ultima mostrada. */
    private function cut(array $rows): array
    {
        $query = $_GET; unset($query['cursor']); ksort($query);
        $resources = new Resources($this->db, ['cursor_context' => Util::json([bin2hex($this->c['admin_tenant_id']), bin2hex($this->c['admin_id']), 'engine', $query])], new Validator());
        $limit = min(self::PAGE, max(1, (int) ($_GET['limit'] ?? self::PAGE))); $start = 0;
        if (isset($_GET['cursor'])) {
            $after = $resources->decodeCursor($_GET['cursor'])['after'];
            foreach ($rows as $i => $r) { if (Util::id($r['id']) === $after) { $start = $i + 1; break; } }
        }
        $page = array_slice($rows, $start, $limit); $more = $start + count($page) < count($rows);
        return [$page, $more ? $resources->encodeCursor(['after' => Util::id(end($page)['id']), 'exp' => time() + 900]) : null];
    }
```

`percents()` recibe las claves que arma `ActivityReports::metrics`; la prueba (8) exige que el número sea el de `/users/{id}/activity`. Si no coincide, se usa `metrics` (pasándola a pública), no otra fórmula.

- [ ] **Step 4: verlas pasar** y **Step 5: commit** `Motor: personas de todas las empresas`.
- [ ] **Step 6: medir en devkeep (solo lectura, con permiso del dueño si cambia algo):** `EXPLAIN` y tiempo de `roster` y de la consulta de empresas. Ya medido el 25 de noviembre, forma equivalente: 220 personas en 0,006 s, por índice.

---

### Task 4: `GET /users/{id}/functions` (alcance)

**Files:** Create `backend-v4/src/PersonFunctions.php`. Modify `AdminApi.php`, YAML, `tests/engine.php`.

**Interfaces:**
- Consumes: `EffectiveRules::dispatch('getUserRules', $id)`, `PersonPlans::effectivePlan/functions`, `Features::enabled`, `RoleRules::monitoring`, `ProtectionSummary::CONTROLS`.
- Produces: `{user_id, plan:{id,name}|null, monitoring, employment_status, boss:{id,name}|null, schedule:{id,name,timezone,start_local,end_local}|null, functions:[{code,name,state,decided_by,decided_name,reason,detail}]}`. `state`: `working|partial|inactive|failing`. `decided_by`: `client|plan|person|rule|agent|windows|admin|source|nobody`. `reason` es un código cerrado (lista de abajo); el texto en español lo pone `ficha.js`.

| Código | `reason` posibles, en orden de evaluación |
|---|---|
| Todas | `not_contracted` (client), `not_in_plan` (plan), `not_monitored` (person), `no_device` (agent) |
| `productividad`, `presencia`, `sitios` | `silent` (partial, agent), `ok` (working, plan) |
| `web`, `usb`, `descargas`, `instalaciones` | `no_rule` (inactive, nobody), `control_failed` (failing, windows), `control_unsupported` (failing, windows), `no_report` (partial, agent), `rule_pending` (partial, agent: versión reportada menor que la compilada), `applied` (working, rule) |
| `ubicacion` | `no_rule` (inactive, nobody), `on` (working, rule) |
| `endurecimiento` | `waiting_order` (inactive, admin), `step` (partial, admin), `done` (working, admin) |
| `comandos`, `borrado` | `ok` (working, plan) |
| `cumplimiento` | `ok` (working, plan) |
| `puertas` | `no_pass` (partial, source), `ok` (working, source) |
| `ausencias` | `none_received` (failing, source), `ok` (working, source) |

`no_device` no aplica a `puertas` ni a `ausencias`. `detail` es un objeto con lo que el texto necesita: `last_seen_at`, `plan_name`, `rule_scope`, `rule_target`, `control`, `last_step`, `last_at` (los que no apliquen, ausentes). Ningún campo trae títulos, códigos internos ni secretos.

- [ ] **Step 1: pruebas que fallan** (una por fila de la tabla): función no contratada; contratada y fuera del plan; persona excluida del monitoreo; sin equipo; equipo callado; regla de bloqueo web por sede aplicada (`decided_by=rule`, `rule_scope=site`, nombre de la sede); la misma con control `failed` y con `unsupported`; regla nueva que el equipo no ha recibido (`rule_pending`); endurecimiento en paso 4; puerta sin pasos y con un paso; persona de otra empresa 404; cuenta sin `usuarios.ver` 403; el estado de los controles sale del último reporte y no de uno viejo.
- [ ] **Step 2: verlas fallar.**
- [ ] **Step 3: implementar** `PersonFunctions` con un método por familia (`activity()`, `control()`, `location()`, `hardening()`, `orders()`, `doors()`, `absences()`), cada uno devuelve `[state, decided_by, decided_name, reason, detail]`. El armado común:

```php
    /** Lo que corta antes de mirar el equipo: contrato, plan, monitoreo y falta de equipo, en ese orden. */
    private function gate(string $code, array $f): ?array
    {
        if (!in_array($code, $f['contracted'], true)) { return ['inactive', 'client', null, 'not_contracted', []]; }
        if (Features::CATALOG[$code]['level'] === 'person' && !in_array($code, $f['plan_functions'], true)) { return ['inactive', 'plan', $f['plan']['name'] ?? null, 'not_in_plan', []]; }
        if (in_array($code, ['puertas', 'ausencias'], true)) { return null; }
        if ($f['monitoring'] === 'excluded') { return ['inactive', 'person', null, 'not_monitored', []]; }
        return $f['device'] === null ? ['inactive', 'agent', null, 'no_device', []] : null;
    }
    /** Control de equipo: la regla que gana dice quien lo decidio; el ultimo reporte del agente dice si se cumple. */
    private function control(string $key, array $f): array
    {
        $def = ProtectionSummary::CONTROLS[$key];
        $entry = null;
        foreach ($f['rules']['entries'] as $e) { if ($e['kind'] === $def['rule']) { $entry = $e; break; } }
        if ($entry === null) { return ['inactive', 'nobody', null, 'no_rule', []]; }
        $w = $entry['winners'][0]; $rule = ['rule_scope' => $w['scope'], 'rule_target' => $w['target_name']];
        $state = $f['controls'][$def['agent']]['state'] ?? null;
        if ($state === 'failed') { return ['failing', 'windows', null, 'control_failed', $rule + ['control' => $def['label']]]; }
        if ($state === 'unsupported') { return ['failing', 'windows', null, 'control_unsupported', $rule + ['control' => $def['label']]]; }
        if ($state === null) { return ['partial', 'agent', null, 'no_report', $rule]; }
        $up = true; foreach ($f['rules']['devices'] as $d) { if ($d['device_id'] === $f['device']['id']) { $up = $d['up_to_date']; } }
        return $up ? ['working', 'rule', $w['target_name'], 'applied', $rule] : ['partial', 'agent', null, 'rule_pending', $rule];
    }
```

`$f['rules']` es `json_decode((new EffectiveRules($db,$c,$access))->dispatch('getUserRules',$id)['json'], true)`; si responde 409 `policy_unresolvable`, los cuatro controles salen `partial`, `nobody`, `no_report`. `$f['controls']` es el último `security_reports` del equipo, por `control_id`. `x-permission: usuarios.ver`, `security: [adminSession]`, fuera del Portal.

- [ ] **Step 4: verlas pasar** y **Step 5: commit** `Motor: alcance de la persona`.

---

### Task 5: `GET /users/{id}/delivery` (entrega al Portal)

**Files:** Create `backend-v4/src/PersonDelivery.php`. Modify `AdminApi.php`, YAML, `tests/engine.php`.

**Interfaces:**
- Produces: `{user_id, data:[{code, route|null, state, reason, at|null}]}`. `state`: `delivered|no_data|missing|not_delivered`.

- [ ] **Step 1: pruebas que fallan.** Para cada fila con ruta y estado distinto de `not_delivered`, `Portal::allowed('GET', $ruta)` es verdadero; `GET /portal/v1/users/{id}/activity` con una cuenta de Portal real devuelve los mismos `totals` que el panel para esa persona (todos los campos, uno por uno); una persona sin equipo da `no_data` en actividad y `not_delivered` en equipo; `ausencias` da `missing` si la empresa nunca recibió una.

```php
    foreach ($body['data'] as $x) {
        check($x['state'] === 'not_delivered' ? ($x['route'] === null || !Portal::allowed('GET', $x['route'])) : Portal::allowed('GET', $x['route']), 'delivery row matches the Portal list: ' . $x['code']);
    }
```

- [ ] **Step 2: verlas fallar. Step 3: implementar.** Catálogo en código, una fila por dato:

```php
    private const ROWS = [
        ['activity', '/users/{id}/activity', 'device_data'], ['day', '/users/{id}/day-summary', 'device_data'], ['windows', '/users/{id}/windows', 'device_data'],
        ['timeline', '/users/{id}/timeline', 'device_data'], ['presence', '/reports/presence', 'device_data'], ['device', '/devices/{id}', 'device'],
        ['security', '/devices/{id}/security', 'security'], ['doors', '/doors/passes', 'door'], ['absences', '/absences', 'absence'],
        ['plan', '/users/{id}/effective-plan', 'always'], ['location', null, 'closed'], ['agent_log', null, 'closed'], ['returns', null, 'closed'],
    ];
    private function state(string $kind, array $f): array
    {
        return match ($kind) {
            'always' => ['delivered', 'now', null],
            'closed' => ['not_delivered', 'no_route', null],
            'device_data' => $f['device'] === null ? ['no_data', 'no_device', null] : ($f['sending'] ? ['delivered', 'every_10_min', $f['last_seen_at']] : ['no_data', 'silent', $f['last_seen_at']]),
            'device' => $f['device'] === null ? ['not_delivered', 'no_device', null] : ['delivered', 'now', $f['last_seen_at']],
            'security' => $f['report_at'] === null ? ['no_data', $f['device'] === null ? 'no_device' : 'no_report', null] : ['delivered', 'hourly', $f['report_at']],
            'door' => $f['door_at'] === null ? ['no_data', 'no_pass', null] : ['delivered', 'every_10_min', $f['door_at']],
            'absence' => $f['absences'] > 0 ? ['delivered', 'now', null] : ['missing', 'none_received', null],
        };
    }
```

La fila `device` sin equipo lleva `route: null` para cumplir la prueba. `$f['absences']` es `SELECT COUNT(*) FROM absences WHERE tenant_id=?` acotado a 1 fila (`LIMIT 1`).

- [ ] **Step 4: verlas pasar** y **Step 5: commit** `Motor: que se entrega al Portal`.

---

### Task 6: `/users/{id}/windows?classes=true`

**Files:** Create `backend-v4/src/WindowClasses.php`. Modify `PanelActivity.php`, YAML (`PersonWindow`: `category` y `category_source` opcionales; parámetro `classes` booleano), `tests/engine.php`.

**Interfaces:**
- Produces: `WindowClasses::__construct(Database $db, string $tenant, ?string $area, ?string $position)`, `of(string $process, ?string $site): array{0:string,1:string}`. Categoría: `productive|neutral|unproductive|unclassified|system`. Origen: `position|area|company|base|browser|nobody`.

- [ ] **Step 1: prueba que falla.** Para una persona con ventanas de los 8 casos (excepción por cargo, por área, empresa, base, sitio con clase, sitio sin clase que hereda del navegador, página sin reconocer y programa del sistema), la suma por categoría de `windows?classes=true` es igual a la de `episode_daily` que dejó `ProductivityWorker`, segundo por segundo. Sin `classes`, la respuesta es idéntica a la de hoy (mismo JSON). Por el Portal, `classes=true` también funciona, con su mismo permiso.
- [ ] **Step 2: verla fallar. Step 3: implementar:**

```php
/**
 * Como cuenta un programa o un sitio y quien lo decidio: el mismo orden que ProductivityWorker::prepare. Si cambia alla,
 * cambia aqui (tests/engine.php compara los dos segundo por segundo).
 */
final class WindowClasses
{
    private array $company; private array $base; private array $areas; private array $positions;
    public function __construct(Database $db, string $tenant, ?string $area, ?string $position)
    {
        $load = static fn (string $t): array => array_change_key_case(array_column($db->run('SELECT process_name,category FROM app_classification WHERE tenant_id=?', [$t])->fetchAll(), 'category', 'process_name'), CASE_LOWER);
        $over = static fn (string $col, ?string $id): array => $id === null ? [] : array_change_key_case(array_column($db->run("SELECT process_name,category FROM app_classification_overrides WHERE tenant_id=? AND $col=?", [$tenant, $id])->fetchAll(), 'category', 'process_name'), CASE_LOWER);
        $this->company = $load($tenant); $this->base = $load(Util::bin(AdminAuth::PLATFORM));
        $this->areas = $over('area_id', $area); $this->positions = $over('position_id', $position);
    }
    /** @return array{0:string,1:string} categoria y quien la decidio */
    public function of(string $process, ?string $site): array
    {
        $browser = strtolower($process); $unknown = $site === Ingest::UNKNOWN_SITE;
        $key = $site === null || $unknown ? $browser : mb_strtolower('site:' . $site, 'UTF-8');
        if (($this->base[$key] ?? null) === 'system') { return ['system', 'base']; }
        $set = static fn (?string $v): ?string => $v === 'unclassified' ? null : $v;
        foreach ([['position', $this->positions[$key] ?? null], ['area', $this->areas[$key] ?? null], ['company', $set($this->company[$key] ?? null)], ['base', $set($this->base[$key] ?? null)]] as [$who, $v]) {
            if ($v !== null) { return [$v, $unknown ? 'browser' : $who]; }
        }
        if ($site !== null && ($v = $set($this->company[$browser] ?? null) ?? $set($this->base[$browser] ?? null)) !== null) { return [$v, 'browser']; }
        return ['unclassified', 'nobody'];
    }
}
```

La comparación sin tildes ni mayúsculas la hace la base en el cálculo; la prueba incluye un sitio con tilde y otro con mayúsculas distintas para que esta clase no se separe de ella. Si falla, la clave se normaliza con `AccessScope::cityKey`.

En `PanelActivity`, al armar cada fila: `if (($_GET['classes']??'')==='true') { [$row['category'],$row['category_source']]=$classes->of($row['process_name'],$row['site']); }`.

- [ ] **Step 4: verla pasar** y **Step 5: commit** `Motor: como cuenta cada ventana`.

---

### Task 7: entrada `/motor/`

**Files:** Create `public/motor/index.php`, `public/assets/motor/{ruta,datos,piezas}.js`, `motor.css`. Modify `public/index.php` (rutas `/motor` → 308 `/motor/`, `/motor/` → `motor/index.php`; archivos `/assets/motor/`).

**Interfaces:**
- Produces: `datos.js` exporta `empresas()`, `personas(filtro)`, `persona(empresa, id)`, `actividad(empresa, id, desde, hasta)`, `dia(empresa, id, dia)`, `ventanas(empresa, id, desde, hasta)`, `alcance(empresa, id)`, `entrega(empresa, id)`, `equipo(empresa, id)`, `proteccion(empresa, id)`, `ordenes(empresa, id)`. Cada una llama una ruta y devuelve su JSON. `piezas.js` exporta `esc, marca, hm, reloj, fecha, fuente, vacio, error, cargando, tabla, mini`. `ruta.js` exporta `ir(ruta)` y lee `#/personas` y `#/p/{empresa}/{persona}`.

- [ ] **Step 1: prueba que falla** (`tests/motor-panel.cjs`, Playwright **Firefox**, con las rutas simuladas igual que `k3-panel.cjs`): `/motor/` sin sesión lleva a `/login.php`; con cuenta de cliente muestra «Tu cuenta todavía usa el panel actual» y un enlace a `/`; con plataforma abre Personas; cero errores en la consola y cero recursos bloqueados por la política de seguridad.
- [ ] **Step 2: verla fallar. Step 3: implementar.** `index.php` copia las cabeceras de `partials/layout-k3.php` (CSP con huella del `importmap`, `no-store`, `nosniff`, `frame-ancestors 'none'`) y arma el `importmap` con `assets/*.js` y `assets/motor/*.js`. El cuerpo es el de proto `index`: encabezado, menú con Personas (las demás secciones aparecen cuando su fase se publica), selector de empresa y de firma, `<main id="main" tabindex="-1">`. `motor.css` es proto `estilo.css` sin las reglas de pantallas que no están en esta fase. Sin `style=` en el HTML: la CSP no lo permite. Los anchos de barra del prototipo (`style="width:…"`) se ponen con `el.style.setProperty` desde JavaScript, que la CSP sí permite.
- `api.js` pide `X-Tenant-ID` salvo en Supervisor; se agrega el mismo permiso para `/engine/`:

```js
  const multiempresa = method === 'GET' && tenant === null && (path.split('?')[0] === '/reports/supervisor' || path.startsWith('/engine/'));
```

- [ ] **Step 4: verla pasar** y **Step 5: commit** `Motor: entrada`.

---

### Task 8: Personas

**Files:** Create `public/assets/motor/personas.js`. Modify `tests/motor-panel.cjs`.

**Interfaces:**
- Consumes: `datos.empresas()`, `datos.personas({tenant_id, firm_id, state, q, cursor})`.
- Produces: `abrir(ruta)`.

| Parte del prototipo (`personas.js`, `listaPersonas`) | De dónde sale |
|---|---|
| Tabla de empresas | `/engine/companies`; `devices`, `sending_today`, «N empresas internas, N firmas» |
| Selector de firma | `firms` de la empresa elegida |
| Filtros Todas, Envía datos, Su equipo no envía, Sin equipo | `counts` |
| Productividad y sin datos del último día | `/dashboard?from=ayer&to=hoy` de la empresa (ruta que ya usa el panel). Si `person_days_expected` es 0 (festivo o fin de semana), retrocede un día, hasta 5 |
| Hoy, N de N | `sending_today` de `people` |
| En uso hoy | `today.reported ? hm(active_seconds) : «Sin datos»`; productividad debajo |
| Último dato | `device.last_seen_at` |
| Endurecimiento | `hardening` |
| Qué revisar | Regla fija: sin equipo → «Instalar Keeper o marcar que no se monitorea»; callado más de 1 día → «Revisar el equipo»; si no, «Nada» |

- [ ] **Step 1: pruebas que fallan:** búsqueda con espera de 250 ms y una sola llamada; filtro por estado y por firma; cambiar de empresa limpia la firma; «Cargar más» con `next_cursor`; empresa en `failed` se nombra arriba; error de red ofrece reintentar; sin resultados ofrece quitar filtros; teclado y 375 px sin desborde (`document.documentElement.scrollWidth <= innerWidth`).
- [ ] **Step 2: verlas fallar. Step 3: implementar. Step 4: verlas pasar. Step 5: commit** `Motor: personas`.

---

### Task 9: ficha, primera mitad (encabezado, período, cifras, bloques, día por día, porcentajes)

**Files:** Create `public/assets/motor/ficha.js`. Modify `tests/motor-panel.cjs`.

| Parte del prototipo | De dónde sale |
|---|---|
| Nombre, estado, firma, cargo, sede, último dato, última puerta | `/engine/people?tenant_id&user_id` |
| Cifras: en uso, inactivo, bloqueado, en llamada, productividad, llegadas tarde | `activity.totals` (`active_seconds`, `idle_seconds`, `locked_seconds`, `call_seconds`, `productivity_percent`) y `data[].status === 'tarde'` |
| N días sin datos | `data[]` con `reported=false` y `expected_seconds>0` |
| Bloques del día | `day-summary.blocks` (`kind`, `start_at`, `end_at`, `active_seconds`) y `lunch` |
| Día por día | `activity.data[]`; día no laborable por `non_working_reason`; `null` como «Sin datos» |
| Porcentajes con su cuenta | `totals.workday_productive_seconds`, `workday_neutral_seconds`, `workday_expected_seconds`, `unclassified_seconds`, `window_active_seconds` |

- [ ] **Step 1: pruebas que fallan:** un día con `reported=false` dice «Sin datos» y no «0 min»; `locked_seconds: null` no dice «0 min»; los porcentajes pintados son los del JSON, sin volver a calcularlos; cambiar de período hace dos llamadas (actividad y ventanas) y no nueve; cada sección se carga sola y un 503 en una no tapa las demás.
- [ ] **Step 2 a 5:** fallar, implementar, pasar, commit `Motor: ficha, actividad`.

---

### Task 10: ficha, segunda mitad (ventanas, alcance, entrega, equipo, protección, datos, historial)

**Files:** Modify `ficha.js`, `tests/motor-panel.cjs`.

| Parte | De dónde sale |
|---|---|
| Ventanas y cómo cuentan | `windows?classes=true`, agrupadas por `app` o por `site`. «Quién lo configuró»: `position` «Cargo», `area` «Área», `company` «Empresa», `base` «Base de Keeper», `browser` «Su navegador», `nobody` «Nadie». Títulos solo si el JSON los trae |
| Aviso «por revisar» | Tiempo con `site = «Página sin reconocer»` o `category = unclassified` |
| Alcance | `/users/{id}/functions`; textos por `reason` en un objeto de `ficha.js` |
| Qué se entrega al Portal | `/users/{id}/delivery` |
| Equipo | `/devices/{id}`; lo que Keeper no lee (serie, disco con vida, batería) no se pinta |
| Protección | `/devices/{id}/security`; 404 se pinta «El equipo no ha enviado su primer reporte» |
| Datos de la persona | `functions` (plan, horario, jefe, contrato, monitoreo) y `/engine/people` (cargo, área, sede, firma) |
| Historial | `/devices/{id}/commands` (últimas 50), último contacto y última puerta |

- [ ] **Step 1: pruebas que fallan:** sin equipo se pinta «Esta persona no tiene ningún equipo en Keeper»; una `reason` desconocida se pinta como «Sin detalle» y no rompe la pantalla; los títulos no salen si el JSON no los trae; la ficha completa hace 9 llamadas o menos (se cuentan); 375 px sin desborde; índice de secciones con teclado.
- [ ] **Step 2 a 5:** fallar, implementar, pasar, commit `Motor: ficha completa`.

---

### Task 11: comprobar contra lo real y dejar listo para publicar

- [ ] **Step 1:** suite completa en `motor-1125` (`SMOKE PASS`), `node tests/motor-panel.cjs` en Firefox y Chromium, y `tests/k3-panel.cjs` sin cambios: el panel actual sigue igual.
- [ ] **Step 2:** capturas a 1366 y 375 px junto a las del prototipo, y enviarlas al dueño.
- [ ] **Step 3:** medir en devkeep, solo lectura: `EXPLAIN` y tiempo de cada consulta nueva, escritos aquí.
- [ ] **Step 4:** variante para devkeep (unir `motor-1125` con lo publicado), suite completa otra vez, lista de archivos y frase propuesta: «autorizo publicar en devkeep la fase 1 del motor».
- [ ] **Step 5, solo con la frase:** publicar, revisar 5xx y equipos sin sincronizar durante una hora, y comparar 10 personas al azar entre `/motor/` y el panel actual.

## Revisión del plan

- **Cobertura:** Entrar no cambia en esta fase (la sesión actual sirve; el login sin elegir cliente llega cuando el motor sea la puerta, fase 8). Personas, ficha, alcance y entrega tienen tarea. Diagnóstico (fase 2), controles (fase 4) y registro del agente (fase 3) quedan fuera a propósito.
- **Riesgo mayor:** que un número de la ficha no coincida con el del panel. Lo cubren las pruebas de las tareas 3, 5 y 6 y la comparación de 10 personas.
- **Para volver atrás:** quitar las dos rutas de `public/index.php`. Nada más depende de `/motor/`.
