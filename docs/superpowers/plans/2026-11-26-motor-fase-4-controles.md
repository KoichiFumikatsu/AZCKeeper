# Motor de Keeper, fase 4: Controles. Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** bloquear y actuar sobre los equipos desde `/motor/`, por persona y por grupo (empresa, sede, área, firma o personas elegidas). El alcance «firma» se agrega entre el área y la persona.

**Architecture:** la fase se publica en tres partes, cada una con su frase.
- **A. Reglas y apagados por firma:** solo servidor, con la migración `0078`.
- **B. Controles de una persona y del equipo:** bloqueos, órdenes y «Dar de baja».
- **C. Controles de un grupo:** bloqueos por alcance y apagado o reinicio en grupo con el apagado programado, que ya existe.

Este documento trae la parte A con sus tareas paso a paso, y el diseño de B y C con las decisiones que el dueño tiene que aprobar. Los pasos de B y C se escriben después de esa aprobación, porque las decisiones los cambian.

**Tech Stack:** PHP 8.3, MariaDB 11.4 (pruebas en MySQL 8.4), JavaScript de módulos sin compilación, OpenAPI, Playwright con Firefox y Chromium.

**Especificación:** `docs/superpowers/specs/2026-11-25-keeper-motor-design.md`, secciones 4 («Controles») y 6 (fase 4). **Referencia visual:** `C:\Users\FumiWork\Documents\keeper-motor-prototipo\src\controles.js` (`controlesGlobal`, `controlesPersona`, `bloqueosPersona`, `ordenes`) y `src\plataforma.js` (`equipoUno`). Es igual a la copia aprobada `aprobado-2026-11-25.html`: la línea N de `controles.js` está en la N+974 del HTML.

## Decisiones (aprobadas por el dueño el 26 de noviembre: «apruebo las 8 decisiones»; la 5 confirmada aparte: «sí, pídela también para endurecer»)

| # | Decisión | Por qué | Qué cambia respecto a la especificación o al prototipo |
|---|---|---|---|
| 1 | **La firma no se nombra en la composición que reciben los agentes.** Sus reglas sí llegan y cuentan en la huella. El nivel «firma» se agrega a la lista del agente en la fase 7 (4.0.31). | Los agentes instalados leen los niveles con una lista cerrada: plataforma, empresa, sede, área, persona y equipo (`client-v4/src/Keeper.Shared/Policy/Policy.g.cs:175`, lectura estricta en `ProtocolJson.cs:17-20`). Un nivel nuevo les haría rechazar toda la política. | Nada que se vea. Sin esto, la fase 4 tendría que esperar a la 7. |
| 2 | **Sin «Aplicar reglas ahora».** | El agente no conoce la orden `refresh_policy` y la falla con `unsupported_command` (`client-v4/src/Keeper.Agent/Modules/Devices/CommandExecutor.cs:267`). Guardar una regla ya la recompila en el acto (`AdminApi::dirty()` y `Application.php:139-143`), y el equipo la trae en su próximo envío, unos 2 minutos (`Application.php:195`). | Se quita el botón del prototipo. El aviso al guardar dice «Llega en su próximo envío, unos 2 minutos». |
| 3 | **Reiniciar o apagar en grupo usa el apagado programado.** «Lo antes posible» crea uno de una vez para hoy. | Ya existe, está probado y tiene destinos por empresa, sede, área, persona y equipo (`PowerSchedules.php`). Espera 15 min sin uso, avisa 10 min antes y deja aplazar 60. Mandar una orden por equipo se choca con el límite de 30 llamadas seguidas (`AdminAuth.php:70`). Además, solo apaga o reinicia: bloquear o borrar en grupo queda imposible por construcción. | «Lo antes posible» no es inmediato: espera a que el equipo lleve 15 min sin uso. Necesita agente 4.0.30 o posterior: hoy 144 de 188 equipos [medido]. |
| 4 | **Con «Personas elegidas» solo se pueden reiniciar o apagar; los bloqueos no.** | Un bloqueo para varias personas tendría que escribir la excepción propia de cada una y pisaría las que ya tienen. Para un grupo están la sede, el área y la firma. | El prototipo deja bloquear a personas elegidas. |
| 5 | **«Endurecer Windows» pide la contraseña otra vez**, como hoy «Borrado remoto». El servidor lo exige. | Lo dibujó el prototipo aprobado («Pide tu contraseña otra vez» en las acciones delicadas). Hoy el servidor no lo pide para endurecer. | **Límite nuevo:** `Hardening.php`, en `/admin/devices/{id}/hardening/command`, responde 403 `reauth_required` sin contraseña reciente. El panel actual también la tendrá que pedir. |
| 6 | **«Dar de baja» en la ficha del equipo:** escribir el nombre del equipo y un motivo obligatorio, sin contraseña. | No está en el prototipo. Anula las llaves del equipo, que no vuelve sin otra inscripción (`AdminApi::closeDevice`). Hoy ninguna pantalla lo hace. El motivo cumple la regla 5 de la especificación. | Nuevo. `PATCH /devices/{id}` acepta `reason` y lo exige cuando cambia `status`. Los 3 registros repetidos (DESKTOP-CE2AR6P, ACT_1457, ACT-314) serán su primer uso, confirmándolo antes con el dueño. |
| 7 | **Se usan las rutas de reglas que ya existen** (`POST /policies`, `PATCH /policies/{id}`, `GET /users/{id}/rules`) y la misma excepción propia que edita el panel actual. | La política ya acepta los 4 tipos que aplica el agente, más el bloqueo de la hora y la ubicación (`AdminApi.php:1076-1080`). Si los dos paneles escriben en el mismo lugar, no se contradicen. | La especificación pedía `PUT /users/{id}/controls` y `POST /controls/apply`: no se crean. La única lectura nueva es `GET /engine/controls` (parte C). |
| 8 | **Sin «Últimos cambios» en la fase 4.** | En el prototipo eran datos inventados y no se podían deshacer. La auditoría ya guarda cada cambio con su antes y su después. | Se deja para la fase 6 (Plataforma, auditoría). |

