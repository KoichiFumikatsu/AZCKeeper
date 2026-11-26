# Equipos entregados: la cédula manda sobre la serie. Plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** cuando un equipo ya inscrito se formatea y se entrega a otra persona, Keeper sugiere a quien escribió su cédula al instalar. Al aprobar, el registro viejo pasa a esa persona con su historial, sin crear un duplicado.

**Architecture:** `DeviceIntake::evaluate()` reconoce la alerta nueva `serial_handed_over`. `DeviceIntake::handOver()` mueve el equipo viejo dentro de la aprobación, y `ticket()` lo recupera como hoy. `EngineDevices::requests()` anuncia `moves_device`. `Auth::login` recompila la política de un equipo recuperado. La pantalla del motor y el panel actual muestran los textos nuevos. Una revisión de solo lectura en devkeep clasifica los 5 pares de series repetidas.

**Tech Stack:** PHP 8.3, MariaDB 11.4 (pruebas en MySQL 8.4), JavaScript de módulos, OpenAPI, Playwright con Firefox y Chromium.

**Origen:** conversación del 26 de noviembre con el dueño. Él confirmó: «así es como funcionamos siempre». En AZC, IT da un equipo nuevo a una persona, formatea el viejo (o le cambia el disco) y se lo entrega a otra. **Sin migración:** `enrollment_requests.alert` es `VARCHAR(80)`, según `migrations/0023_device_intake.sql:71`. **Sin cambios en el agente.**

## Global Constraints

- Una serie ya conocida nunca se aprueba sola, ni con `self_identify_auto_confirm` encendido.
- Solo se mueve un equipo que dejó de conectarse antes de que llegara la solicitud: `last_seen_at` NULL o menor que `enrollment_requests.created_at`. Si sigue conectándose, es otro computador con la misma serie y no se toca. Queda como hoy, con el aviso «quedarían dos equipos activos».
- Lo anterior sigue siendo de quien lo tenía. Se cierra su asignación (`ends_at`) y se abre otra; no se reescribe nada pasado.
- Sin cédula escrita, o con una cédula que no es de nadie, se sugiere a la dueña del equipo, como hoy.
- La cédula escrita solo se lee en la cola de aprobación, como hoy. No va en la lista, en los registros ni en las capturas.
- Textos de pantalla en español simple. El aviso del panel actual (`public/assets/intake.js`) es una frase.
- Nada se publica en devkeep sin la frase literal del dueño. Sin push. Rama local `motor-1125`, variante `motor-1125-devkeep`.
- En devkeep solo `SELECT`, con `SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED` y `max_statement_time=10`. Nunca imprimir cédulas.
- Cada commit termina con `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Pruebas: `cd backend-v4` y luego:
  - Motor: `KEEPER_TEST_ENGINE_ONLY=1 powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090` (unos 2 min).
  - Navegador: `KEEPER_PLAYWRIGHT_MODULE=C:/Users/FumiWork/proyectos/portal-azc/node_modules/playwright KEEPER_BROWSER=firefox node tests/motor-panel.cjs` (y `chromium`).
  - Contrato: `python tests/export-contract.py`.

## Lo que se vio en devkeep (26 de noviembre, solo lecturas)

| Solicitud | La serie era de (ya usa otro equipo) | La cédula escrita es de | Viejo, último contacto | Solicitud desde |
|---|---|---|---|---|
| DESKTOP-LOHA9MK (aprobada el 26 a nombre de la dueña, sin conectarse) | María Alejandra Collazos (DESKTOP-84C08O0) | Ronald Martínez | 4 nov. | 5 nov. |
| DESKTOP-MB93HE8 | Laura Estrada (DESKTOP-AJ4K4F1) | Ana Susen Cárdenas | 18 nov. | 20 nov. |
| DESKTOP-27PO8JD | Juan Sebastián Santiago (DESKTOP-8F6565S) | Isabella Ordóñez | 16 nov. | 23 nov. |

Las tres series tienen 7 caracteres, ninguna es genérica y cada una pertenece a un solo equipo. En la flota hay además 5 series repetidas entre 10 equipos activos (Tarea 6).

DESKTOP-LOHA9MK ya está aprobada y este plan no la cambia. El dueño eligió dejar que se conecte y reasignarla a Ronald desde la ficha del equipo.

## Archivos

| Archivo | Qué cambia |
|---|---|
| `backend-v4/src/DeviceIntake.php` | `evaluate()`: alerta `serial_handed_over`. Nuevos `handOver()` y `HANDOVER_REASON`. La aprobación llama a `handOver()` |
| `backend-v4/src/EngineDevices.php` | `requests()`: `moves_device`. `assignments()`: origen `handover` |
| `backend-v4/src/Auth.php` | Un equipo recuperado recompila su política al entrar |
| `docs/architecture/openapi-v4.yaml`, `backend-v4/config/contract.json` | Alerta nueva, `moves_device` y origen `handover` |
| `backend-v4/public/assets/motor/textos.js`, `equipos.js`, `equipo.js` | Textos de «Por aprobar», la decisión y la historia |
| `backend-v4/public/assets/intake.js` | Texto de la alerta nueva en el panel actual |
| `backend-v4/tests/engine-handover.php` (nuevo) | Pruebas de las tareas 1 a 4 |
| `backend-v4/tests/smoke.php`, `backend-v4/tests/engine-devices.php` | Cargar y llamar las pruebas nuevas |
| `backend-v4/tests/motor-panel.cjs` | Datos y comprobaciones de la pantalla |

---

### Task 1: La cédula de otra persona marca el equipo como entregado

**Files:**
- Create: `backend-v4/tests/engine-handover.php`
- Modify: `backend-v4/tests/smoke.php:8` (cargar el archivo nuevo)
- Modify: `backend-v4/tests/engine-devices.php:149-152` (llamar la prueba)
- Modify: `backend-v4/src/DeviceIntake.php:118-120`
- Modify: `docs/architecture/openapi-v4.yaml` (los dos `enum` de `alert`), `backend-v4/config/contract.json`

**Interfaces:**
- Produces: valor de alerta `'serial_handed_over'`. En ese caso `suggested_user_id` = la persona de la cédula y `match_kind = 'document'`. Si la cédula es de la dueña: `alert = 'serial_already_enrolled'` con `match_kind = 'document'`. Ayuda de prueba `handoverFixture(Database $db): array` con las claves `o, t, tid, platform, h, secret, first, old, device`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `backend-v4/tests/engine-handover.php`:

```php
<?php
declare(strict_types=1);
use Keeper\{Database,Util,Validator};

