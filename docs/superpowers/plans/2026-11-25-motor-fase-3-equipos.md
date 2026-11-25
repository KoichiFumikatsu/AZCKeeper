# Motor de Keeper, fase 3: Equipos. Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** ver en `/motor/` todos los equipos, decidir los que esperan aprobación y, en la ficha de un equipo, ver sus datos, quién lo ha tenido y su registro, reasignarlo y marcarlo perdido.

**Architecture:** tres lecturas nuevas (`/engine/devices`, `/engine/enrollment-requests`, `/devices/{id}/assignments`) sobre tablas que ya existen y sobre `module_health_devices`. Las escrituras son las de hoy, con la empresa del equipo en `X-Tenant-ID`. Un solo cambio de comportamiento en el servidor: reasignar deja de quitarle la llave al equipo.

**Tech Stack:** PHP 8.3, MariaDB 11.4 (pruebas en MySQL 8.4), JavaScript de módulos, OpenAPI, Playwright con Firefox.

**Especificación:** `docs/superpowers/specs/2026-11-25-keeper-motor-design.md`. **Referencia visual:** `aprobado-2026-11-25.html`, fuentes `src/plataforma.js` (`equiposLista`, `equipoUno`) y `src/faltantes.js` (`asignar`).

**Sin migración.** Sin cambios en el agente.

## Global Constraints

- Nada se publica en devkeep sin la frase literal del dueño. Sin push. Rama local `motor-1125`.
- Toda lectura nueva: sin `FOR UPDATE`, sin tocar `episodes`, 10 segundos por consulta (`EngineApi::SECONDS`), 50 filas por página (`EngineApi::PAGE`).
- Cada escritura lleva `X-Tenant-ID` de la empresa del equipo, motivo cuando afecta a una persona y queda en la auditoría.
- La cédula que escribió la persona solo se lee en la cola de aprobación, como hoy. No va en ninguna otra respuesta, registro ni captura.
- Abrir la ficha de un equipo: 6 llamadas.
- Antes de publicar, comparar el MD5 de cada archivo que se cambia con lo que hay en devkeep.

## Lo que medí en devkeep (25 de noviembre, solo lecturas)

| Dato | Valor |
|---|---|
| Equipos activos, revocados | 188, 3 |
| Conectados en 5 min, en 24 h, más de 7 días sin contacto | 147, 165, 17 |
| Versiones | 144 en 4.0.30, 43 en 4.0.28, 1 en 4.0.27 |
| Devueltos de versión | 26 |
| Sin código de activo | 139 de 188 |
| Solicitudes por aprobar | 5: 3 por número de serie ya inscrito, 2 por cédula que no existe |
| Equipos esperados cargados | 0 (la lista no se usa) |
| Personas con dos equipos activos | 9; en 7, uno lleva más de 7 días sin contacto |
| Equipos con la ubicación encendida | 2 |
| Órdenes en 30 días | 1 |
| Lista de equipos con sus fallas; con la última política | 11 ms; 15 ms |
| Registro de un equipo: el más ruidoso tiene 8.590 filas; leer 50 | 7 ms, por índice `(tenant_id, device_id, at)` |

## Tres cosas que hoy no hacen lo que dicen

**1. Reasignar corta el equipo.** `assignDevice` llama a `revokeDevice`, que anula la llave (`AdminApi.php:872-978`). El agente guarda su número de equipo, así que no vuelve a pedir alta: intenta entrar con la llave anulada y recibe 401 para siempre. El panel actual dice lo contrario («el agente vuelve a iniciar sesión»). Leído en el código; no lo ensayé en un equipo. En devkeep hay una sola reasignación, del 20 de octubre, y conserva su llave porque se hizo a mano en la base para evitar justo esto.
**Arreglo (tarea 1):** reasignar cierra las sesiones y deja la llave. La llave identifica al equipo, no a la persona. El agente ya sabe entrar de nuevo cuando le cierran la sesión (prueba `UnauthorizedSyncDeletesTokenAndRecoversWithFreshLogin`). También queda arreglado el botón del panel actual.

