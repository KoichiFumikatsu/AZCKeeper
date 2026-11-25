# Motor de Keeper, fase 2: Módulos. Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** ver en `/motor/` qué módulo falla, en qué paso, desde cuándo y en qué equipos; y en la ficha, el diagnóstico de la persona.

**Architecture:** un trabajo programado cada 10 minutos lee la base sin bloqueos, calcula el estado de 31 módulos por empresa y lo guarda en dos tablas nuevas. Las pantallas solo leen esas tablas. Cada módulo es una función: si una falla, las demás siguen y esa queda «no se pudo calcular».

**Tech Stack:** PHP 8.3, MariaDB 11.4 (pruebas en MySQL 8.4), JavaScript de módulos, OpenAPI, Playwright con Firefox.

**Especificación:** `docs/superpowers/specs/2026-11-25-keeper-motor-design.md`. **Referencia visual:** `aprobado-2026-11-25.html`, fuentes `src/datos.js` (módulos), `src/app.js` (`modulos`, `modulo`), `src/personas.js` (`s-diag`).

## Global Constraints

- Nada se publica ni se migra en devkeep sin la frase literal del dueño. Sin push. Rama local `motor-1125`.
- El trabajo programado solo lee tablas de otros y solo escribe en `module_health` y `module_health_devices`. Sin `FOR UPDATE`.
- Nunca recorre `episodes` (medido: 10 s y se corta).
- Corre en el minuto 7 de cada 10, fuera del cálculo de productividad (minutos 0, 10, 20…).
- 10 segundos por consulta, como las demás lecturas del motor.
- Un dato que no se pudo leer se dice; nunca se pinta como «bien».
- Abrir una ficha sigue en 10 llamadas: el diagnóstico se pide al llegar a su sección.
- Antes de publicar, comparar el MD5 de cada archivo que se cambia con lo que hay en devkeep (`api.js` e `index.php` de devkeep no son los de la rama).

## Lo que ya medí en devkeep (25 de noviembre, solo lecturas)

| Fuente | Tiempo | Decisión |
|---|---|---|
| Avisos del agente de 24 h (`client_logs`, por `received_at`): 12.236 avisos, 137 equipos | 0,25 s | Se usa |
| Actividad de hoy por equipo (`activity_snapshots`) | 0,004 s | Se usa |
| Último reporte de controles de 188 equipos (`security_reports`) | 0,020 s | Se usa |
| Inventario (`devices`) | 0,005 s | Se usa |
| Sitios de hoy (`app_usage_daily`) | 0,006 s | Se usa |
| Ventanas de hoy (`episode_daily`) | 0,017 s | Se usa, por persona |
| Puertas de 24 h (`check_ins`) | 0,004 s | Se usa |
| **Última ventana por equipo (`episodes`)** | **más de 10 s, se cortó** | **No se usa.** «Aplicaciones» se mide por persona |

Una vuelta completa suma menos de 0,5 s de consultas [Probable].

## Límites que pone este plan

Ninguno existe hoy. Los dos primeros ya están aprobados con la especificación.

| Límite | Dónde | Por qué |
|---|---|---|
| Estado con hasta 10 min de atraso | `config/health-cron.php` | Frecuencia del cálculo |
| 10 s por consulta | `EngineHealthWorker::SECONDS` | No ocupar el servidor |
| **Nuevo:** los avisos del agente se cuentan en 24 h | `EngineHealthWorker::HOURS` | Es lo que muestra el prototipo |
| **Nuevo:** del registro de accesos se leen los últimos 8 MB por vuelta | `EngineHealthWorker::LOG_BYTES` | El archivo pesa 75 MB; 10 minutos ocupan cerca de 1 MB |

## Diferencias con el prototipo

| Punto | Prototipo | Este plan | Motivo |
|---|---|---|---|
| Aplicaciones y ventanas, Sitios | Por equipo | Por persona | La consulta por equipo no cabe (medido) |
| Diagnóstico en la ficha | Se ve al abrir | Se pide al llegar a la sección | La ficha ya usa 10 llamadas |
| Entrega y devolución de equipos; Estado físico | Dibujados | Salen como «No existe todavía», sin cifras | No hay dato; fase 7 o sin autorizar |
| Registrar una ausencia a mano | Dibujado en Ausencias | Entra en la fase 5 | Es una escritura; esta fase solo lee |

## Archivos