// Equipos entregados (plan 2026-11-26): en AZC el equipo viejo se formatea y se entrega a otra persona.

/** bl1 tiene PC-HO (serie SN-HO-1) inscrito y conectado. Cedulas: bl1 6060606060, bl2 7070707070. */
function handoverFixture(Database $db): array
{
    $o = accessOrg($db); $t = $o['tenant']; $tid = Util::id($t); $platform = sharedPlatform($db); $h = ['x-tenant-id' => $tid];
    $secret = 'kek_' . Util::b64(random_bytes(32)); $db->run('INSERT INTO enrollment_keys (tenant_id,id,key_hash,hint) VALUES (?,?,?,?)', [$t, Util::bin(Util::uuid()), hash('sha256', $secret, true), substr($secret, 4, 6)]);
    $db->run("INSERT INTO user_external_refs (tenant_id,user_id,source,external_ref) VALUES (?,?,'document','6060606060'),(?,?,'document','7070707070')", [$t, $o['bl1']['id'], $t, $o['bl2']['id']]);
    $first = keypair(); $ask = expect(intakeAsk($secret, $first, 'SN-HO-1', 'PC-HO'), 200, 'first request');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask['request_id']}/approve", ['person' => '6060606060', 'asset_code' => null], $h), 200, 'approve the first');
    $old = intakeLogin(expect(intakeAsk($secret, $first, 'SN-HO-1', 'PC-HO'), 200, 'first poll')['enrollment_ticket'], $first, 'PC-HO'); policy($db, $old);
    $device = Util::bin($old['device_id']);
    $db->run("UPDATE devices SET specs='{\"serial_number\":\"SN-HO-1\"}' WHERE tenant_id=? AND id=?", [$t, $device]);
    return compact('o', 't', 'tid', 'platform', 'h', 'secret', 'first', 'old', 'device');
}