**2. El día del cambio queda a nombre de quien tenía el equipo.** El total del día es una sola fila por equipo y conserva la persona con la que empezó (`Ingest.php:284-315`). Las ventanas anteriores al cambio que aún no se habían enviado se rechazan. Esto **no se cambia** en esta fase; la confirmación lo dice antes de guardar.

**3. Marcar «perdido» no trae ubicación si la regla está apagada.** El servidor solo la pide cuando la regla del equipo está encendida (`DeviceLocations::directive`), y lo está en 2 de 188. El panel actual promete que «se tomará también fuera de horario». La pantalla nueva dirá cuál de los dos casos es. Encenderla al marcar perdido es una decisión aparte, de la fase 4.

## Límites que pone este plan

| Límite | Dónde | Por qué |
|---|---|---|
| Conectado: último contacto en 5 minutos | `EngineDevices::ONLINE` | Es el de hoy (`k3.js:49`); se podrá cambiar en la fase 5 |
| Sin conectar: los días de Ajustes del panel (7) | `panel_settings.install_coverage_heartbeat_days` | Ya existe, no es nuevo |
| **Nuevo:** en «Qué revisar» no sale una falla que tiene más de la mitad de los equipos de la empresa | `EngineDevices::COMMON` | Hoy 135 equipos fallan en Actividad y 131 en Sesión. Con ellas, 168 de 188 saldrían marcados y la columna no serviría; sin ellas, 36. Siguen viéndose en Módulos y en la ficha del equipo |

## Diferencias con el prototipo

| Punto | Prototipo | Este plan | Motivo |
|---|---|---|---|
| Acciones (reiniciar, apagar, bloquear, borrar) | En la ficha del equipo | Fase 4 | La tabla de fases las pone con los controles. Mientras tanto, enlace a la ficha del panel actual. Las órdenes enviadas sí se ven |
| Estado físico | Dibujado | No sale | Fase 7 |
| Estado del equipo | Conectado o No envía | Conectado, Apagado o sin red (menos de 7 días) y No envía (7 días o más) | De noche casi todos están apagados y no es una falla |
| Aprobar | Un botón | Botón que abre persona, placa y «reiniciar con aviso» | La API lo pide y el panel actual ya lo tiene. Sin eso se perderían funciones |
| Qué falla en este equipo | No está | Sección nueva en la ficha | El diagnóstico de la persona solo mira su equipo más reciente; 9 personas tienen dos |
| Instalador, llaves de alta, ajustes de inscripción y equipos esperados | No están en Equipos | Enlace a «Registrar equipos nuevos» del panel actual | El prototipo los pone en Plataforma, Empresas (fase 6) |

## Archivos

| Archivo | Qué hace |
|---|---|
| `src/EngineDevices.php` (nuevo) | `/engine/devices`, `/engine/enrollment-requests`, `/devices/{id}/assignments` |
| `src/EngineReader.php` (nuevo) | Lo que hoy repiten `EngineApi` y `EngineHealth`: contextos por empresa, tope de tiempo, cursor y falla |
| `src/EngineApi.php`, `src/EngineHealth.php` (cambian) | Pasan a heredar de `EngineReader`; sin cambio de comportamiento |
| `src/AdminApi.php` (cambia) | `assignDevice` usa `rebindDevice`; rutas nuevas |
| `src/Application.php`, `docs/architecture/openapi-v4.yaml`, `config/contract.json` (cambian) | Rutas y `READ_ONLY` |
| `public/assets/motor/{equipos,equipo}.js` (nuevos) | Pantallas |
| `ruta.js`, `datos.js`, `textos.js`, `piezas.js`, `ficha.js`, `modulo.js`, `motor.css`, `public/motor/index.php` (cambian) | Entrada «Equipos», rutas `#/equipos` y `#/e/{empresa}/{equipo}`, enlaces desde la persona y el módulo |
| `tests/engine-devices.php` (nuevo), `tests/engine.php`, `tests/admin.php`, `tests/intake.php`, `tests/motor-panel.cjs` (cambian) | Pruebas |