## Lo que se midió en devkeep (26 de noviembre, solo lecturas)

- Reglas por nivel: 1 de plataforma, 1 de empresa, 7 de personas y 1 de un equipo. Ninguna por sede ni por área. `policy_assignments` tiene 10 filas.
- 44 firmas activas en Grupo AZC. 188 equipos activos, 144 con agente 4.0.30. Ningún apagado programado. 1 orden enviada en 30 días.
- Restricciones de `policy_assignments` en MariaDB: `policy_assignments_chk_1` (`area_kind`…, la de tipos), `policy_assignments_chk_2` (la de forma por alcance) y `policy_assignments_chk_3` (global solo en plataforma). El índice único sobre `scope_target` se llama `tenant_id`. La generación de `scope_target` es `coalesce(area_id,site_id,user_id,device_id,tenant_id)`.

## Global Constraints

- Nada se publica en devkeep sin la frase literal del dueño. La parte A lleva migración: su frase la nombra. Sin push. Rama local `motor-1125`, variante `motor-1125-devkeep`.
- Una lectura nunca bloquea a los equipos: sin `FOR UPDATE` en `GET` y sin recorrer `episodes`.
- Toda escritura que afecta a una persona pide motivo y queda en la auditoría.
- Bloquear y borrar un equipo se hace persona por persona, y el servidor lo exige.
- Un dato de una empresa nunca aparece en otra.
- En devkeep solo `SELECT`, con `READ UNCOMMITTED`, `max_statement_time=10` y `EXPLAIN` antes. Nunca imprimir cédulas.
- Cada commit termina con `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Pruebas, desde `backend-v4`:
  - Solo motor y firmas (unos 2 min): `KEEPER_TEST_ENGINE_ONLY=1 powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090`
  - Suite completa (unos 12 min): el mismo comando sin `KEEPER_TEST_ENGINE_ONLY`.
  - Contrato: `python tests/export-contract.py`.

---

## Parte A: reglas y apagados por firma

**Qué queda al publicarla:** una regla o un apagado programado se puede apuntar a una firma, con `target_type` o `kind` igual a `firm`. La firma le gana al área y le pierde a la persona. La ficha explica «la firma <nombre>». Todavía no hay pantalla nueva: la pone la parte C.

| Archivo | Qué cambia |
|---|---|
| `backend-v4/migrations/0078_firm_scope.sql` (nuevo) | Alcance `firm` en `policy_assignments` y tipo `firm` en `power_schedule_targets` |
| `backend-v4/src/PolicyComposer.php` | `SCOPES` con `firm`. La composición del agente no lo nombra |
| `backend-v4/src/PolicyCompiler.php:155` | La consulta de reglas del equipo incluye la firma de la persona |
| `backend-v4/src/AdminApi.php` (1039-1045, 1094, 400, 436) | Destino `firm` al guardar. Una firma con reglas no se borra |
| `backend-v4/src/AdminAccess.php:90-96` | Una firma solo la toca quien tiene alcance total (hoy daría error 500) |
| `backend-v4/src/EffectiveRules.php:84` | Nombre de la firma en la explicación |
| `backend-v4/src/PowerSchedules.php` (10, 86, 222-225, 277-280) | Destino `firm` |
| `docs/architecture/openapi-v4.yaml`, `backend-v4/config/contract.json` | `firm` en 6 listas |
| `backend-v4/public/assets/policy-rules.js:115-123`, `backend-v4/public/assets/k3.js:3426,3448` | El panel actual muestra «la firma …» en vez de un hueco |
| `backend-v4/POLICY-COMPILER.md:7` | Ya no dice que no hay alcance por firma |
| `backend-v4/tests/firm-rules.php` (nuevo), `backend-v4/tests/smoke.php` | Pruebas |

### Task A1: Migración 0078

**Files:**
- Create: `backend-v4/migrations/0078_firm_scope.sql`
- Create: `backend-v4/tests/firm-rules.php`
- Modify: `backend-v4/tests/smoke.php` (cargar el archivo y llamar `firmRulesTests($db)` en la vuelta del motor y en la completa)

**Interfaces:**
- Produces: columnas `policy_assignments.firm_id BINARY(16) NULL` y `policy_assignments.firm_kind` (siempre `'firm'`). `scope` acepta `'firm'`. `scope_target = COALESCE(area_id,site_id,firm_id,user_id,device_id,tenant_id)`. Índice único `policy_assignments_target`. Restricciones con nombre `policy_assignments_kinds` y `policy_assignments_shape`. `power_schedule_targets.kind` acepta `'firm'`. Función de prueba `firmRulesTests(Database $db): void`, que llama a las de cada tarea.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `backend-v4/tests/firm-rules.php`:

```php
<?php
declare(strict_types=1);
use Keeper\{Database,PolicyCompiler,PolicyComposer,Util};

// Reglas y apagados por firma (fase 4, parte A, plan 2026-11-26): la firma va entre el area y la persona.

function firmRulesTests(Database $db): void
{
    firmSchemaTests($db);
}

function firmSchemaTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $policy = compilerPublish($db, $t, [compilerRule('deny', ['*'], 0, 'usb')]);
    $id = Util::bin(Util::uuid());
    $db->run("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id) VALUES (?,?,?,1,'firm',?)", [$t, $id, $policy, $a['firm_id']]);
    check($db->one('SELECT scope_target FROM policy_assignments WHERE tenant_id=? AND id=?', [$t, $id])['scope_target'] === $a['firm_id'], 'a firm rule targets its firm');
    $fails = function (string $sql, array $args) use ($db): bool { try { $db->run($sql, $args); return false; } catch (\PDOException) { return true; } };
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,priority) VALUES (?,?,?,1,'firm',1)", [$t, Util::bin(Util::uuid()), $policy]), 'a firm rule needs its firm');
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id,priority) VALUES (?,?,?,1,'firm',?,2)", [$t, Util::bin(Util::uuid()), $policy, $a['site_id']]), 'a site is not a firm');
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,site_id,firm_id,priority) VALUES (?,?,?,1,'site',?,?,3)", [$t, Util::bin(Util::uuid()), $policy, $a['site_id'], $a['firm_id']]), 'a site rule carries no firm');
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id) VALUES (?,?,?,1,'firm',?)", [$t, Util::bin(Util::uuid()), $policy, $a['firm_id']]), 'one rule per firm and priority');
    echo 'PASS firm schema (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En `backend-v4/tests/smoke.php`:
- Debajo de `require __DIR__ . '/engine-handover.php';`, agregar `require __DIR__ . '/firm-rules.php';`.
- En la línea de `KEEPER_TEST_ENGINE_ONLY`, cambiar `portalExternalIdTests($db); engineHealthTests($db);` por `portalExternalIdTests($db); firmRulesTests($db); engineHealthTests($db);`.
- En la vuelta completa, cambiar `engineTests($db); engineDeviceTests($db);` por `engineTests($db); engineDeviceTests($db); firmRulesTests($db);`.

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor.
Expected: se detiene en `firmSchemaTests` con `PDOException`: `Unknown column 'firm_id'`.

- [ ] **Step 3: Escribir la migración**

`backend-v4/migrations/0078_firm_scope.sql`:

```sql
-- Reglas y apagados por firma (fase 4 del motor, decision del dueno 2026-11-25): la firma va entre el area y la persona.
-- Las restricciones y el indice unico los nombro el motor de la base al crearlos (MySQL y MariaDB les ponen nombres
-- distintos): se buscan por su texto y se reemplazan por unos con nombre, como en 0035.

-- 1) Indice unico sobre scope_target: hay que soltarlo para rehacer la columna generada.
SET @pa_idx = (SELECT index_name FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'policy_assignments' AND column_name = 'scope_target' AND non_unique = 0 LIMIT 1);
SET @pa_sql = IF(@pa_idx IS NULL, 'DO 0', CONCAT('ALTER TABLE policy_assignments DROP INDEX `', @pa_idx, '`'));
PREPARE pa_stmt FROM @pa_sql; EXECUTE pa_stmt; DEALLOCATE PREPARE pa_stmt;

-- 2) CHECK de tipos (area_kind/site_kind/priority).
SET @pa_kinds = (SELECT c.constraint_name FROM information_schema.table_constraints c
  JOIN information_schema.check_constraints k ON k.constraint_schema = c.constraint_schema AND k.constraint_name = c.constraint_name
  WHERE c.table_schema = DATABASE() AND c.table_name = 'policy_assignments' AND c.constraint_type = 'CHECK'
    AND k.check_clause LIKE '%area_kind%' LIMIT 1);
SET @pa_sql = IF(@pa_kinds IS NULL, 'DO 0', CONCAT('ALTER TABLE policy_assignments DROP CONSTRAINT `', @pa_kinds, '`'));
PREPARE pa_stmt FROM @pa_sql; EXECUTE pa_stmt; DEALLOCATE PREPARE pa_stmt;

-- 3) CHECK de forma por alcance (nombra user_id y device_id; el de global solo nombra tenant_id).
SET @pa_shape = (SELECT c.constraint_name FROM information_schema.table_constraints c
  JOIN information_schema.check_constraints k ON k.constraint_schema = c.constraint_schema AND k.constraint_name = c.constraint_name
  WHERE c.table_schema = DATABASE() AND c.table_name = 'policy_assignments' AND c.constraint_type = 'CHECK'
    AND k.check_clause LIKE '%user_id%' AND k.check_clause LIKE '%device_id%' LIMIT 1);
SET @pa_sql = IF(@pa_shape IS NULL, 'DO 0', CONCAT('ALTER TABLE policy_assignments DROP CONSTRAINT `', @pa_shape, '`'));
PREPARE pa_stmt FROM @pa_sql; EXECUTE pa_stmt; DEALLOCATE PREPARE pa_stmt;

-- 4) Columnas de la firma y alcance nuevo.
ALTER TABLE policy_assignments
  DROP COLUMN scope_target,
  MODIFY scope ENUM('global','tenant','area','site','firm','user','device') NOT NULL,
  ADD COLUMN firm_id BINARY(16) NULL AFTER site_kind,
  ADD COLUMN firm_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'firm' AFTER firm_id;

-- 5) La columna generada, su indice unico y las restricciones, ahora con la firma y con nombre.
ALTER TABLE policy_assignments
  ADD COLUMN scope_target BINARY(16) GENERATED ALWAYS AS (COALESCE(area_id,site_id,firm_id,user_id,device_id,tenant_id)) STORED AFTER enabled,
  ADD UNIQUE KEY policy_assignments_target (tenant_id, scope, scope_target, priority),
  ADD CONSTRAINT policy_assignments_firm FOREIGN KEY (tenant_id, firm_id, firm_kind) REFERENCES org_units (tenant_id, id, kind),
  ADD CONSTRAINT policy_assignments_kinds CHECK (area_kind = 'area' AND site_kind = 'site' AND firm_kind = 'firm' AND priority <= 10000),
  ADD CONSTRAINT policy_assignments_shape CHECK (
    (scope IN ('global','tenant') AND area_id IS NULL AND site_id IS NULL AND firm_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'area' AND area_id IS NOT NULL AND site_id IS NULL AND firm_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'site' AND site_id IS NOT NULL AND area_id IS NULL AND firm_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'firm' AND firm_id IS NOT NULL AND area_id IS NULL AND site_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'user' AND user_id IS NOT NULL AND area_id IS NULL AND site_id IS NULL AND firm_id IS NULL AND device_id IS NULL)
    OR (scope = 'device' AND device_id IS NOT NULL AND area_id IS NULL AND site_id IS NULL AND firm_id IS NULL AND user_id IS NULL));

-- 6) Apagado programado por firma.
ALTER TABLE power_schedule_targets MODIFY kind ENUM('tenant','site','area','firm','user','device') NOT NULL;
```

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor. Las migraciones corren desde cero en la base de prueba.
Expected: `APPLIED 0078_firm_scope.sql`, `PASS firm schema (...)` y `ENGINE SMOKE PASS`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/migrations/0078_firm_scope.sql backend-v4/tests/firm-rules.php backend-v4/tests/smoke.php
git commit -m "Migracion 0078: alcance por firma en reglas y apagados programados

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task A2: La firma entra en la composición