function engineHandoverEvaluateTests(Database $db): void
{
    $before = $GLOBALS['checks']; ['o' => $o, 't' => $t, 'secret' => $secret] = handoverFixture($db);
    $row = fn (string $host): array => $db->one('SELECT alert,match_kind,suggested_user_id,status FROM enrollment_requests WHERE tenant_id=? AND hostname=?', [$t, $host]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-SIN'), 200, 'no document');
    $r = $row('PC-SIN'); check($r['alert'] === 'serial_already_enrolled' && $r['match_kind'] === 'none' && $r['suggested_user_id'] === $o['bl1']['id'], 'no document: the owner, as before');
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-SUYA', '6060606060'), 200, 'owner document');
    $r = $row('PC-SUYA'); check($r['alert'] === 'serial_already_enrolled' && $r['match_kind'] === 'document' && $r['suggested_user_id'] === $o['bl1']['id'], 'the owner document confirms it is hers');
    $db->run('INSERT INTO enrollment_settings (tenant_id,self_identify_auto_confirm) VALUES (?,TRUE) ON DUPLICATE KEY UPDATE self_identify_auto_confirm=TRUE', [$t]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'another person document');
    $r = $row('PC-ENTREGADO'); check($r['alert'] === 'serial_handed_over' && $r['match_kind'] === 'document' && $r['suggested_user_id'] === $o['bl2']['id'] && $r['status'] === 'pending', 'another person document: handed over, suggested to whoever wrote it, never approved alone');
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-RARA', '1112223334'), 200, 'unknown document');
    $r = $row('PC-RARA'); check($r['alert'] === 'serial_already_enrolled' && $r['suggested_user_id'] === $o['bl1']['id'], 'a document of nobody: the owner, as before');
    echo 'PASS engine handover evaluate (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En `backend-v4/tests/smoke.php`, debajo de `require __DIR__ . '/engine-devices.php';` (línea 8):

```php
require __DIR__ . '/engine-handover.php';
```

En `backend-v4/tests/engine-devices.php`, el envoltorio queda:

```php
function engineDeviceTests(Database $db): void
{
    engineReassignTests($db); engineDeviceListTests($db); engineRequestTests($db); engineAssignmentHistoryTests($db);
    engineHandoverEvaluateTests($db);
}
```

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor (Global Constraints).
Expected: `FAIL: the owner document confirms it is hers`. Es la primera que falla: hoy `match_kind` queda en `none`. La suite se detiene en la primera falla.

- [ ] **Step 3: Implementar**

En `backend-v4/src/DeviceIntake.php`, cambiar el bloque de las líneas 118-120:

```php
        } elseif ($row['serial_number'] !== null && ($known = $this->knownSerial($tenant, $row['serial_number']))) {
            // Misma serie que un equipo ya enrolado: reinstalacion o suplantacion. Nunca se aprueba solo.
            $set = ['match_kind' => 'none', 'alert' => 'serial_already_enrolled', 'suggested_user_id' => $known['user_id'], 'expected_device_id' => null, 'asset_code' => null];
```

por:

```php
        } elseif ($row['serial_number'] !== null && ($known = $this->knownSerial($tenant, $row['serial_number']))) {
            // Misma serie que un equipo ya enrolado. Nunca se aprueba solo. En AZC el equipo viejo se formatea y se entrega
            // a otra persona: si la cedula escrita es de una sola persona activa que no es la duena, se lo entregaron a ella.
            $set = ['match_kind' => 'none', 'alert' => 'serial_already_enrolled', 'suggested_user_id' => $known['user_id'], 'expected_device_id' => null, 'asset_code' => null];
            $users = $row['claimed_document'] === null ? [] : $this->documentUsers($tenant, $row['claimed_document']);
            if (count($users) === 1) {
                $set = $users[0] === $known['user_id'] ? ['match_kind' => 'document'] + $set
                    : ['match_kind' => 'document', 'alert' => 'serial_handed_over', 'suggested_user_id' => $users[0]] + $set;
            }
```

Contrato, en `docs/architecture/openapi-v4.yaml`:
- En `EngineRequest.properties.alert`: `enum: [serial_already_enrolled, serial_handed_over, duplicate_serial, document_not_found, document_ambiguous, person_excluded]`.
- En `EnrollmentRequest.properties.alert.anyOf[0].enum`, agregar `- serial_handed_over` después de `- serial_already_enrolled`.

Luego `python tests/export-contract.py`.

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor.
Expected: una línea `PASS engine handover evaluate (...)` y `ENGINE SMOKE PASS`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/tests/engine-handover.php backend-v4/tests/smoke.php backend-v4/tests/engine-devices.php backend-v4/src/DeviceIntake.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json
git commit -m "Alta: la cedula de otra persona marca el equipo como entregado

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 2: «Por aprobar» dice si aprobar pasa el equipo viejo

**Files:**
- Modify: `backend-v4/src/EngineDevices.php:133-138` (`requests()`)
- Modify: `docs/architecture/openapi-v4.yaml` (`EngineRequest` y la descripción de `getEngineEnrollmentRequests`), `backend-v4/config/contract.json`
- Test: `backend-v4/tests/engine-handover.php`, `backend-v4/tests/engine-devices.php`

**Interfaces:**
- Consumes: `handoverFixture()` y la alerta `serial_handed_over` (Task 1).
- Produces: campo `moves_device: bool` en cada `EngineRequest`. Vale `true` cuando aprobar con la persona sugerida pasa `same_device` a esa persona: no lo recupera la misma persona, la serie es de un solo equipo activo y ese equipo está callado desde antes de la solicitud. Es la misma regla que aplica `handOver()` en la Task 3.

- [ ] **Step 1: Escribir la prueba que falla**

Agregar a `backend-v4/tests/engine-handover.php`:

```php
function engineHandoverListTests(Database $db): void
{
    $before = $GLOBALS['checks']; ['t' => $t, 'tid' => $tid, 'platform' => $platform, 'secret' => $secret, 'device' => $device] = handoverFixture($db);
    $get = fn (): array => expect(adminRequest($platform, 'GET', "/engine/enrollment-requests?tenant_id=$tid"), 200, 'engine requests');
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t, $device]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'handed over');
    $x = $get(); (new Validator())->named('EngineRequestPage', json_decode(Util::json($x))); $r = $x['data'][0];
    check($r['alert'] === 'serial_handed_over' && $r['suggested_user_name'] === 'bl2' && $r['same_device']['user']['name'] === 'bl1' && $r['recovers'] === false && $r['moves_device'] === true, 'handed over: approving moves the old device ' . Util::json($r));
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$t, $device]);
    check($get()['data'][0]['moves_device'] === false, 'the old one still connects: another computer, nothing moves');
    $db->run("UPDATE enrollment_requests SET status='rejected' WHERE tenant_id=? AND hostname='PC-ENTREGADO'", [$t]);
    expect(intakeAsk($secret, keypair(), 'SN-HO-1', 'PC-SUYA', '6060606060'), 200, 'the owner');
    $r = $get()['data'][0]; check($r['recovers'] === true && $r['moves_device'] === false && $r['match_kind'] === 'document', 'the owner: recovered, nothing moves');
    echo 'PASS engine handover list (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En el envoltorio de `engine-devices.php`, la segunda línea queda `engineHandoverEvaluateTests($db); engineHandoverListTests($db);`.

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor.
Expected: `FAIL: handed over: approving moves the old device {...}`. En el JSON no aparece `moves_device`.

- [ ] **Step 3: Implementar**

En `backend-v4/src/EngineDevices.php`, dentro de `requests()`, reemplazar:

```php
            $mine = array_filter($same, static fn (array $d): bool => $d['user_id'] === $r['suggested_user_id']);
```

por:

```php
            $mine = array_filter($same, static fn (array $d): bool => $d['user_id'] === $r['suggested_user_id']);
            // La misma regla con la que DeviceIntake::handOver() pasa el equipo al aprobar: uno solo, de otra persona y callado
            // desde antes de la solicitud (lo formatearon). Si sigue conectandose es otro computador con la misma serie.
            $moves = $mine === [] && count($same) === 1 && $r['suggested_user_id'] !== null && ($same[0]['last_seen_at'] === null || $same[0]['last_seen_at'] < $r['created_at']);
```

y en el arreglo de salida, cambiar `'recovers' => count($mine) === 1] + $intake->requestDto($r);` por:

```php
                'recovers' => count($mine) === 1, 'moves_device' => $moves] + $intake->requestDto($r);