---

### Task 1: reasignar sin cortar el equipo

**Files:** Modify `src/AdminApi.php`, `tests/admin.php`, YAML (descripción de `/devices/{id}/assignment`), `public/assets/k3.js` (solo el texto de ayuda).

**Interfaces:**
- Produces: `AdminApi::rebindDevice(string $id): void`. `revokeDevice` queda igual y se usa solo al revocar o dar de baja.

- [ ] **Step 1: prueba que falla.** En `tests/admin.php`, después de «assignment revokes former device credentials» (que sigue valiendo: el token viejo da 401):

```php
    // La llave identifica al equipo, no a la persona: con ella entra de nuevo, ya a nombre de la nueva.
    $again = authLockRelogin($assignmentDevice, $assignmentKey); // falla si no entra
    $s = $db->one('SELECT s.user_id,a.user_id assigned FROM device_sessions s JOIN device_assignments a ON a.tenant_id=s.tenant_id AND a.id=s.assignment_id WHERE s.tenant_id=? AND s.device_id=? AND s.revoked_at IS NULL', [$tenant, Util::bin($assignmentId)]);
    check($s['user_id'] === Util::bin($member['id']) && $s['assigned'] === $s['user_id'], 'new session belongs to the new person');
    expect(request('GET', '/client/policy', null, $assignmentKey, $again['access_token']), 200, 'reassigned device reads its policy');
    check($db->one("SELECT COUNT(*) n FROM device_command WHERE tenant_id=? AND device_id=? AND status IN ('pending','delivered')", [$tenant, Util::bin($assignmentId)])['n'] == 0, 'pending orders of the former person cancelled');
```

`authLockRelogin($token, $key)` ya existe en `tests/auth-locks.php:42` (reto y entrada con la llave); `tests/smoke.php` ya lo carga.

- [ ] **Step 2: verla fallar** con 401 `invalid_signature`. Es la confirmación del hallazgo 1.
- [ ] **Step 3: implementar.**

```php
    /** Reasignar: cierra las sesiones y las ordenes de quien lo tenia. La llave sigue: identifica al equipo, no a la persona. */
    private function rebindDevice(string $id): void
    {
        $this->db->run('UPDATE devices SET auth_version=auth_version+1 WHERE tenant_id=? AND id=?',[$this->tenant,$id]);
        $this->db->run('UPDATE device_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL',[$this->tenant,$id]);
        $this->db->run("UPDATE enrollments SET status='revoked' WHERE tenant_id=? AND device_id=? AND status='pending'",[$this->tenant,$id]);
        $this->db->run("UPDATE device_command SET status='cancelled' WHERE tenant_id=? AND device_id=? AND status IN ('pending','delivered')",[$this->tenant,$id]);
    }
    private function revokeDevice(string $id): void
    {
        $this->rebindDevice($id);
        $this->db->run('UPDATE device_keys SET revoked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL',[$this->tenant,$id]);
    }
```

El orden de bloqueos cambia en `revokeDevice` (antes sesiones y llaves; ahora sesiones, inscripciones, órdenes y llaves). `Auth.php:15-26` documenta el orden del login con ticket: equipo, inscripción, sesiones, llaves. La fila del equipo se bloquea primero en los dos casos, así que no hay cruce nuevo; la prueba de concurrencia `auth-locks` lo comprueba.

- [ ] **Step 4: verla pasar,** y que sigan verdes «revoke device» y «revocation cuts client access». **Step 5: commit** `Reasignar un equipo ya no le quita la llave`.

---

### Task 2: base común de las lecturas

**Files:** Create `src/EngineReader.php`. Modify `EngineApi.php`, `EngineHealth.php`.

**Interfaces:**
- Produces: `abstract class EngineReader { __construct(Database, array $c, Request); protected contexts(string $permission, string $operation, ?string $only): array; protected limited(callable): mixed; protected cut(array $rows): array; protected failure(array $c, \PDOException $e): array; protected static today/yesterday/midnight }`.