| Archivo | Qué hace |
|---|---|
| `backend-v4/migrations/0077_module_health.sql` (nuevo) | Dos tablas vacías |
| `backend-v4/src/EngineModules.php` (nuevo) | Catálogo: nombre, origen, pasos y de qué sale cada módulo |
| `backend-v4/src/EngineHealthWorker.php` (nuevo) | Lee, calcula y guarda |
| `backend-v4/src/AccessLogTail.php` (nuevo) | Cuenta respuestas a los equipos en el final del registro de accesos |
| `backend-v4/config/health-cron.php` (nuevo), `src/CronRun.php` (cambia) | Tarea y su fila en Salud |
| `backend-v4/src/EngineHealth.php` (nuevo), `AdminApi.php`, `Application.php` (cambian) | Lecturas |
| `public/assets/motor/{modulos,modulo}.js` (nuevos), `ficha.js`, `ruta.js`, `datos.js`, `textos.js`, `public/motor/index.php` (cambian) | Pantallas |
| `tests/engine-health.php` (nuevo), `tests/motor-panel.cjs`, `tests/smoke.php` (cambian) | Pruebas |

---

### Task 1: tablas y catálogo

**Files:** Create `migrations/0077_module_health.sql`, `src/EngineModules.php`, `tests/engine-health.php`. Modify `tests/smoke.php`.

**Interfaces:**
- Produces: `EngineModules::LIST` (código → definición), `EngineModules::STEPS = ['capture','send','store','calculate','deliver']`, `EngineModules::DEVICE` (códigos que se miden por equipo).

- [ ] **Step 1: prueba que falla.** 31 módulos; códigos únicos `^[a-z0-9]+$`; cada uno con `name`, `brings`, `from`, `origin` (`device|server|external`), 5 pasos con texto y `family`; los de `origin = device` están en `DEVICE`; las tablas existen y están vacías.
- [ ] **Step 2: verla fallar. Step 3: implementar.**