```

Contrato:
- En `EngineRequest.required`, poner `moves_device` después de `recovers`.
- En `EngineRequest.properties`, después de `recovers: {type: boolean}`, agregar `moves_device: {type: boolean}`.
- Al final de la descripción de `getEngineEnrollmentRequests` (la que hoy termina en «…en vez de crear otro equipo.»), agregar: ` moves_device: aprobar con la persona sugerida pasa same_device a esa persona con su historial (equipo entregado).`

Luego `python tests/export-contract.py`.

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor.
Expected: `PASS engine handover list (...)`, `PASS engine requests (...)` y `ENGINE SMOKE PASS`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/EngineDevices.php backend-v4/tests/engine-handover.php backend-v4/tests/engine-devices.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json
git commit -m "Motor: por aprobar dice si aprobar pasa el equipo viejo a la persona nueva

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 3: Aprobar pasa el equipo viejo con su historial

**Files:**
- Modify: `backend-v4/src/DeviceIntake.php` (constante, `handOver()` y la rama `approveEnrollmentRequest`)
- Modify: `backend-v4/src/EngineDevices.php:152` (origen de la asignación)
- Modify: `docs/architecture/openapi-v4.yaml` (`DeviceAssignmentList`, `origin`), `backend-v4/config/contract.json`
- Test: `backend-v4/tests/engine-handover.php`, `backend-v4/tests/engine-devices.php`

**Interfaces:**
- Consumes: la alerta y la sugerencia de la Task 1, y la regla de `moves_device` de la Task 2.
- Produces: `DeviceIntake::HANDOVER_REASON = 'Entregado: alta de '`. `private function handOver(string $tenant, array $row, string $user): ?string` devuelve el id binario del equipo movido o `null`. El origen `'handover'` en `GET /devices/{id}/assignments`.

- [ ] **Step 1: Escribir la prueba que falla**

Agregar a `backend-v4/tests/engine-handover.php`:

```php
function engineHandoverApproveTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    ['o' => $o, 't' => $t, 'platform' => $platform, 'h' => $h, 'secret' => $secret, 'first' => $first, 'old' => $old, 'device' => $device] = handoverFixture($db);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t, $device]);
    // Formatearon el equipo de bl1 y se lo entregaron a bl2, que escribio su cedula al instalar.
    $pair = keypair(); $ask = expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'handed over');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask['request_id']}/approve", ['person' => null, 'asset_code' => null], $h), 200, 'approve the suggested person');
    check($db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$t, $device])['user_id'] === $o['bl2']['id'], 'the old device is now of bl2');
    $hist = $db->run('SELECT user_id,ends_at IS NULL abierta,reason FROM device_assignments WHERE tenant_id=? AND device_id=? ORDER BY starts_at,ends_at IS NULL', [$t, $device])->fetchAll();
    check(count($hist) === 2 && $hist[0]['user_id'] === $o['bl1']['id'] && !$hist[0]['abierta'] && $hist[1]['user_id'] === $o['bl2']['id'] && $hist[1]['abierta'] && $hist[1]['reason'] === 'Entregado: alta de PC-ENTREGADO', 'what came before stays with bl1');
    check((bool) $db->one("SELECT 1 FROM audit_log WHERE tenant_id=? AND action='approveEnrollmentRequest' AND resource_type='device' AND resource_id=?", [$t, $device]), 'the move is audited');
    $new = intakeLogin(expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO'), 200, 'approved poll')['enrollment_ticket'], $pair, 'PC-ENTREGADO');
    $serie = fn (string $s): int => (int) $db->one("SELECT COUNT(*) n FROM devices WHERE tenant_id=? AND status='active' AND JSON_UNQUOTE(JSON_EXTRACT(specs,'$.serial_number'))=?", [$t, $s])['n'];
    check($new['device_id'] === $old['device_id'] && $serie('SN-HO-1') === 1, 'recovered: the same device, not a second one');
    check((int) $db->one('SELECT COUNT(*) n FROM device_keys WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL', [$t, $device])['n'] === 1, 'one live key');
    expect(request('GET', '/client/policy', null, $first, $old['access_token']), 401, 'the formatted installation is out');
    expect(request('POST', '/client/sync', ['protocol_version' => 1, 'sequence' => 1, 'policy_version' => null, 'release_id' => null], $pair, $new['access_token'], Util::uuid()), 200, 'the new one sends data');
    $a = expect(adminRequest($platform, 'GET', '/devices/' . $old['device_id'] . '/assignments', null, $h), 200, 'history')['data'];
    check($a[0]['user']['name'] === 'bl2' && $a[0]['origin'] === 'handover' && $a[1]['user']['name'] === 'bl1', 'the history says it was handed over ' . Util::json($a));
    // Sin cedula y con «Otra persona» al aprobar: tambien pasa.
    ['o' => $o2, 't' => $t2, 'h' => $h2, 'secret' => $s2, 'device' => $d2] = handoverFixture($db);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t2, $d2]);
    $ask2 = expect(intakeAsk($s2, keypair(), 'SN-HO-1', 'PC-SIN'), 200, 'no document');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask2['request_id']}/approve", ['person' => '7070707070', 'asset_code' => null], $h2), 200, 'approve another person');
    check($db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$t2, $d2])['user_id'] === $o2['bl2']['id'], 'approved to another person: the old device moves too');
    // El viejo sigue conectandose: es otro computador y no se toca (quedan dos, como hoy).
    ['o' => $o3, 't' => $t3, 'h' => $h3, 'secret' => $s3, 'device' => $d3] = handoverFixture($db);
    $pair3 = keypair(); $ask3 = expect(intakeAsk($s3, $pair3, 'SN-HO-1', 'PC-OTRO', '7070707070'), 200, 'same serial, live old');
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$t3, $d3]);
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask3['request_id']}/approve", ['person' => null, 'asset_code' => null], $h3), 200, 'approve with a live old one');
    $third = intakeLogin(expect(intakeAsk($s3, $pair3, 'SN-HO-1', 'PC-OTRO'), 200, 'poll')['enrollment_ticket'], $pair3, 'PC-OTRO');
    check($db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$t3, $d3])['user_id'] === $o3['bl1']['id'] && Util::bin($third['device_id']) !== $d3, 'a live old one is not moved: a new device');
    echo 'PASS engine handover approve (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En el envoltorio de `engine-devices.php`, la segunda línea queda `engineHandoverEvaluateTests($db); engineHandoverListTests($db); engineHandoverApproveTests($db);`.

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor.
Expected: `FAIL: the old device is now of bl2`.