- [ ] **Step 1:** las 571 comprobaciones actuales del motor son la prueba; no cambia ninguna.
- [ ] **Step 2:** mover sin reescribir. `EngineApi::contexts()` queda como `contexts('usuarios.ver','listUsers')`; `EngineHealth` como `contexts('equipos.ver','listTenantDevices')`.
- [ ] **Step 3:** 571 verdes. **Step 4: commit** `Motor: base comun de las lecturas`.

---

### Task 3: lista de equipos

**Files:** Create `src/EngineDevices.php`, `tests/engine-devices.php`. Modify `AdminApi.php`, `Application.php`, YAML.

**Interfaces:**
- `GET /engine/devices?tenant_id=&firm_id=&device_id=&q=&filter=&cursor=&limit=`
  - `filter`: `rolled_back | silent | lost | paused`. `firm_id` y `device_id` exigen `tenant_id`.
  - Responde `{generated_at, calculated_at, counts:{total, online, day, silent, rolled_back, lost, paused, pending_requests}, versions:[{version, devices}], data:[EngineDevice], next_cursor, failed}`.
  - `EngineDevice`: `{tenant_id, tenant_name, id, hostname, asset_code, agent_version, last_seen_at, state, user:{id,name}, firm, site, release_ring, release_pause_reason, lost_at, lost_reason, location_on, failures:[{module, reason, amount, common}]}`.
  - `state`: `online` (contacto en 5 min), `recent` (menos de los días de Ajustes), `silent` (esos días o más, o nunca).
  - `common`: la falla está en más de la mitad de los equipos activos de esa empresa.
  - Orden: perdidos, `silent`, con falla propia, el resto; dentro, por nombre.
- `x-multi-tenant`, `x-platform-only`, permiso `equipos.ver`, sesión del panel.

- [ ] **Step 1: pruebas que fallan.** (1) tres estados con contacto a 4 min 59 s, 5 min 1 s y 7 días; con Ajustes en 3 días, cambia; (2) `counts` y `versions` no cambian con `filter` y sí con `tenant_id`, `firm_id` y `q`; (3) `rolled_back` sale de `module_health_devices` (`actualizaciones`, `release_rolled_back`); (4) una falla en 5 de 8 equipos es `common`, en 4 de 8 no; (5) `location_on` es la de la última política publicada; (6) un equipo revocado no sale; (7) dos empresas: cada una con lo suyo, sin repetir entre páginas; (8) cliente 403, empresa ajena 404, firma ajena 404; (9) con `%` y `_` en la búsqueda, literales; busca por nombre, placa y persona; (10) sin ninguna vuelta de salud, `failures = []` y `calculated_at = null`; (11) una empresa que falla se nombra y las demás se ven; (12) `pending_requests` es `null` si la cuenta no tiene `equipos.enrolar`.
- [ ] **Step 2: verlas fallar. Step 3: implementar.** Una consulta por empresa:

```php
$rows = $this->db->run("SELECT d.id,d.hostname,d.asset_code,d.agent_version,d.last_seen_at,d.release_ring,d.release_pause_reason,d.lost_at,d.lost_reason,
        u.id user_id,u.display_name,u.firm_id,f.name firm_name,u.site_id,s.name site_name,
        COALESCE(JSON_EXTRACT(p.document,'$.location_tracking'),FALSE) location_on
    FROM devices d JOIN users u ON u.tenant_id=d.tenant_id AND u.id=d.user_id
    LEFT JOIN org_units f ON f.tenant_id=u.tenant_id AND f.id=u.firm_id LEFT JOIN org_units s ON s.tenant_id=u.tenant_id AND s.id=u.site_id
    LEFT JOIN effective_policies p ON p.tenant_id=d.tenant_id AND p.device_id=d.id AND p.policy_version=(SELECT MAX(x.policy_version) FROM effective_policies x WHERE x.tenant_id=d.tenant_id AND x.device_id=d.id)
    WHERE d.tenant_id=? AND d.status='active' AND $where", [$c['tenant_id'], ...$args])->fetchAll();
$failures = $this->db->run("SELECT device_id,module,reason,amount FROM module_health_devices WHERE tenant_id=? AND state='failing'", [$c['tenant_id']])->fetchAll();
```