```sql
-- Estado de los modulos del motor (fase 2): lo escribe config/health-cron.php cada 10 minutos y lo leen las pantallas.
-- Solo crea dos tablas nuevas y vacias. Repetible. Va antes que el codigo que las usa.
CREATE TABLE IF NOT EXISTS module_health (
  tenant_id BINARY(16) NOT NULL,
  module VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state ENUM('failing','ok','off','unknown') NOT NULL,
  with_data INT UNSIGNED NULL,
  expected INT UNSIGNED NULL,
  last_data_at DATETIME(6) NULL,
  steps JSON NOT NULL,
  failures JSON NOT NULL,
  facts JSON NOT NULL,
  calculated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, module),
  CONSTRAINT module_health_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE IF NOT EXISTS module_health_devices (
  tenant_id BINARY(16) NOT NULL,
  module VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  device_id BINARY(16) NOT NULL,
  state ENUM('failing','ok','off','missing') NOT NULL,
  reason VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  amount INT UNSIGNED NULL,
  last_data_at DATETIME(6) NULL,
  PRIMARY KEY (tenant_id, module, device_id),
  KEY module_health_device (tenant_id, device_id),
  CONSTRAINT module_health_devices_fk FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

Catálogo. `family` dice qué función lo calcula; los textos de `brings`, `from` y los 5 pasos (`pd`) se copian tal cual de `src/datos.js`, `plataforma.js:133` y `equipo.js:37` del prototipo aprobado:

| Código | Familia | De dónde | Falla si | Apagado si |
|---|---|---|---|---|
| `actividad` | `activity` | `activity_snapshots` de hoy; avisos `ActivityTracker` | Hay `capture_gap` en 24 h, o un equipo en línea sin resumen hace más de 2 h | |
| `sesion` | `notices` | `SessionSupervisor` | Hay `session_capture_lost` en 24 h | |
| `llamadas` | `calls` | `activity_snapshots.call_seconds` | Ningún registro de ventana trae llamada (límite conocido hasta 4.0.31) | |
| `apps` | `people` | `episode_daily` de hoy | Una persona con equipo en línea sin ventanas hoy | |
| `sitios` | `sites` | `app_usage_daily` de hoy | Nunca; si hay «Página sin reconocer», aviso con su porcentaje | |
| `clasificacion` | `classes` | `episode_daily.category` | Nunca; aviso si hay tiempo sin clasificar | |
| `ingreso` | `notices` | `Presence` | | Sin avisos en 24 h |
| `inventario` | `inventory` | `devices` | Un campo no llega de ningún equipo (hoy, el cifrado) | |
| `actualizaciones` | `updates` | `UpdateManager` y `devices.agent_version` | Control `failed` | |
| `instalacion` | `control` `InstallEnforcer` | reporte | `failed`; `audit_not_blocking` es aviso | |
| `restauracion` | `control` `RestorePoint` | reporte y avisos | `failed`, o `restore_point_failed` en 24 h | |
| `hora` | `control` `TimeSync` | reporte y avisos | `time_resync_failed` en 24 h | |
| `web`, `usb`, `descargas`, `bloqueo`, `integridad`, `cambiohora` | `control` `WebEnforcer`, `UsbEnforcer`, `DownloadEnforcer`, `DeviceLock`, `TamperGuard`, `TimeChangeLock` | reporte | `failed` | |
| `sac`, `k3` | `control` `SmartAppControl`, `LegacyK3` | reporte | `failed`; Keeper 3 corriendo | |
| `ubicacion` | `location` | `Location` y `device_locations` | `failed` | Regla apagada en todos |
| `endurecimiento` | `hardening` | `device_hardening_status` | `recovery_required` | Todos esperan la orden |
| `ordenes` | `commands` | `device_command` de 30 días | `failed` o `expired` | Sin órdenes en 30 días |
| `apagado` | `power` | `PowerScheduler` y `power_schedule_runs` | `failed` | Sin ejecuciones |
| `recepcion` | `reception` | Registro de accesos | Una respuesta 5xx o 4xx a `/v1/client/*` en 10 min | |
| `productividad` | `productivity` | `cron_runs` y `rollup_days` | `failed`, o más de 120 min sin éxito (lo que ya usa Salud) | |
| `puertas` | `doors` | `check_ins` y `sync_runs` | Última vuelta de la fuente `failed` o `blocked` | Sin fuente |
| `ausencias` | `absences` | `absences` y `sync_runs` | Cero ausencias en la empresa con fuente conectada | Sin fuente |
| `cumplimiento` | `compliance` | `dual_job_alerts` | Avisos sin revisar | Sin avisos |
| `inventarioone`, `estadoequipo` | `absent` | | | Siempre: «No existe todavía» |

- [ ] **Step 4: verla pasar. Step 5: commit** `Motor: tablas y catalogo de modulos`.

---

### Task 2: lo que comparten todos los módulos

**Files:** Create `src/EngineHealthWorker.php`. Modify `tests/engine-health.php`.

**Interfaces:**
- Produces: `EngineHealthWorker::__construct(Database $db, ?AccessLogTail $log = null)`, `run(?string $tenant = null): array{tenants:int,modules:int,failed:int,elapsed_seconds:float}`. Internas: `fleet(string $tenant): array`, `save(string $tenant, string $module, array $health, ?array $devices): void`.

- [ ] **Step 1: pruebas que fallan.** (1) una empresa con 8 equipos deja una fila por módulo y, en los de equipo, una por equipo activo; (2) un equipo dado de baja desaparece de `module_health_devices`; (3) si un módulo lanza un error, queda `unknown` con `failures = [{"code":"not_calculated"}]` y los otros 30 se guardan; (4) dos vueltas seguidas sin cambios no modifican filas de equipos (`ROW_COUNT() = 0`); (5) dos trabajos a la vez: el segundo sale como `skipped`; (6) una empresa archivada o eliminada no se calcula; (7) ninguna consulta del trabajo usa `FOR UPDATE`, `LOCK IN SHARE MODE` ni la tabla `episodes` (se revisa el texto de la clase).
- [ ] **Step 2: verlas fallar. Step 3: implementar.**

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Estado de los modulos del motor: lee la base sin bloqueos, calcula y guarda en module_health y module_health_devices.
 * Nunca recorre episodes. Cada modulo se calcula y se guarda por separado: si uno falla, los demas siguen.
 */
final class EngineHealthWorker
{
    public const SECONDS = 10;          // por consulta
    public const HOURS = 24;            // ventana de los avisos del agente
    public const LOG_BYTES = 8388608;   // del registro de accesos, por vuelta

    public function __construct(private Database $db, private ?AccessLogTail $log = null) {}