- [ ] **Step 3: Implementar**

En `backend-v4/src/DeviceIntake.php`, junto a las otras constantes de la clase:

```php
    /** Motivo de la asignacion cuando un alta aprobada se lleva el equipo de otra persona (EngineDevices lo muestra como handover). */
    public const HANDOVER_REASON = 'Entregado: alta de ';
```

Método nuevo, junto a `knownSerial()`:

```php
    /**
     * Equipo entregado: si la serie es de un solo equipo activo de otra persona y ese equipo dejo de conectarse antes de que
     * llegara la solicitud (lo formatearon), pasa a la persona aprobada. Se cierra su asignacion y se abre otra, asi lo
     * anterior sigue siendo de quien lo tenia, y ticket() lo recupera en vez de crear otro. Si sigue conectandose es otro
     * computador con la misma serie y no se toca. Misma regla que moves_device en EngineDevices::requests().
     */
    private function handOver(string $tenant, array $row, string $user): ?string
    {
        if ($row['serial_number'] === null) { return null; }
        $same = $this->db->run("SELECT id,user_id,last_seen_at FROM devices WHERE tenant_id=? AND status='active' AND JSON_UNQUOTE(JSON_EXTRACT(specs,'$.serial_number'))=? LIMIT 2 FOR UPDATE", [$tenant, $row['serial_number']])->fetchAll();
        if (count($same) !== 1 || $same[0]['user_id'] === $user || ($same[0]['last_seen_at'] !== null && $same[0]['last_seen_at'] >= $row['created_at'])) { return null; }
        $device = $same[0]['id']; $at = $this->db->one('SELECT UTC_TIMESTAMP(6) at')['at'];
        $this->db->run('UPDATE device_assignments SET ends_at=? WHERE tenant_id=? AND device_id=? AND ends_at IS NULL', [$at, $tenant, $device]);
        $this->db->run('INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,?,?)', [$tenant, Util::bin(Util::uuid()), $device, $user, $at, self::HANDOVER_REASON . $row['hostname']]);
        $this->db->run('UPDATE devices SET user_id=?,auth_version=auth_version+1,version=version+1 WHERE tenant_id=? AND id=?', [$user, $tenant, $device]);
        $this->db->run('UPDATE device_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND device_id=? AND revoked_at IS NULL', [$tenant, $device]);
        $this->db->run("UPDATE device_command SET status='cancelled' WHERE tenant_id=? AND device_id=? AND status IN ('pending','delivered')", [$tenant, $device]);
        return $device;
    }
```

En `case 'approveEnrollmentRequest':`, justo antes de `$this->db->run('UPDATE enrollment_requests SET status=\'approved\',user_id=?,...`:

```php
                if (($moved = $this->handOver($tenant, $row, $user)) !== null) { $audit('device', $moved, ['user_id']); }
```

En `backend-v4/src/EngineDevices.php` (línea 152), cambiar `'origin' => $r['reason'] === 'enrollment' ? 'enrollment' : 'panel'` por:

```php
'origin' => $r['reason'] === 'enrollment' ? 'enrollment' : (str_starts_with($r['reason'], DeviceIntake::HANDOVER_REASON) ? 'handover' : 'panel')
```

Contrato: en `DeviceAssignmentList`, `origin: {type: string, enum: [enrollment, panel, handover]}`. Luego `python tests/export-contract.py`.

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor.
Expected: `PASS engine handover approve (...)`. También pasan `engine requests` (recuperar a la misma persona no cambia) y `engine assignment history`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/DeviceIntake.php backend-v4/src/EngineDevices.php backend-v4/tests/engine-handover.php backend-v4/tests/engine-devices.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json
git commit -m "Alta: aprobar un equipo entregado le pasa el registro viejo con su historial

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 4: Un equipo recuperado recompila su política al entrar

**Files:**
- Modify: `backend-v4/src/Auth.php` (línea `if ($previous !== null && $previous !== $r->body->agent_version) { $changed = [$tenant, $device]; }`)
- Test: `backend-v4/tests/engine-handover.php`, `backend-v4/tests/engine-devices.php`

**Interfaces:**
- Consumes: el traspaso de la Task 3. El equipo cambia de persona y la política vieja era de la anterior.
- Produces: nada nuevo hacia afuera. `Auth::recompileDevice()` corre también cuando el ticket recupera un equipo (`$i['device_id'] !== null`).

- [ ] **Step 1: Escribir la prueba que falla**

Agregar a `backend-v4/tests/engine-handover.php`:

```php
function engineHandoverPolicyTests(Database $db): void
{
    $before = $GLOBALS['checks']; ['t' => $t, 'platform' => $platform, 'h' => $h, 'secret' => $secret, 'device' => $device] = handoverFixture($db);
    $db->run('UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND id=?', [$t, $device]);
    $pair = keypair(); $ask = expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO', '7070707070'), 200, 'handed over');
    expect(adminRequest($platform, 'POST', "/enrollments/requests/{$ask['request_id']}/approve", ['person' => null, 'asset_code' => null], $h), 200, 'approve');
    $db->run('DELETE FROM admin_policy_recompiles WHERE tenant_id=?', [$t]);
    intakeLogin(expect(intakeAsk($secret, $pair, 'SN-HO-1', 'PC-ENTREGADO'), 200, 'poll')['enrollment_ticket'], $pair, 'PC-ENTREGADO');
    // policy() de la prueba deja una politica falsa ('smoke'): una compilada de verdad, o el pendiente si fallo, prueban que se recompilo.
    $compiled = (bool) $db->one("SELECT 1 FROM effective_policies WHERE tenant_id=? AND device_id=? AND compiler_version<>'smoke'", [$t, $device]);
    $pending = (bool) $db->one('SELECT 1 FROM admin_policy_recompiles WHERE tenant_id=?', [$t]);
    check($compiled || $pending, 'a recovered device gets the policy of its new person at login ' . json_encode([$compiled, $pending]));
    echo 'PASS engine handover policy (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En el envoltorio, agregar `engineHandoverPolicyTests($db);` al final de la segunda línea.

- [ ] **Step 2: Correr y ver que falla**

Run: la vuelta del motor.
Expected: `FAIL: a recovered device gets the policy of its new person at login [false,false]`. Las dos entradas usan la misma versión del agente (`4.0.9`), así que hoy no se recompila.

- [ ] **Step 3: Implementar**

En `backend-v4/src/Auth.php`, reemplazar:

```php
            if ($previous !== null && $previous !== $r->body->agent_version) { $changed = [$tenant, $device]; }
```

por:

```php
            // Un equipo recuperado puede haber cambiado de persona (entregado, DeviceIntake::handOver): su politica se recompila.
            if (($previous !== null && $previous !== $r->body->agent_version) || ($ticket && $i['device_id'] !== null)) { $changed = [$tenant, $device]; }
```

- [ ] **Step 4: Correr y ver que pasa**

Run: la vuelta del motor.
Expected: `PASS engine handover policy (...)` y `ENGINE SMOKE PASS`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/Auth.php backend-v4/tests/engine-handover.php backend-v4/tests/engine-devices.php
git commit -m "Login: un equipo recuperado recompila su politica

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 5: Pantallas: «Por aprobar», la decisión, la historia y el panel actual

**Files:**
- Modify: `backend-v4/public/assets/motor/textos.js` (entrada `serial_already_enrolled` de `ALERTA`)
- Modify: `backend-v4/public/assets/motor/equipos.js:76` (decisión) y `:82` (detalle de la fila)
- Modify: `backend-v4/public/assets/motor/equipo.js:54` (etiqueta de la historia)
- Modify: `backend-v4/public/assets/intake.js:20` (texto en el panel actual)
- Test: `backend-v4/tests/motor-panel.cjs`

**Interfaces:**
- Consumes: `alert = 'serial_handed_over'`, `match_kind`, `moves_device` (Tasks 1 y 2) y `origin = 'handover'` (Task 3).

- [ ] **Step 1: Escribir la prueba que falla**

En `backend-v4/tests/motor-panel.cjs`:

1. En `const sol = (n, x = {}) => ({ ... })` (línea 52), después de `recovers: false,` agregar `moves_device: false,`.
2. En `SOLICITUDES` (línea 53), `sol(1, {...})` recibe además `match_kind: 'document'`. `sol(3, {...})` queda:
```js
sol(3, { alert: 'serial_handed_over', match_kind: 'document', moves_device: true, suggested_user_id: id(2), suggested_user_name: 'Persona 2', same_device: { id: id(903), hostname: 'PC-3', user: u(3, 'Persona 3'), last_seen_at: null } })
```
3. En `asignaciones.data` (línea 55), agregar al final:
```js
{ user: u(3, 'Persona 3'), starts_at: hace(200000), ends_at: hace(90000), reason: 'Entregado: alta de NUEVO-3', origin: 'handover' }
```
4. Reemplazar la comprobación de las filas 1 y 3 (la que termina en `'serie repetida: dice si es el mismo computador o de otra persona ' + JSON.stringify([r1, r3])); }`) por:
```js
      { const [r1, r3] = [await fila(1).innerText(), await fila(3).innerText()]; ok(/Es su mismo computador/.test(r1) && /Antes se llamaba PC-1 y es de Ana/.test(r1) && /reinstalar Windows o cambiar el disco/.test(r1) && /vuelve el mismo equipo con su historial/.test(r1) && /Este computador era de Persona 3 y ahora lo pide Persona 2/.test(r3) && /Está inscrito como PC-3, de Persona 3/.test(r3) && /pasa a Persona 2 con su historial; lo anterior sigue siendo de Persona 3/.test(r3) && !/reinstalar/.test(r3), 'serie repetida: el mismo computador o uno entregado ' + JSON.stringify([r1, r3])); }
```
5. Reemplazar la línea `await fila(3).getByRole('button', { name: 'Aprobar' }).click(); ok(/quedarían dos equipos activos/i.test(await decide(3).innerText()) && await decide(1).count() === 0, 'otra persona con la misma serie: lo avisa');` por:
```js
      await fila(3).getByRole('button', { name: 'Aprobar' }).click(); ok(/PC-3 pasa de Persona 3 a Persona 2 con su historial/.test(await decide(3).innerText()) && !/quedarían dos equipos activos/i.test(await decide(3).innerText()) && await decide(1).count() === 0, 'entregado: al decidir dice que el equipo pasa con su historial');
      eq3.solicitudes = SOLICITUDES.map(s => s.id === id(1003) ? { ...s, moves_device: false } : s); await page.reload(); await page.getByText('NUEVO-1').waitFor();
      ok(/sigue conectándose/.test(await fila(3).innerText()), 'entregado pero el anterior sigue conectándose: no se mueve');
      await fila(3).getByRole('button', { name: 'Aprobar' }).click(); ok(/quedarían dos equipos activos/i.test(await decide(3).innerText()), 'y al decidir avisa que quedarían dos');
      eq3.solicitudes = [...SOLICITUDES]; await page.reload(); await page.getByText('NUEVO-1').waitFor();