Medido en devkeep con los 188 equipos, incluida la última política: 15 ms, por índice.

- [ ] **Step 4: verlas pasar. Step 5: commit** `Motor: lista de equipos`.

---

### Task 4: por aprobar

**Files:** Modify `EngineDevices.php`, `AdminApi.php`, YAML, `tests/engine-devices.php`, `tests/intake.php`.

**Interfaces:**
- `GET /engine/enrollment-requests?tenant_id=&status=&cursor=&limit=` (`status`: `pending` por defecto, `approved`, `rejected`). Responde `{generated_at, counts:{pending, approved, rejected}, data:[EngineRequest], next_cursor, failed}`.
- `EngineRequest` = `EnrollmentRequest` más `tenant_id`, `tenant_name`, `same_device: {id, hostname, user:{id,name}, last_seen_at} | null` (equipo activo con ese número de serie) y `recovers` (verdadero si aprobar con la persona sugerida recupera ese equipo en vez de crear otro).
- `x-multi-tenant`, `x-platform-only`, permiso `equipos.enrolar` con alcance de toda la empresa (`requireFull`), como hoy. Empresa sin ese permiso: no sale.

- [ ] **Step 1: pruebas que fallan.** (1) las cinco alertas salen con su código; (2) serie repetida con la misma persona: `recovers = true` y `same_device` es el anterior; con otra persona, `recovers = false`; con dos equipos activos de esa serie, `false`; (3) una cuenta con alcance de una sede no ve ninguna; (4) dos empresas, sin cruzarse; (5) en `intake.php`, **la que hoy no existe**: reinstalar un equipo (misma serie, llave nueva), aprobar con la persona sugerida, entrar con el ticket: mismo `device_id`, llave vieja anulada, una sola fila activa, sesiones anteriores cerradas, `device.key_recovered` en la auditoría y un envío aceptado.
- [ ] **Step 2 a 5:** fallar, implementar, pasar, commit `Motor: equipos por aprobar`.

La prueba (5) es la más importante de la fase: es lo que necesitan 3 equipos de devkeep y nadie lo ha probado.

---

### Task 5: quién lo ha tenido

**Files:** Modify `EngineDevices.php`, `AdminApi.php`, `Application.php`, YAML, `tests/engine-devices.php`.

**Interfaces:**
- `GET /devices/{id}/assignments` → `{device_id, data:[{user:{id,name}|null, starts_at, ends_at, reason, origin}]}`, la más reciente primero. `origin`: `enrollment` o `panel`. `user = null` si esa persona queda fuera del alcance de la cuenta. De una empresa (`X-Tenant-ID`), `equipos.ver`, `x-platform-only`, fuera del Portal. En la lista `READ_ONLY`.

- [ ] **Step 1: pruebas que fallan:** tres asignaciones en orden; una persona fuera de alcance sale sin nombre; otra empresa 404; por el Portal 404; el motivo libre no se recorta.
- [ ] **Step 2 a 5:** fallar, implementar, pasar, commit `Motor: quien ha tenido un equipo`.

---

### Task 6: pantalla Equipos

**Files:** Create `public/assets/motor/equipos.js`. Modify `ruta.js` (`#/equipos`), `datos.js`, `textos.js`, `motor.css`, `public/motor/index.php` (entrada «Equipos» entre Personas y Módulos), `tests/motor-panel.cjs`.

| Parte del prototipo (`equiposLista`) | De dónde sale |
|---|---|
| «N de M equipos están conectados» | `counts.online`, `counts.total` |
| Conectados en 24 h, sin conectar, versiones | `counts.day`, `counts.silent`, `versions` |
| Buscar por equipo o persona; filtros Todos, Por aprobar, Devueltos de versión, Sin conectar N días | `q`, `filter`, `counts`. «Perdidos» y «Pausados» salen solo si hay alguno |
| Por aprobar: equipo, pide asignarse a, por qué está detenido, qué hacer, decisión | `/engine/enrollment-requests`; textos en `textos.js` por código de alerta |
| Tabla de equipos | `data` |
| Qué revisar | Perdido; «Sin conectar desde…»; fallas propias por nombre (dos y «y N más»); versión pausada; «Nada» |