**Files:**
- Modify: `backend-v4/src/PolicyComposer.php:9` y el bucle de `$composition` (líneas 127-132)
- Modify: `backend-v4/src/PolicyCompiler.php:155`
- Test: `backend-v4/tests/firm-rules.php`

**Interfaces:**
- Consumes: columnas de la Task A1.
- Produces: `PolicyComposer::SCOPES = ['global'=>0,'tenant'=>1,'site'=>2,'area'=>3,'firm'=>4,'user'=>5,'device'=>6]`. La procedencia y `$explain` usan el nivel `'firm'`. `$document->composition` nunca trae `level = 'firm'`.

- [ ] **Step 1: Escribir la prueba que falla**

Agregar a `firm-rules.php` y llamarla desde `firmRulesTests()`:

```php
function firmComposeTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $rule = fn (string $effect, string $target) => (object) ['id' => Util::uuid(), 'kind' => 'web', 'effect' => $effect, 'targets' => [$target], 'schedule_id' => null, 'priority' => 0];
    $at = fn (string $scope, array $rules) => ['id' => Util::uuid(), 'scope' => $scope, 'priority' => 0, 'rules' => $rules, 'management_hosts' => []];
    $input = fn (array $a) => ['tenant_id' => Util::uuid(), 'device_id' => Util::uuid(), 'reported_version' => 0, 'functions' => ['web'], 'assignments' => $a, 'work_schedule' => null, 'rule_schedules' => []];
    $doc = PolicyComposer::compose($input([$at('area', [$rule('allow', 'youtube.com')]), $at('firm', [$rule('deny', 'youtube.com'), $rule('deny', 'facebook.com')]), $at('user', [$rule('allow', 'facebook.com')])]), $prov, $explain);
    $by = []; foreach ($explain['entries'] as $e) { $by[$e['kind'] . ':' . $e['target']] = $e; } $c = $explain['candidates'];
    check($c[$by['web:youtube.com']['winners'][0]]['level'] === 'firm' && $c[$by['web:facebook.com']['winners'][0]]['level'] === 'user', 'the firm beats the area and loses to the person');
    check(array_column($doc->rules, 'targets') === [['youtube.com']], 'only the firm block reaches the device');
    check(!in_array('firm', array_column($doc->composition, 'level'), true), 'agents up to 4.0.30 never see a firm level ' . json_encode(array_column($doc->composition, 'level')));
    // Con la base: la regla de la firma llega a quien esta en ella y no a otra firma.
    $a = secondTenant($db); $t = $a['tenant_id'];
    $mine = secondTenantMember($db, $a); $other = Util::bin(Util::uuid());
    $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm','Otra firma')", [$t, $other]);
    $theirs = secondTenantMember($db, $a);
    $db->run('UPDATE users SET firm_id=? WHERE tenant_id=? AND id=?', [$other, $t, $theirs['id']]);
    $p = compilerPublish($db, $t, [compilerRule('deny', ['*'], 0, 'usb')]);
    $db->run("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id) VALUES (?,?,?,1,'firm',?)", [$t, Util::bin(Util::uuid()), $p, $a['firm_id']]);
    $kinds = fn (array $u) => array_column(compilerDocument($db, (new PolicyCompiler($db))->recompile(Util::id($u['device']), Util::id($t)))->rules, 'kind');
    check(in_array('usb', $kinds($mine), true), 'a person of the firm gets the firm rule');
    check(!in_array('usb', $kinds($theirs), true), 'a person of another firm does not');
    echo 'PASS firm compose (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Persona nueva de la empresa de $a, en su misma firma, con un equipo activo. Devuelve su fila de users mas 'device'. */
function secondTenantMember(Database $db, array $a): array
{
    $u = adminMember($db, $a); $device = Util::bin(Util::uuid());
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,?,'4.0.30','test','test',1024,'[]',UTC_TIMESTAMP(6))", [$a['tenant_id'], $device, $u['id'], 'PC-' . substr(Util::id($device), 0, 8)]);
    return $u + ['device' => $device];
}
```

`firmRulesTests()` queda: `firmSchemaTests($db); firmComposeTests($db);`.

`adminMember($db, $a)` (`tests/admin.php:52`) crea la persona solo en `users`, en la firma de `$a`, sin `user_assignments`. Alcanza, porque el compilador usa `users` cuando no hay asignación (`PolicyCompiler.php:142`). `secondTenant()` deja a la empresa con todas las funciones y el plan «Completo» (`tests/policy-compiler.php:45`), así que el USB entra en el plan.

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor.
Expected: se detiene en `firmComposeTests` con `Undefined array key "firm"` (`PolicyComposer.php`).