```
6. Después de `ok(/Procesador/.test(m) && ... && /Inscripción/.test(m), 'datos, órdenes e historia');` agregar:
```js
      ok(/Entregado al inscribirse/.test(m), 'la historia dice cuándo se entregó');
```

- [ ] **Step 2: Correr y ver que falla**

Run: la prueba de navegador con Firefox.
Expected: falla `serie repetida: el mismo computador o uno entregado [...]`. La fila 1 todavía dice «Este computador ya estaba inscrito» y la fila 3 dice «Sin detalle». (`eq3` se define en la línea 67 y `cierra()` lo usa en la 144: está a la vista en este bloque.)

- [ ] **Step 3: Implementar**

`backend-v4/public/assets/motor/textos.js`: la entrada `serial_already_enrolled` de `ALERTA` y una nueva debajo:

```js
  serial_already_enrolled: s => s.recovers
    ? (s.match_kind === 'document' ? ['Es su mismo computador', 'Aprobarlo: vuelve el mismo equipo con su historial; no se crea otro']
      : ['Este computador ya estaba inscrito', 'No escribieron cédula. Si sigue siendo suyo, apruébalo; si se lo entregaron a otra persona, escribe su cédula en «Otra persona»'])
    : !s.same_device ? ['Ya hubo un equipo con ese número de serie', 'Mira de quién era antes de aprobar']
    : s.suggested_user_id && s.same_device.user.id !== s.suggested_user_id ? ['Este computador está inscrito a nombre de otra persona', 'Confirma quién lo usa ahora antes de aprobar']
    : ['Este computador ya está inscrito', 'Mira de quién es antes de aprobar'],
  serial_handed_over: s => [`Este computador era de ${s.same_device?.user.name ?? 'otra persona'} y ahora lo pide ${s.suggested_user_name}`,
    s.moves_device ? `Aprobarlo: pasa a ${s.suggested_user_name} con su historial; lo anterior sigue siendo de ${s.same_device.user.name}`
      : 'El anterior sigue conectándose: puede ser otro computador con la misma serie. Revisar antes de aprobar'],
```

`backend-v4/public/assets/motor/equipos.js`, línea 82 (detalle de la fila): cambiar `${s.recovers ? 'Suele pasar al reinstalar Windows o cambiar el disco. ' : ''}` por `${s.recovers && s.match_kind === 'document' ? 'Suele pasar al reinstalar Windows o cambiar el disco. ' : ''}`.

`backend-v4/public/assets/motor/equipos.js`, línea 76 (decisión): cambiar

```js
${s.recovers ? '. Es el mismo equipo de antes: se recupera y no se crea otro' : ''}.</p>` : ''}${s.same_device && !s.recovers ? html`
```

por

```js
${s.recovers ? '. Es el mismo equipo de antes: se recupera y no se crea otro' : s.moves_device ? `. ${s.same_device.hostname} pasa de ${s.same_device.user.name} a ${s.suggested_user_name} con su historial; no se crea otro` : ''}.</p>` : ''}${s.same_device && !s.recovers && !s.moves_device ? html`
```

`backend-v4/public/assets/motor/equipo.js`, línea 54: cambiar `${a.origin === 'enrollment' ? 'Inscripción' : 'Panel'}` por `${a.origin === 'enrollment' ? 'Inscripción' : a.origin === 'handover' ? 'Entregado al inscribirse' : 'Panel'}`.

`backend-v4/public/assets/intake.js`, en `alertNames`, después de `serial_already_enrolled`:

```js
  serial_handed_over: 'Equipo entregado: la serie es de un equipo de otra persona y la cédula declarada es de quien lo pide. Si el anterior ya no se conecta, al aprobarlo pasa a esa persona con su historial.',
```

- [ ] **Step 4: Correr y ver que pasa**

Run: la prueba de navegador con Firefox y luego con Chromium.
Expected: `PASS motor panel firefox (...)` y `PASS motor panel chromium (...)`, con 3 comprobaciones más que antes (hoy son 255). Además `grep -c serial_handed_over backend-v4/public/assets/intake.js` devuelve `1`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/public/assets/motor/textos.js backend-v4/public/assets/motor/equipos.js backend-v4/public/assets/motor/equipo.js backend-v4/public/assets/intake.js backend-v4/tests/motor-panel.cjs
git commit -m "Motor y panel: textos del equipo entregado

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 6: Revisar los 5 pares de series repetidas en devkeep (solo lectura)

**Files:**
- Create: `C:\Users\FumiWork\AppData\Local\Temp\claude\8ea2db3d5d812bb3\0b86825a-41f6-4f75-9d0b-5fc5a2b29dd6\scratchpad\pares.sql` (fuera del repo: trae nombres reales)

**Interfaces:**
- Produces: una tabla para el dueño, un par por fila, y una propuesta de cómo dejar cada par en uno. No escribe nada.

- [ ] **Step 1: Escribir la consulta**

```sql
SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED; SET SESSION max_statement_time=10;
SET @t=0x6e888b88b3ef4ac8adaed2fcf12d6b12;
-- Sin series ni cedulas en la salida: un numero de par, los dos equipos, sus duenas, fechas y si siguen conectandose.
SELECT DENSE_RANK() OVER (ORDER BY s.s) par, d.hostname, u.display_name persona, u.status estado_persona,
  DATE(d.created_at) alta, d.last_seen_at ultimo_contacto, d.last_seen_at >= UTC_TIMESTAMP() - INTERVAL 2 DAY vivo,
  CHAR_LENGTH(s.s) largo_serie, s.s REGEXP '(?i)o\\.?e\\.?m|default|system serial|to be filled|not specified|none|^0+$|^1234' generica,
  (SELECT COUNT(*) FROM device_assignments a WHERE a.tenant_id=d.tenant_id AND a.device_id=d.id) asignaciones