**Aprobar:** abre en la misma fila «A nombre de» (la sugerida, o cédula o correo), «Placa (opcional)» y «Reiniciar con aviso de 5 minutos para cambiar el nombre» (solo si la placa da un nombre válido y el agente lo muestra). Con `recovers`, dice «Es el mismo equipo de antes: se recupera y no se crea otro». Con serie repetida y otra persona, avisa que quedarían dos equipos activos. **Rechazar:** pide confirmar.

- [ ] **Step 1: pruebas que fallan:** cuentas y filtros; búsqueda con espera y foco conservado; aprobar envía `X-Tenant-ID` de esa empresa y no de otra; la cédula solo se ve al abrir la decisión; doble clic no envía dos veces; 409 (otro ya decidió) recarga y lo dice; 422 marca el campo; tras aprobar dice «esperando que el equipo se conecte», no «listo»; sin permiso de aprobar, la sección no sale; error 503 ofrece reintentar; empresa sin equipos; teclado, 375 px sin desbordes, sin consola de errores.
- [ ] **Step 2 a 5:** fallar, implementar, pasar en Firefox y Chromium, commit `Motor: pantalla de equipos`.

---

### Task 7: ficha del equipo

**Files:** Create `public/assets/motor/equipo.js`. Modify `ruta.js` (`#/e/{empresa}/{equipo}`), `datos.js`, `textos.js`, `ficha.js` y `modulo.js` (enlace al equipo), `tests/motor-panel.cjs`.

| Sección | Lectura |
|---|---|
| Título, estado, quién lo tiene, último contacto | `/engine/devices?tenant_id=&device_id=` |
| Qué falla en este equipo | La misma (`failures`, con las comunes marcadas «le pasa a N equipos») y enlace a `#/m/{codigo}` |
| Datos del equipo | `/devices/{id}`: los de la ficha de la persona, más política aplicada y grupo de actualización |
| Órdenes enviadas | `/devices/{id}/commands`; enlace a las acciones del panel actual |
| Quién lo ha tenido | `/devices/{id}/assignments` |
| Asignar a otra persona | Buscador sobre `/engine/people?tenant_id=&q=`; `POST /devices/{id}/assignment` con `If-Match` e `Idempotency-Key` |
| Marcar como perdido, cerrar el caso | `PUT /devices/{id}/lost` |
| Registro del equipo | `/audit/client-logs?device_id=&limit=50`, con filtro Todo, Avisos o Errores y «Ver más» |

**Antes de reasignar se lee:** quién lo tiene y quién lo recibe; «El total de hoy queda a nombre de X; desde mañana cuenta para Y»; «Las órdenes pendientes se cancelan»; si Y ya tiene un equipo, cuál. El motivo es obligatorio (el panel actual pone uno por defecto).

**Antes de marcar perdido se lee** uno de dos textos, según `location_on`: «Desde ahora se toma la ubicación a toda hora, también fuera del horario, hasta cerrar el caso» o «La ubicación de este equipo está apagada: marcarlo no trae ningún punto. Sirve para dejarlo señalado». Se escribe PERDIDO para confirmar, como hoy. Nada se bloquea ni se borra desde ahí.

- [ ] **Step 1: pruebas que fallan:** 6 llamadas al abrir; cada sección con su error y su reintento; los dos textos de perdido; sin motivo no se envía; `If-Match` con la versión leída y 412 muestra que otra persona lo cambió; tras reasignar se lee todo de nuevo y dice «el equipo entra solo en su próximo envío»; el foco vuelve al botón; equipo de otra empresa o que no existe, mensaje; registro sin filas; enlaces desde la persona y desde el módulo; teclado, 375 px, consola limpia.
- [ ] **Step 2 a 5:** fallar, implementar, pasar en Firefox y Chromium, commit `Motor: ficha del equipo`.