    public function run(?string $tenant = null): array
    {
        $start = microtime(true); $n = ['tenants' => 0, 'modules' => 0, 'failed' => 0];
        if (!(int) $this->db->one("SELECT GET_LOCK('engine-health',0) l")['l']) { return $n + ['skipped' => true, 'elapsed_seconds' => 0.0]; }
        [$limit, $value] = str_contains($this->db->one('SELECT VERSION() v')['v'], 'MariaDB') ? ['max_statement_time', self::SECONDS] : ['max_execution_time', self::SECONDS * 1000];
        $this->db->run("SET SESSION $limit=$value");
        try {
            $args = $tenant === null ? [] : [Util::bin($tenant)];
            foreach ($this->db->run("SELECT tenant_id,timezone FROM tenants WHERE status='active' AND deleted_at IS NULL AND archived_at IS NULL AND tenant_id<>?" . ($tenant === null ? '' : ' AND tenant_id=?') . ' ORDER BY tenant_id', [Util::bin(AdminAuth::PLATFORM), ...$args])->fetchAll() as $t) {
                $n['tenants']++; $f = $this->fleet($t['tenant_id'], $t['timezone']);
                foreach (EngineModules::LIST as $code => $def) {
                    try { [$health, $devices] = $this->{$def['family']}($def, $f); }
                    catch (\Throwable $e) {
                        error_log("keeper engine_health_failed module=$code class=" . get_class($e) . ' driver=' . ($e instanceof \PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0));
                        $n['failed']++; $health = ['state' => 'unknown', 'with_data' => null, 'expected' => null, 'last_data_at' => null, 'steps' => array_fill(0, 5, 'na'), 'failures' => [['code' => 'not_calculated', 'step' => 3, 'warn' => false, 'amount' => null]], 'facts' => []];
                        $devices = null;
                    }
                    $this->save($t['tenant_id'], $code, $health, $devices); $n['modules']++;
                }
            }
        } finally { $this->db->run("SET SESSION $limit=DEFAULT"); $this->db->run("DO RELEASE_LOCK('engine-health')"); }
        return $n + ['elapsed_seconds' => round(microtime(true) - $start, 3)];
    }