FROM (SELECT JSON_UNQUOTE(JSON_EXTRACT(specs,'$.serial_number')) s FROM devices WHERE tenant_id=@t AND status='active' GROUP BY 1 HAVING COUNT(*)>1 AND s IS NOT NULL) s
JOIN devices d ON d.tenant_id=@t AND d.status='active' AND JSON_UNQUOTE(JSON_EXTRACT(d.specs,'$.serial_number'))=s.s
JOIN users u ON u.tenant_id=d.tenant_id AND u.id=d.user_id
ORDER BY par, d.last_seen_at DESC;
```

- [ ] **Step 2: Correrla**

Run: `ssh azc-root-bk "mariadb keeper_v4 -t" < /c/Users/FumiWork/AppData/Local/Temp/claude/8ea2db3d5d812bb3/0b86825a-41f6-4f75-9d0b-5fc5a2b29dd6/scratchpad/pares.sql`
Expected: 10 filas, 5 pares.

- [ ] **Step 3: Clasificar cada par con esta regla**

- **Entregado y duplicado:** personas distintas, uno vivo y el otro callado desde antes del alta del vivo. Propuesta: dar de baja el callado. Su historia sigue siendo de quien lo tenía.
- **Reinstalado y duplicado:** la misma persona, uno vivo y otro callado. Propuesta: dar de baja el callado.
- **Serie genérica o dos computadores reales:** los dos vivos, o la serie marca `generica`. Propuesta: no tocar y avisarle al dueño.

- [ ] **Step 4: Mostrarle la tabla y la propuesta al dueño**

Dar de baja es un cambio en devkeep y necesita su frase. Este plan no lo hace.

### Task 7: Variante, verificación y publicación

**Files:**
- Variante `motor-1125-devkeep` en `C:\Users\FumiWork\Documents\AZCKeeper-motor-dk`

- [ ] **Step 1: Unir y probar**

```bash
cd /c/Users/FumiWork/Documents/AZCKeeper-motor-dk && git merge --no-edit motor-1125
```

Suite completa de la variante. Mientras corre, `index.php` y `api.js` se toman de `motor-1125`, y al final se devuelven:

```bash
F="backend-v4/public/index.php backend-v4/public/assets/api.js"; git checkout -q motor-1125 -- $F
cd backend-v4 && powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13392 -HttpPort 18092; rc=$?; cd ..
git checkout -q HEAD -- $F; echo "SUITE_RC=$rc"; git status --short
```

Expected: `SMOKE PASS: ... assertions`, `SUITE_RC=0` y el árbol limpio. Luego el navegador en Firefox y Chromium sobre la variante. Expected: dos `PASS motor panel ...`.

- [ ] **Step 2: Lista de archivos y comparación**

```bash
git diff --name-only a12325f HEAD -- backend-v4 | grep -vE "^backend-v4/tests/"
```

Expected: `config/contract.json`, `public/assets/intake.js`, `public/assets/motor/equipo.js`, `public/assets/motor/equipos.js`, `public/assets/motor/textos.js`, `src/Auth.php`, `src/DeviceIntake.php`, `src/EngineDevices.php`. Comparar el MD5 de esos archivos en devkeep con `a12325f`, lo publicado el 26 a las 16:10 UTC.

- [ ] **Step 3: Pedir la frase**

«autorizo publicar en devkeep el arreglo de equipos entregados». Sin migración y sin tarea programada.

- [ ] **Step 4: Publicar y verificar (solo con la frase)**

- Copiar los archivos con `git archive` y `artifacts/deploy-files.sh`. Luego `systemctl reload php8.3-fpm` y comparar los MD5.
- Unos 5 minutos después, cuando las solicitudes vuelvan a preguntar (`ENROLLMENT_RETRY_SECONDS`, 300), confirmar con un SELECT que DESKTOP-MB93HE8 y DESKTOP-27PO8JD quedaron en `serial_handed_over` y sugeridas a Ana Susen Cárdenas e Isabella Ordóñez.
- Cuando el dueño las apruebe, confirmar que GRAZC_2015 y GRAZC_2061 cambiaron de persona y que su asignación anterior quedó cerrada. Cuando entren, confirmar que recuperaron el mismo `device_id` y que hay un solo activo por serie.
- Vigilar la hora siguiente: 5xx, registro de errores y `client_unauthorized`.

## Resultado (26 de noviembre, publicado a las 17:04 UTC)

- Tareas 1 a 5 en `motor-1125`: `f4d315d`, `5eccb49`, `1e1f88b`, `94ed363`, `6e94949`. Cada prueba se vio fallar donde decía el plan antes del cambio. La única diferencia: el navegador sumó 4 comprobaciones, no 3.
- Pruebas: motor 871; suite completa de la variante (`1d3f815`) 9.620; navegador 259 en Firefox y 259 en Chromium.
- Tarea 6, solo lectura: los pares 1 (ACT-0109 / DESKTOP-9R9AC24) y 5 (GABRIELA / ACT_017, serie de 4 caracteres) trabajaron los mismos días. Son dos computadores reales con la misma serie: no tocar. Los pares 2, 3 y 4 son la misma persona con un registro viejo callado: DESKTOP-CE2AR6P, ACT_1457 y ACT-314. Se propone darlos de baja; está pendiente la frase del dueño. Ninguno de los 5 es una entrega.
- Publicado con la frase del dueño: 8 archivos, TS 20261126-170420. Antes devkeep = `a12325f` por MD5; después = `1d3f815`. Sin errores en los primeros envíos.
- Pendiente: que DESKTOP-MB93HE8 y DESKTOP-27PO8JD vuelvan a preguntar y queden en `serial_handed_over`. Luego la aprobación del dueño y revisar que se recuperan sin duplicarse. DESKTOP-LOHA9MK (aprobada antes a nombre de la dueña) se reasigna a Ronald cuando se conecte.