- [ ] **Step 3: Implementar**

`backend-v4/src/PolicyComposer.php`, línea 9:

```php
    public const SCOPES = ['global' => 0, 'tenant' => 1, 'site' => 2, 'area' => 3, 'firm' => 4, 'user' => 5, 'device' => 6];
```

En el bucle que arma `$composition`, reemplazar:

```php
        foreach (array_keys(self::SCOPES) as $scope) {
            $level = $scope === 'global' ? 'platform' : $scope;
```

por:

```php
        foreach (array_keys(self::SCOPES) as $scope) {
            // Los agentes hasta 4.0.30 leen los niveles con una lista cerrada (Policy.g.cs) y rechazarian la politica entera
            // con uno nuevo. Las reglas de la firma ya van en rules y en el hash; el nivel se nombra desde 4.0.31 (fase 7).
            if ($scope === 'firm') { continue; }
            $level = $scope === 'global' ? 'platform' : $scope;
```

`backend-v4/src/PolicyCompiler.php`, línea 155: en la consulta, cambiar `OR (a.scope='site' AND a.site_id=?) OR (a.scope='user' AND a.user_id=?)` por `OR (a.scope='site' AND a.site_id=?) OR (a.scope='firm' AND a.firm_id=?) OR (a.scope='user' AND a.user_id=?)`. En sus argumentos, cambiar `[$platform, $tenant, $org['area_id'], $org['site_id'], $userId, $device]` por `[$platform, $tenant, $org['area_id'], $org['site_id'], $org['firm_id'], $userId, $device]`.

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor y luego la suite completa, porque `policyCompilerTests` y `effectiveRulesComposeTests` solo corren en la completa.
Expected: `PASS firm compose (...)`, `PASS policy compiler (...)`, `PASS effective rules compose (...)` y `SMOKE PASS`. La prueba vieja `'composition follows platform tenant site area user device'` (`tests/policy-compiler.php:62`) sigue pasando, porque la composición no nombra la firma.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/PolicyComposer.php backend-v4/src/PolicyCompiler.php backend-v4/tests/firm-rules.php
git commit -m "Reglas: la firma entra entre el area y la persona, sin nombrarla ante el agente

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task A3: Guardar y explicar reglas por firma

**Files:**
- Modify: `backend-v4/src/AdminApi.php:1094` (INSERT), `:400` y `:436` (unidad con reglas)
- Modify: `backend-v4/src/AdminAccess.php:90-96`
- Modify: `backend-v4/src/EffectiveRules.php:84`
- Modify: `docs/architecture/openapi-v4.yaml` (`PolicyInput.target_type`, `Policy.target_type`, `PolicyRuleSource.scope`, `EffectiveRuleSource.scope`, `PersonFunctions` `rule_scope`), `backend-v4/config/contract.json`
- Modify: `backend-v4/public/assets/policy-rules.js:115-123`, `backend-v4/public/assets/k3.js:3426,3448`, `backend-v4/POLICY-COMPILER.md:7`
- Test: `backend-v4/tests/firm-rules.php`

**Interfaces:**
- Consumes: Tasks A1 y A2.
- Produces: `POST /policies` y `PATCH /policies/{id}` aceptan `target_type: "firm"` con el id de una unidad `kind='firm'` activa. Solo lo acepta una cuenta de alcance total: las demás reciben 403 `scope_denied`, no 500. `GET /users/{id}/rules` devuelve `scope: "firm"` con `target_name` = nombre de la firma.

- [ ] **Step 1: Escribir la prueba que falla**

Agregar a `firm-rules.php` y llamarla desde `firmRulesTests()`:

```php
function firmPolicyApiTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    accessResetPreloginQuota();
    $a = secondTenant($db); $t = $a['tenant_id']; $platform = sharedPlatform($db); $platform['tenant'] = $t;
    $name = $db->one('SELECT name FROM org_units WHERE tenant_id=? AND id=?', [$t, $a['firm_id']])['name'];
    $body = fn (string $type, string $target) => ['name' => 'USB de la firma', 'target_type' => $type, 'target_id' => Util::id($target), 'enabled' => true,
        'rules' => [['id' => Util::uuid(), 'kind' => 'usb', 'effect' => 'deny', 'targets' => ['*'], 'schedule_id' => null, 'priority' => 0]]];
    $p = expect(adminRequest($platform, 'POST', '/policies', $body('firm', $a['firm_id'])), 201, 'a rule for a firm');
    check($p['target_type'] === 'firm' && $p['target_id'] === Util::id($a['firm_id']), 'it answers with its firm');
    expect(adminRequest($platform, 'POST', '/policies', $body('firm', $a['area_id'])), 422, 'an area is not a firm');
    $r = expect(adminRequest($platform, 'GET', '/users/' . Util::id($a['id']) . '/rules'), 200, 'person rules');
    $usb = array_values(array_filter($r['entries'], fn ($e) => $e['kind'] === 'usb'))[0];
    check($usb['winners'][0]['scope'] === 'firm' && $usb['winners'][0]['target_name'] === $name, 'the person file says it comes from her firm');
    expect(adminRequest($platform, 'GET', '/users/' . Util::id($a['id']) . '/functions'), 200, 'her scope names the firm');
    // Alcance parcial: una firma afecta a gente de varias areas, asi que no la puede tocar (403, nunca 500).
    $scoped = adminFixture($db, adminMember($db, $a), ['reglas.ver', 'reglas.editar'], false, 'area', [$a['area_id']]);
    expect(adminRequest($scoped, 'POST', '/policies', $body('firm', $a['firm_id'])), 403, 'a partial scope cannot target a firm');
    // Una firma con reglas no se borra.
    $empty = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm','Firma sin gente')", [$t, $empty]);
    expect(adminRequest($platform, 'POST', '/policies', $body('firm', $empty) + ['name' => 'Regla de firma sin gente']), 201, 'rule on an empty firm');
    $v = (int) $db->one('SELECT version FROM org_units WHERE tenant_id=? AND id=?', [$t, $empty])['version'];
    expect(adminRequest($platform, 'DELETE', '/organization/' . Util::id($empty), null, ['if-match' => '"' . $v . '"']), 409, 'a firm with rules is not deleted');
    echo 'PASS firm policy api (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

`firmRulesTests()` queda: `firmSchemaTests($db); firmComposeTests($db); firmPolicyApiTests($db);`.

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor.
Expected: `FAIL` en `a rule for a firm`: 422, porque el contrato todavía no acepta `firm`.

- [ ] **Step 3: Implementar**

`backend-v4/src/AdminApi.php`, el INSERT de `policies()` (línea 1094) queda:

```php
            $this->db->run('INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,area_id,site_id,firm_id,user_id,device_id,priority,enabled) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[$this->tenant,Util::bin(Util::uuid()),$id,$version,$b->target_type,$b->target_type==='area'?$target:null,$b->target_type==='site'?$target:null,$b->target_type==='firm'?$target:null,$b->target_type==='user'?$target:null,$b->target_type==='device'?$target:null,$priority,(int)$b->enabled]);
```

Líneas 400 y 436: cambiar `(area_id=? OR site_id=?)',[$this->tenant,$id,$id]` por `(area_id=? OR site_id=? OR firm_id=?)',[$this->tenant,$id,$id,$id]`, en los dos lugares.

`backend-v4/src/AdminAccess.php`, en `allowsUnitTarget`, después de `if ($this->full()) { return true; }`:

```php
        // El alcance parcial no filtra por firma (AccessScope::list no la conoce): una regla de firma es solo de alcance total.
        if ($kind === 'firm') { return false; }
```

`backend-v4/src/EffectiveRules.php:84`: cambiar `'site', 'area' =>` por `'site', 'area', 'firm' =>`.

Contrato (`docs/architecture/openapi-v4.yaml`):
- `PolicyInput.target_type` y `Policy.target_type`: agregar `- firm` después de `- area`.
- `PolicyRuleSource.scope` y `EffectiveRuleSource.scope`: agregar `- firm` después de `- area`.
- `PersonFunctions`: `rule_scope: {type: string, enum: [global, tenant, site, area, firm, user, device]}`.

Luego `python tests/export-contract.py`.

Panel actual, solo para mostrar:
- `public/assets/policy-rules.js`, en `who()`, antes de `if (source.scope === 'global')`: `  if (source.scope === 'firm') return \`la firma ${source.target_name || ''}\`.trim();`
- `public/assets/k3.js:3426`: cambiar `` `${SCOPE_LABEL[p.target_type]}: `` por `` `${SCOPE_LABEL[p.target_type] ?? 'Firma'}: ``.
- `public/assets/k3.js:3448`: cambiar `p => SCOPE_LABEL[p.target_type]` por `p => SCOPE_LABEL[p.target_type] ?? 'Firma'`.

`SCOPE_LABEL` no cambia, porque alimenta el selector de destino del editor (`k3.js:3511`). Así, el panel actual no ofrece firmas: una regla por firma se ve ahí y se edita en el motor (parte C).

`backend-v4/POLICY-COMPILER.md:7`: reemplazar la frase que dice que no hay alcance por firma por: «Desde 0078 hay alcance `firm`, entre el área y la persona. Solo lo usa una cuenta de alcance total. La composición que recibe el agente no nombra el nivel hasta 4.0.31.»

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor y luego la suite completa, por `effectiveRulesApiTests`.
Expected: `PASS firm policy api (...)` y `SMOKE PASS`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/AdminApi.php backend-v4/src/AdminAccess.php backend-v4/src/EffectiveRules.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json backend-v4/public/assets/policy-rules.js backend-v4/public/assets/k3.js backend-v4/POLICY-COMPILER.md backend-v4/tests/firm-rules.php
git commit -m "Reglas por firma: guardar, explicar y no borrar una firma con reglas

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task A4: Apagado programado por firma

**Files:**
- Modify: `backend-v4/src/PowerSchedules.php:10, 86, 222-225, 277-280`
- Modify: `docs/architecture/openapi-v4.yaml` (`PowerScheduleTarget.kind`), `backend-v4/config/contract.json`
- Test: `backend-v4/tests/firm-rules.php`

**Interfaces:**
- Consumes: el tipo `firm` de `power_schedule_targets` (Task A1) y `allowsUnitTarget('firm')` (Task A3).
- Produces: `POST /admin/power-schedules` acepta `targets: [{kind: "firm", id}]`. El equipo recibe la programación si su persona está hoy en esa firma. La parte C lo usa para «Reiniciar» y «Apagar» en grupo.

- [ ] **Step 1: Escribir la prueba que falla**

Agregar a `firm-rules.php` y llamarla desde `firmRulesTests()`:

```php
function firmScheduleTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    accessResetPreloginQuota();
    $a = secondTenant($db); $tenant = $a['tenant_id'];
    $admin = adminFixture($db, adminMember($db, $a), ['equipos.ver', 'equipos.apagar', 'equipos.reiniciar']);
    $key = keypair(); $token = enroll($db, $a, $key); policy($db, $token);
    $db->run("UPDATE devices SET agent_version='4.0.30' WHERE tenant_id=? AND id=?", [$tenant, Util::bin($token['device_id'])]);
    $other = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm','Otra firma')", [$tenant, $other]);
    $seq = 0;
    $sync = static function () use (&$seq, $key, $token) {
        return expect(request('POST', '/client/sync', ['protocol_version' => 1, 'sequence' => ++$seq, 'policy_version' => 1, 'release_id' => null], $key, $token['access_token'], Util::uuid()), 200, 'firm schedule sync');
    };
    $base = ['name' => 'Firma', 'recurrence' => 'weekly', 'days' => [1, 5], 'time_local' => '19:00', 'valid_from' => '2026-01-01'];
    $mine = expect(adminRequest($admin, 'POST', '/admin/power-schedules', $base + ['targets' => [['kind' => 'firm', 'id' => Util::id($a['firm_id'])]]]), 201, 'a schedule for a firm');
    $theirs = expect(adminRequest($admin, 'POST', '/admin/power-schedules', ['name' => 'Otra'] + $base + ['targets' => [['kind' => 'firm', 'id' => Util::id($other)]]]), 201, 'one for another firm');
    $ids = array_column($sync()['power_schedules'] ?? [], 'id');
    check(in_array($mine['id'], $ids, true) && !in_array($theirs['id'], $ids, true), 'the device gets only its firm schedule ' . json_encode($ids));
    echo 'PASS firm schedules (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

`firmRulesTests()` queda: `firmSchemaTests($db); firmComposeTests($db); firmPolicyApiTests($db); firmScheduleTests($db);`.

`enroll($db, $a, $key)` deja el equipo a nombre de la persona de `$a`, en la firma `$a['firm_id']`, como en `powerScheduleSyncTests` (`tests/power-schedules.php:179`).

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor.
Expected: `FAIL` en `a schedule for a firm`: 422.

- [ ] **Step 3: Implementar**

`backend-v4/src/PowerSchedules.php`:
- Línea 10: `private const KINDS = ['tenant', 'site', 'area', 'firm', 'user', 'device'];`
- Línea 86: `foreach (['site', 'area', 'firm'] as $kind) {`
- Líneas 222-225: debajo de `$area = 'IF(ua.user_id IS NULL, eu.area_id, ua.area_id)';` agregar `$firm = 'IF(ua.user_id IS NULL, eu.firm_id, ua.firm_id)';`, y al final de `$match`, antes de las comillas de cierre, agregar ` OR (t.kind='firm' AND t.ref_id<=>$firm)`.
- Línea 277: `$org ??= $this->db->one('SELECT site_id, area_id, firm_id FROM users WHERE tenant_id=? AND id=?', [$this->tenant, $userId]);`
- Línea 279: al final de `$match`, antes de las comillas de cierre, agregar ` OR (t.kind='firm' AND t.ref_id<=>?)`.
- Línea 280: `$args = [$device, $userId, $org['site_id'] ?? null, $org['area_id'] ?? null, $org['firm_id'] ?? null];`

Contrato: `PowerScheduleTarget`, `kind: {type: string, enum: [tenant, site, area, firm, user, device]}`. Luego `python tests/export-contract.py`.

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor y luego la suite completa, por `powerScheduleAdminTests` y `powerScheduleSyncTests`.
Expected: `PASS firm schedules (...)`, `PASS power schedules ...` y `SMOKE PASS`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/PowerSchedules.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json backend-v4/tests/firm-rules.php
git commit -m "Apagado programado por firma

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task A5: Variante, medición y publicación de la parte A

- [ ] **Step 1: Unir y probar la variante**

```bash
cd /c/Users/FumiWork/Documents/AZCKeeper-motor-dk && git merge --no-edit motor-1125
F="backend-v4/public/index.php backend-v4/public/assets/api.js"; git checkout -q motor-1125 -- $F
cd backend-v4 && powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13392 -HttpPort 18092; rc=$?; cd ..
git checkout -q HEAD -- $F; echo "SUITE_RC=$rc"; git status --short
```

Expected: `SMOKE PASS`, `SUITE_RC=0` y el árbol limpio. Luego el navegador en Firefox y Chromium sobre la variante: dos `PASS motor panel ...`.

- [ ] **Step 2: Comprobar la migración contra devkeep, solo leyendo**

Repetir la consulta de «Lo que se midió»: restricciones, índices y generación de `scope_target`. Expected: los patrones de 0078 encuentran exactamente `policy_assignments_chk_1` (`%area_kind%`) y `policy_assignments_chk_2` (`%user_id%` y `%device_id%`), y el índice único sobre `scope_target`. Si algo no coincide, parar y avisar al dueño.

Con `EXPLAIN`, medir la consulta de `PolicyCompiler.php:155` con la firma agregada, para un equipo cualquiera. Expected: la misma forma de plan que antes y menos de 10 ms.

- [ ] **Step 3: Pedir la frase**

«autorizo publicar en devkeep la parte A de la fase 4 con la migración 0078».

- [ ] **Step 4: Publicar (solo con la frase)**

1. Comparar el MD5 de cada archivo de la parte A en devkeep con lo publicado.
2. Antes de migrar: `SELECT COUNT(*) FROM policy_assignments` (hoy 10).
3. Primero la migración, con su TS `-m`: `su -s /bin/bash keeper -c 'php config/migrate.php'`. Expected: `APPLIED 0078_firm_scope.sql`.
4. Después de migrar: el mismo conteo da 10, y `scope_target` tiene la generación nueva.
5. Copiar los archivos, `systemctl reload php8.3-fpm` y comparar los MD5.
6. Vigilar la hora siguiente: 5xx, `client_unauthorized`, la tarea de salud y que no aparezca `policy.conflict` en la auditoría.

---

## Parte B: controles de una persona y del equipo (diseño para aprobar)

**Qué se podrá abrir:** en la ficha de la persona, la sección «Controles». En la ficha del equipo, «Acciones» y «Dar de baja».

**Ficha de la persona, «Controles»** (prototipo `controlesPersona` y `bloqueosPersona`, `controles.js:33-50`):
- Tabla de bloqueos con 6 filas: Sitios web, Memorias USB, Descargas, Instalar programas, Cambiar la hora y Ubicación.
  - **Para esta persona:** «Como la empresa» o el valor de su excepción.
  - **La empresa tiene:** sale de `GET /users/{id}/rules`, que ya explica quién gana y quién pierde.
  - **En su equipo:** sale de `GET /users/{id}/functions`, que ya trae `applied`, `only_warns` y `no_report` (`PersonFunctions.php:82-98`).
- Al guardar se escribe la excepción propia: la política de la persona a nivel `user`, la misma que edita el panel actual. Si no existe, `POST /policies`; si existe, `PATCH /policies/{id}` con `If-Match`.
  - Cambiar la hora y Ubicación van en `time_change_lock` y `location_tracking` de esa misma política.
  - Instalar programas dice lo que hace el equipo de verdad: hoy «Solo avisa, no bloquea», porque el agente viene en modo aviso (`AppLockerPolicy.cs:22`).
- Acciones sobre su equipo: las mismas de la ficha del equipo, con un componente compartido `public/assets/motor/acciones.js`.

**Ficha del equipo, «Acciones»** (prototipo `ordenes`, `controles.js:40-46` y `:13-22`), con las rutas que ya existen:

| Acción | Ruta | Confirmación |
|---|---|---|
| Reiniciar, Apagar | `POST /devices/{id}/commands`, `notice_seconds` 0/60/300/600 | Motivo, y aviso de 10, 5 o 1 min o de inmediato. Con agente anterior a 4.0.17, sin aviso |
| Bloquear, Desbloquear | `POST /devices/{id}/commands` | Motivo |
| Cambiar el nombre | `POST /devices/{id}/commands` `rename_computer` | Motivo y **nombre nuevo**: el prototipo no tenía el campo. Agente 4.0.8 o posterior |
| Endurecer Windows | `POST /admin/devices/{id}/hardening/command` | Motivo y contraseña (decisión 5). Agente 4.0.10 o posterior |
| Borrado remoto | `POST /devices/{id}/commands` `wipe` | Motivo, nombre del equipo escrito y contraseña, como hoy |
| Cancelar una orden con cuenta regresiva | `POST /devices/{id}/commands/{id}/cancel` | Motivo opcional |

- Cada orden lleva su clave de idempotencia y vence en 23 horas, como el panel actual.
- Si el equipo no se conecta, se avisa antes: «La orden vence en 24 horas».
- Sin «Aplicar reglas ahora» (decisión 2).

**«Dar de baja»** (decisión 6):
- Sección propia en la ficha del equipo, debajo de «Marcar como perdido», con el mismo estilo.
- Pide el motivo y escribir el nombre del equipo. Luego hace `PATCH /devices/{id}` con `{status: "decommissioned", reason}` e `If-Match`.
- **Cambio en el servidor:** `DevicePatch` acepta `reason`, obligatorio si viene `status`, y lo guarda en la auditoría. `fleet.js`, que solo manda `release_ring`, no cambia.

**Pruebas:** permisos por acción (otra empresa, sin permiso, plan sin la función), confirmaciones, versión del agente, idempotencia, «Dar de baja» con y sin motivo, y en el navegador las dos fichas a 1366 y 375 px. **Sin migración.**

## Parte C: controles de un grupo (diseño para aprobar)

**Qué se podrá abrir:** la sección «Controles» del menú (prototipo `controlesGlobal`, `controles.js:52-76`).

- **Empresa y alcance:** «Toda la empresa», «Una sede», «Un área», «Una firma» o «Personas elegidas». Las personas elegidas solo sirven para Acciones (decisión 4).
- **Lectura nueva `GET /engine/controls?tenant_id&scope&id`** (solo `GET`, 10 s y medida en devkeep antes de publicar). Devuelve:
  - equipos activos del alcance, cuántos conectados ahora y cuántos con agente 4.0.30 o posterior;
  - por cada control, el valor en ese alcance, el que viene de arriba, cuántas excepciones de personas no cambian y cuántos equipos lo aplican de verdad (de `module_health_devices` de la fase 2).
- **Bloqueos:** guardan la política del alcance, una por destino y prioridad, con `POST` o `PATCH /policies` y `target_type` igual a `tenant`, `site`, `area` o `firm`. La barra dice «Cambiaría N equipos de <quién>, en su próximo envío. Quien tiene una excepción propia no cambia (M personas)».
- **Acciones:**
  - Reiniciar y Apagar crean un apagado programado (decisión 3): «Lo antes posible» (una vez, hoy), «Una vez, en fecha y hora» o «Cada semana».
  - Antes de confirmar se dice cuántos pueden hacerlo y cuántos no por su versión.
  - «Bloquear» y «Borrado remoto» aparecen apagados, con «Solo desde una persona».
- **Programados:** la lista de apagados programados de la empresa, con «Quitar» (`DELETE /admin/power-schedules/{id}`). Llena el hueco del prototipo, que no tenía cómo verlos ni quitarlos.
- **Pruebas:** permisos (alcance parcial contra empresa y firma), cifras de la vista previa contra la base para 10 equipos al azar, nunca bloquear ni borrar en grupo, y el navegador a 1366 y 375 px. **Sin migración** (la de firma va en la parte A).

## Resultado

(Se llena al terminar cada parte.)