    /** Todo lo que comparten los modulos, una sola vez por empresa. */
    private function fleet(string $tenant, string $zone): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC')); $today = $now->setTimezone(new \DateTimeZone($zone))->format('Y-m-d');
        $devices = array_column($this->db->run("SELECT id,user_id,hostname,agent_version,last_seen_at,encryption_state,cpu,ram_bytes,disk_bytes,JSON_UNQUOTE(JSON_EXTRACT(specs,'$.serial_number')) serial,JSON_EXTRACT(specs,'$.legacy_k3.running') k3_running
            FROM devices WHERE tenant_id=? AND status='active'", [$tenant])->fetchAll(), null, 'id');
        $controls = [];
        foreach ($this->db->run("SELECT r.device_id,r.observed_at,r.controls FROM devices d JOIN security_reports r ON r.tenant_id=d.tenant_id AND r.device_id=d.id
            AND r.event_id=(SELECT x.event_id FROM security_reports x WHERE x.tenant_id=d.tenant_id AND x.device_id=d.id ORDER BY x.observed_at DESC,x.event_id DESC LIMIT 1)
            WHERE d.tenant_id=? AND d.status='active'", [$tenant])->fetchAll() as $r) {
            foreach (json_decode($r['controls'], true, 64, JSON_THROW_ON_ERROR) as $c) { $controls[$r['device_id']][$c['control_id']] = $c + ['at' => $r['observed_at']]; }
        }
        $notices = [];
        foreach ($this->db->run('SELECT device_id,component,code,COUNT(*) n,MAX(at) last_at FROM client_logs WHERE tenant_id=? AND received_at>=? GROUP BY device_id,component,code', [$tenant, $now->modify('-' . self::HOURS . ' hours')->format('Y-m-d H:i:s')])->fetchAll() as $r) {
            $notices[$r['component']][$r['code']][$r['device_id']] = [(int) $r['n'], $r['last_at']];
        }
        return ['tenant' => $tenant, 'today' => $today, 'now' => $now->format('Y-m-d H:i:s.u'), 'online' => $now->modify('-15 minutes')->format('Y-m-d H:i:s'), 'day_ago' => $now->modify('-1 day')->format('Y-m-d H:i:s'),
            'devices' => $devices, 'controls' => $controls, 'notices' => $notices,
            'snapshots' => array_column($this->db->run('SELECT device_id,received_at,call_seconds,locked_seconds,simulated_seconds,first_activity_at FROM activity_snapshots WHERE tenant_id=? AND day=?', [$tenant, $today])->fetchAll(), null, 'device_id')];
    }

    /** Una transaccion corta por modulo. Las filas de equipos solo cambian si cambio algo. */
    private function save(string $tenant, string $module, array $h, ?array $devices): void
    {
        $this->db->transaction(function () use ($tenant, $module, $h, $devices): void {
            $this->db->run('INSERT INTO module_health (tenant_id,module,state,with_data,expected,last_data_at,steps,failures,facts,calculated_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))
                ON DUPLICATE KEY UPDATE state=VALUES(state),with_data=VALUES(with_data),expected=VALUES(expected),last_data_at=VALUES(last_data_at),steps=VALUES(steps),failures=VALUES(failures),facts=VALUES(facts),calculated_at=VALUES(calculated_at)',
                [$tenant, $module, $h['state'], $h['with_data'], $h['expected'], $h['last_data_at'], Util::json($h['steps']), Util::json($h['failures']), Util::json((object) $h['facts'])]);
            if ($devices === null) { return; }
            foreach (array_chunk($devices, 200, true) as $chunk) {
                $args = [];
                foreach ($chunk as $id => [$state, $reason, $amount, $at]) { array_push($args, $tenant, $module, (string) $id, $state, $reason, $amount, $at); }
                $this->db->run('INSERT INTO module_health_devices (tenant_id,module,device_id,state,reason,amount,last_data_at) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?)'))
                    . ' ON DUPLICATE KEY UPDATE state=VALUES(state),reason=VALUES(reason),amount=VALUES(amount),last_data_at=VALUES(last_data_at)', $args);
            }
            $keep = array_map('strval', array_keys($devices));
            $this->db->run('DELETE FROM module_health_devices WHERE tenant_id=? AND module=?' . ($keep === [] ? '' : ' AND device_id NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')'), [$tenant, $module, ...$keep]);
        });
    }
}
```

- [ ] **Step 4: verlas pasar. Step 5: commit** `Motor: calculo del estado de los modulos, base comun`.

---

### Task 3: módulos que salen del reporte del equipo

**Files:** Modify `EngineHealthWorker.php`, `tests/engine-health.php`.

**Interfaces:** familias `control`, `notices`, `hardening`, `location`, `updates`, `inventory`, `power`. Cada una: `(array $def, array $f): array{0: array $health, 1: ?array $devices}`.

- [ ] **Step 1: pruebas que fallan**, una por fila del catálogo de estas familias, con los casos reales ya vistos: `audit_not_blocking` es aviso y no falla; `waiting_panel` es apagado; `pending_logoff` es aviso; sin el control en el reporte es `missing` con motivo `agent_old`; sin reporte, `missing` con `no_report`; un equipo con `session_capture_lost` 19 veces queda `failing` con `amount = 19`; `last_step` llega como texto.
- [ ] **Step 2: verlas fallar. Step 3: implementar.** El núcleo:

```php
    private const OFF = ['disabled', 'waiting_panel'];
    private const WARN = ['audit_not_blocking', 'pending_logoff', 'creating'];

    private function control(array $def, array $f): array
    {
        $devices = []; $fails = $warns = []; $last = null;
        foreach ($f['devices'] as $id => $d) {
            $c = $f['controls'][$id][$def['control']] ?? null; $code = $c['error_code'] ?? null;
            [$state, $reason] = $c === null ? ['missing', isset($f['controls'][$id]) ? 'agent_old' : 'no_report']
                : ($c['state'] === 'failed' ? ['failing', 'failed'] : ($c['state'] === 'unsupported' ? ['off', 'unsupported']
                : ($c['state'] === 'applied' ? ['ok', 'applied'] : (in_array($code, self::OFF, true) ? ['off', $code] : (in_array($code, self::WARN, true) ? ['ok', $code] : ['missing', 'unknown'])))));
            if ($state === 'failing') { $fails[$code ?? 'failed'] = ($fails[$code ?? 'failed'] ?? 0) + 1; }
            if ($state === 'ok' && $reason !== 'applied') { $warns[$reason] = ($warns[$reason] ?? 0) + 1; }
            if ($c !== null && ($last === null || $c['at'] > $last)) { $last = $c['at']; }
            $devices[$id] = [$state, $reason, null, $c['at'] ?? null];
        }
        // Avisos del agente en 24 h que tambien son falla de este control (restore_point_failed, time_resync_failed...).
        foreach ($def['notices'] ?? [] as $code) {
            foreach ($f['notices'][$def['control']][$code] ?? [] as $id => [$n, $at]) { if (isset($devices[$id])) { $devices[$id] = ['failing', $code, $n, $at]; $fails[$code] = ($fails[$code] ?? 0) + 1; } }
        }
        return [$this->health($devices, $fails, $warns, $last, $def), $devices];
    }