---

### Task 8: comprobar y dejar listo para publicar

- [ ] **Step 1:** suite completa, navegador en los dos, y las pantallas contra la API real con la base de pruebas.
- [ ] **Step 2:** en devkeep, solo lecturas: `EXPLAIN` y tiempo de las tres consultas nuevas; anotarlos aquí.
- [ ] **Step 3:** comparar con lo que medí: 188 activos, 26 devueltos, 17 sin conectar, 5 por aprobar, 3 con `recovers`; y 10 equipos al azar contra la ficha del panel actual.
- [ ] **Step 4:** variante para devkeep desde lo publicado, MD5 de cada archivo, suite completa.
- [ ] **Step 5, con la frase del dueño:** archivos. Sin migración ni tareas nuevas.
- [ ] **Step 6, con el dueño:** reasignar **un** equipo de prueba y devolverlo, mirando que entre solo en su próximo envío (o al reiniciar el servicio). Mientras no se haga, no usar el botón en un equipo de una persona.
- [ ] **Step 7:** vigilar una hora: 5xx, equipos sin sincronizar y 401 en `/v1/client/login`.

## Revisión del plan

- **Cobertura:** lista, por aprobar, ficha, asignar, perdido y registro tienen tarea. Las acciones quedan en la fase 4 y el estado físico en la 7, como dice la especificación.
- **Riesgo mayor:** la tarea 1 cambia quién puede entrar después de reasignar. Lo cubren la prueba con login real, que la revocación no cambia y el ensayo con un equipo de prueba.
- **Para volver atrás:** restaurar los archivos. No hay datos nuevos que deshacer.

## Decisiones que pide este plan

1. Reasignar deja de quitarle la llave al equipo (tarea 1). Recomendado: sí.
2. No listar en «Qué revisar» las fallas que tiene más de la mitad de los equipos. Recomendado: sí.
3. Las acciones remotas se quedan en la fase 4 y el instalador en la 6, con enlace al panel actual mientras tanto. Recomendado: sí.

## Resultado (25 de noviembre, 22:06 UTC, sin publicar)

Aprobado por el dueño con las tres decisiones. Construido en `motor-1125`.

- **Tarea 1:** la prueba vio el 401 antes del arreglo (llave anulada). Está en `tests/engine-devices.php` y no en `tests/admin.php`, para que corra en la vuelta corta del motor; la de `admin.php` sigue igual.
- **Tarea 4:** la prueba de reinstalar y recuperar el mismo equipo pasa: mismo `device_id`, una llave, la vieja fuera y un envío aceptado.
- **Medido en devkeep, solo lecturas, con las clases nuevas desde una carpeta temporal:** lista de 188 equipos en 4 páginas, 44, 26, 19 y 18 ms, sin repetir. 149 conectados, 165 en 24 h, 17 sin conectar, 26 devueltos. 36 con falla propia; Actividad (133) y Sesión (131) salen como comunes. Por aprobar: 18 ms, 5, y las 3 de serie repetida con `recovers`. Quién lo ha tenido: 2 ms. 10 equipos al azar iguales a la base y a su asignación vigente.
- **Suite completa:** 9.531 comprobaciones. **Navegador:** 254 en Firefox y 254 en Chromium.
- **Contra la API real (base de pruebas):** aprobar la reinstalación, rechazar, reasignar, perdido y cerrar el caso, cinco veces seguidas sin error. Ese ensayo encontró una falla que las simuladas no veían: al guardar, la ficha se rehacía entera y el siguiente clic caía en otro lugar. Ahora se relee y se pinta en su lugar; tiene prueba.
- **Registro del equipo:** los 26 códigos que llegaron en 3 días tienen texto. Uno desconocido se muestra tal cual, porque es para soporte.
- **Falta:** la variante para devkeep, la frase del dueño, y reasignar un equipo de prueba con él (paso 6).