    /** Estado del modulo a partir de sus equipos: falla si hay al menos uno; apagado si ninguno trae dato. */
    private function health(array $devices, array $fails, array $warns, ?string $last, array $def, ?int $expected = null): array
    {
        $count = array_count_values(array_column($devices, 0)); $with = ($count['ok'] ?? 0) + ($count['failing'] ?? 0) + ($count['off'] ?? 0);
        $failures = [];
        foreach ($fails as $code => $n) { $failures[] = ['code' => (string) $code, 'step' => $def['fail_step'] ?? 0, 'warn' => false, 'amount' => $n]; }
        foreach ($warns as $code => $n) { $failures[] = ['code' => (string) $code, 'step' => $def['fail_step'] ?? 0, 'warn' => true, 'amount' => $n]; }
        $state = $fails !== [] ? 'failing' : (($count['ok'] ?? 0) === 0 ? 'off' : 'ok');
        $steps = $def['steps'];
        if ($fails !== []) { $steps[$def['fail_step'] ?? 0] = 'failing'; } elseif ($warns !== []) { $steps[$def['fail_step'] ?? 0] = 'warn'; } elseif ($state === 'off') { $steps = array_map(static fn (string $s): string => $s === 'na' ? 'na' : 'off', $steps); }
        return ['state' => $state, 'with_data' => $with, 'expected' => $expected ?? count($devices), 'last_data_at' => $last, 'steps' => $steps, 'failures' => $failures, 'facts' => $count];
    }
```

`notices`: por equipo, la suma de los códigos de `def['codes']`; `failing` si es mayor que cero, con `amount`; `expected` son todos los activos. `hardening`: de `device_hardening_status` y `PersonFunctions::step`. `location`: `control` sobre `Location` más los puntos de 24 h de `device_locations` (`sin coordenada` y `fuera` como avisos). `updates`: `control` sobre `UpdateManager` más el reparto de `agent_version` en `facts`. `inventory`: `failing` por campo que no llega de **ningún** equipo, aviso si falta en algunos. `power`: `control` sobre `PowerScheduler` más `power_schedule_runs` de 30 días.

- [ ] **Step 4: verlas pasar. Step 5: commit** `Motor: modulos del reporte del equipo`.

---

### Task 4: módulos del servidor y de One

**Files:** Create `src/AccessLogTail.php`. Modify `EngineHealthWorker.php`, `tests/engine-health.php`.

**Interfaces:** familias `activity`, `calls`, `people`, `sites`, `classes`, `commands`, `reception`, `productivity`, `doors`, `absences`, `compliance`, `absent`. `AccessLogTail::__construct(string $path, int $bytes)`, `count(\DateTimeImmutable $since): ?array{ok:int,rejected:array<int,int>,last_at:?string}` (`null` si no se puede leer).

- [ ] **Step 1: pruebas que fallan.** Entre ellas: una persona con equipo en línea y sin `episode_daily` hoy es falla de `apps`; `recepcion` con 3 respuestas 503 a `/v1/client/sync` en el archivo de prueba queda `failing` con `amount = 3`; con el archivo ausente o sin permiso, `unknown` y no `ok`; el archivo rotado a mitad de vuelta no rompe; no se cuentan rutas del panel ni se guarda ninguna IP; `ausencias` sin fuente es `off` y con fuente y cero filas es `failing`; `productividad` usa `CronRun::health`.
- [ ] **Step 2: verlas fallar. Step 3: implementar.** `AccessLogTail`:

```php
/** Cuenta, en el final del registro de accesos, las respuestas a los equipos. No guarda direcciones ni rutas completas. */
final class AccessLogTail
{
    public function __construct(private string $path, private int $bytes) {}
    public function count(\DateTimeImmutable $since): ?array
    {
        if (!is_readable($this->path) || ($h = @fopen($this->path, 'rb')) === false) { return null; }
        try {
            fseek($h, -min($this->bytes, (int) (fstat($h)['size'] ?? 0)), SEEK_END);
            $out = ['ok' => 0, 'rejected' => [], 'last_at' => null];
            while (($line = fgets($h)) !== false) {
                if (!preg_match('~\[([^\]]+)\] "(?:POST|GET) /v1/client/[^ ]* [^"]*" (\d{3})~', $line, $m)) { continue; }
                $at = \DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $m[1]);
                if ($at === false || $at < $since) { continue; }
                $code = (int) $m[2];
                if ($code < 400) { $out['ok']++; } else { $out['rejected'][$code] = ($out['rejected'][$code] ?? 0) + 1; }
                $out['last_at'] = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            return $out;
        } finally { fclose($h); }
    }
}
```

La ruta sale de `Config::get('ACCESS_LOG')`; vacía, `recepcion` queda `unknown` con `not_configured`. En devkeep: `/var/log/apache2/domains/devkeep.azclegal.com.log` [Seguro: la cuenta keeper la puede leer].

- [ ] **Step 4: verlas pasar. Step 5: commit** `Motor: modulos del servidor y de One`.

---

### Task 5: tarea programada

**Files:** Create `config/health-cron.php`. Modify `src/CronRun.php` (`JOBS['health'] = ['label' => 'Estado de los módulos', 'every' => 'cada 10 minutos', 'stale_minutes' => 30]`), YAML (enum de trabajos si lo hay), `tests/engine-health.php`.

- [ ] **Step 1: pruebas que fallan:** por web responde 404; una vuelta deja `cron_runs.status = 'ok'`; si el trabajo lanza un error queda `failed` y sale con código 1; Salud del servidor muestra la tarea y la marca atrasada a los 31 minutos.
- [ ] **Step 2: verlas fallar. Step 3: implementar** (mismo molde de `productivity-cron.php`):

```php
<?php
declare(strict_types=1);
// Estado de los modulos del motor. Cron: 7-59/10 * * * * (minutos 7, 17, 27...), fuera del calculo de productividad.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{AccessLogTail,Config,CronRun,Database,EngineHealthWorker,Util};
$db = null;
try {
    $db = new Database(); CronRun::start($db, 'health'); $path = Config::get('ACCESS_LOG');
    $result = (new EngineHealthWorker($db, $path === '' ? null : new AccessLogTail($path, EngineHealthWorker::LOG_BYTES)))->run();
    isset($result['skipped']) ? CronRun::skipped($db, 'health') : CronRun::ok($db, 'health');
    echo Util::json($result) . PHP_EOL;
} catch (Throwable $e) {
    try { CronRun::fail($db ?? new Database(), 'health', $e); } catch (Throwable) {}
    fwrite(STDERR, 'health_failed: ' . get_class($e) . ': ' . CronRun::clean($e->getMessage()) . PHP_EOL); exit(1);
}
```

- [ ] **Step 4: verlas pasar. Step 5: commit** `Motor: tarea de estado de los modulos`.

---

### Task 6: lecturas

**Files:** Create `src/EngineHealth.php`. Modify `AdminApi.php`, `Application.php` (`READ_ONLY`), YAML, `tests/engine-health.php`.

**Interfaces:**
- `GET /engine/modules?tenant_id=` → `{generated_at, calculated_at, stale, data:[{code,name,brings,from,origin,state,with_data,expected,last_data_at,steps:[{state,text}],failures:[{code,step,warn,amount}],companies:[{id,name,state}]}], failed}`. Con varias empresas: el peor estado y la suma de equipos. `stale` es verdadero con más de 30 minutos (lo dice la especificación).
- `GET /engine/modules/{code}?tenant_id=&cursor=&limit=` → lo mismo del módulo, `facts` y `devices:[{tenant_id,device_id,hostname,user:{id,name},state,reason,amount,last_data_at}]`, 50 por página, primero los que fallan.
- `GET /users/{id}/diagnosis` → `{user_id, device_id|null, calculated_at, data:[{code,name,state,reason,amount,last_data_at}]}`.
- Las tres: `x-platform-only`, sesión del panel, fuera del Portal. Las dos primeras, `x-multi-tenant`.

- [ ] **Step 1: pruebas que fallan:** permisos (cliente 403, otra empresa 404, módulo que no existe 404); dos empresas se suman y muestran el peor estado; un equipo de otra empresa no aparece; páginas sin repetir; sin ninguna vuelta todavía, `calculated_at = null` y `data` vacío, sin error; `diagnosis` de una persona sin equipo da `device_id: null` y lista vacía; leer no escribe (conteo de filas antes y después).
- [ ] **Step 2 a 5:** fallar, implementar con `EngineApi::contexts()` (pasa a `protected` en una clase base `EngineReader` que usan las dos), pasar, commit `Motor: lecturas de modulos`.

---

### Task 7: pantalla Módulos

**Files:** Create `public/assets/motor/modulos.js`, `modulo.js`. Modify `ruta.js` (`#/modulos`, `#/m/{codigo}`), `datos.js`, `textos.js`, `public/motor/index.php` (entrada «Módulos»), `tests/motor-panel.cjs`.

| Parte del prototipo (`app.js`) | De dónde sale |
|---|---|
| «N de 31 módulos tienen algo fallando» | `data` con `state = failing` |
| Personas que enviaron hoy | `/engine/companies`, ya leído |
| Buscar y filtrar por origen | En la página, sobre `data` |
| Grupos Con fallas, Traen datos, Apagados | `state`; `unknown` va en un cuarto grupo, «No se pudo calcular», arriba |
| Camino de 5 pasos | `steps` |
| Equipos con dato | `with_data` de `expected`; nulo: «No depende de equipos» |
| Un módulo: recorrido, fallas, datos y equipos | `/engine/modules/{code}` |
| Textos de cada falla (título, explicación) | `textos.js`, por código; desconocido: «Sin detalle» |

- [ ] **Step 1: pruebas que fallan:** grupos y cuentas; búsqueda sin tildes; aviso si el cálculo tiene más de 30 minutos, con su hora; `unknown` no se pinta como bien; 503 ofrece reintentar; «Persona por persona» enlaza a la ficha; teclado, 375 px sin desborde, consola limpia.
- [ ] **Step 2 a 5:** fallar, implementar, pasar en Firefox y Chromium, commit `Motor: pantalla de modulos`.

---

### Task 8: diagnóstico en la ficha

**Files:** Modify `ficha.js`, `datos.js`, `textos.js`, `tests/motor-panel.cjs`.

- [ ] **Step 1: pruebas que fallan:** al abrir la ficha siguen siendo 10 llamadas o menos; al llegar a la sección (o pulsar «Diagnóstico» en el índice) se hace una sola más; primero las fallas; cada módulo enlaza a `#/m/{codigo}`; sin equipo, la sección lo dice; sin cálculo todavía, lo dice.
- [ ] **Step 2 a 5:** fallar, implementar con `IntersectionObserver` (y el botón del índice), pasar, commit `Motor: diagnostico en la ficha`.

---

### Task 9: comprobar y dejar listo para publicar

- [ ] **Step 1:** suite completa, navegador en Firefox y Chromium, y las pantallas contra la API real con la base de pruebas.
- [ ] **Step 2:** en devkeep, solo lecturas: correr las consultas de `fleet()` y de cada familia con 10 s de tope y anotar los tiempos aquí.
- [ ] **Step 3:** comparar los conteos con los que medí el 25 de noviembre: instalar programas (179 avisan, 8 fallan), actualizaciones (26 devueltos), endurecimiento (184 en espera, 4 hechos), ubicación (44 sin soporte), cifrado (0 de 188), ausencias (0).
- [ ] **Step 4:** variante para devkeep desde lo publicado, MD5 de cada archivo que se cambia, suite completa.
- [ ] **Step 5, con tres autorizaciones del dueño:** migración `0077`; archivos; línea del cron y `ACCESS_LOG` en el `.env` (esta última la pone él o la autoriza). Orden: migración, archivos, una vuelta a mano, cron.
- [ ] **Step 6:** vigilar una hora: tiempo de cada vuelta, 5xx y equipos sin sincronizar.

## Revisión del plan

- **Cobertura:** los 31 módulos del prototipo tienen familia. Pantallas Módulos, un módulo y diagnóstico tienen tarea. Registrar ausencias queda para la fase 5.
- **Riesgo mayor:** que el trabajo programado cargue el disco. Lo cubren la medición previa, el tope de 10 s, el minuto 7 y que las filas solo cambian si cambió algo.
- **Para volver atrás:** quitar la línea del cron. Las pantallas dirán que el cálculo está atrasado; nada más depende de esas tablas.
