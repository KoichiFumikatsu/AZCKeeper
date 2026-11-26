# Llave del Portal (servidor a servidor) — plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** que el Portal LawyerDesk lea Keeper con una llave propia, a nombre de una firma, una persona o un jefe, sin cuentas de Keeper para esas personas, y que Keeper limite y registre cada pedido.

**Architecture:** la llave es una integración de tipo `portal` (con su principal `integration`, así la auditoría no cambia). Cada pedido va firmado con HMAC-SHA256 en el mismo formato que ya usan los equipos (`Signature-Input` / `Signature`, RFC 9421): método, URL completa con su consulta, `Authorization`, quién pide, cuenta del Portal y el hash del cuerpo. `PortalSubject` decide qué operaciones puede pedir ese nombre y arma un alcance `people` (lista de personas) que todas las rutas ya respetan a través de `AdminAccess::usersSql`. Cada pedido con llave válida deja una fila en `portal_requests`, entregado o negado con su motivo.

**Tech Stack:** PHP 8.3, MariaDB 11.4, contrato OpenAPI (`docs/architecture/openapi-v4.yaml` → `config/contract.json`), pruebas `tests/mysql-smoke.ps1`.

## Global Constraints

- Nada se publica en devkeep sin la frase literal de Koichi. La migración 0079 se le consulta antes de correrla.
- El token y el secreto de la llave nunca pasan por un chat ni por un documento: los imprime `config/portal-key.php` en la terminal de Koichi, una vez.
- Sin push a GitHub sin su decisión. Commits locales en `motor-1125`.
- Lista de rutas por tipo aprobada por Koichi el 2026-11-26, sin cumplimiento.
- Firma: ve a la persona solo desde que entró a esa firma (decisión 2026-11-26).
- Límite por llave + quién pide (decisión 2026-11-26). Registro: 90 días (decisión 2026-11-26).
- Persona: nunca su actividad ni su jornada (decisión de la entrega 4 del Portal).
- Todo límite nuevo se le dice a Koichi con archivo y línea.

## Lo que el plan fija y Koichi debe saber

| Punto | Valor | Dónde |
|---|---|---|
| Pedidos por minuto | 120 por llave + quién pide, ráfaga 30 (los de hoy por cuenta). Tope de la empresa sin cambio: 600, ráfaga 100 | `PortalKeyGate.php`, `PORTAL_KEY_RATE` / `PORTAL_KEY_BURST` |
| Reloj | ±60 s y firma de 60 s como máximo, igual que los equipos | `PortalSignature.php` |
| Número de un solo uso | se guarda 120 s, igual que los equipos | `PortalKeys::authenticate` |
| Vigencia de una llave | 365 días; se rota creando otra antes de que venza | `PortalKeys::DAYS` |
| Registro | se borra lo de más de 90 días, como mucho 1.000 filas por minuto y llave | `PortalKeys::authenticate` |
| Jefe | ve a quienes le reportan, directa o indirectamente, **sin él mismo** (si no, vería su propia actividad) | `PortalSubject::resolve` |
| Persona y puertas | **dentro** (decisión de Koichi 2026-11-26: «que dependa del plan en portal»): Keeper entrega sus pasos por puerta y el plan de la persona (función `puertas`, por persona, `Features.php:19`) decide si el Portal los muestra | `PortalSubject.php` |
| Títulos de ventanas | firma y jefe sí (permiso `actividad.titulos_ver`, como una cuenta que lo tiene) | `PortalSubject::PERMISSIONS` |
| Firma que pierde a alguien | si una persona pasa de A a B, A deja de verla, también sus días en A. Ver los días de A exige recortar fecha por ruta y queda fuera de este plan | `PortalSubject::firmPeople` |
| Reporte de varios días | una persona aparece en el reporte de su firma solo si el periodo empieza el día que entró o después | `PortalSubject::firmPeople` |
| Ausencias y tablero de una firma | sin `from` se niegan (`date_required`): sin fecha devolverían toda la historia | `PortalSubject::FIRM_NEEDS_DATE` |
| Rutas que hoy exigen alcance total | lista de puertas, clasificación de apps: fuera para la llave. Pasos y resumen diario de puertas: se abren solo para la llave, filtrados por persona | `DoorsApi.php` |
| `/me` | fuera: con la llave no hay "yo" | `PortalSubject::OPERATIONS` |

## Formato de la firma (para la sesión del Portal)

Encabezados de cada pedido:

```
Authorization: Bearer pk1.<token>
Keeper-On-Behalf: firm=<uuid> | person=<uuid> | boss=<uuid>      (uuid en minúsculas; falta solo en GET /portal/v1/firms)
Keeper-Portal-Account: portal:<id> | keeper:<id>                  (letras, números, _ y -, hasta 64)
Content-Type: application/json                                    (con cuerpo)
Content-Digest: sha-256=:<base64(sha256(cuerpo))>:                (con cuerpo)
Idempotency-Key: <uuid>                                           (si la ruta lo pide)
Signature-Input: sig1=("@method" "@target-uri" "authorization" "keeper-on-behalf" "keeper-portal-account" ...);created=<unix>;expires=<unix>;nonce="<base64url, 16+ bytes>";keyid="<id de la llave>";alg="hmac-sha256"
Signature: sig1=:<base64(HMAC-SHA256(secreto, base))>:
```

- `base`: una línea por componente, en el orden de `Signature-Input`: `"<componente>": <valor>`; al final `"@signature-params": <Signature-Input sin "sig1=">`; separadas por `\n`, sin `\n` final.
- `@target-uri`: el origen público de Keeper + la ruta y la consulta tal como se envían (`https://devkeep.azclegal.com/portal/v1/users/<id>/activity?from=2026-11-01&to=2026-11-02`).
- Los encabezados se firman sin espacios al inicio ni al final.
- Obligatorios: `@method`, `@target-uri`, `authorization`, y cada uno de `keeper-on-behalf`, `keeper-portal-account` e `idempotency-key` que venga. Con cuerpo también `content-type` y `content-digest`.
- `created` a ±60 s de la hora de Keeper; `expires` > `created` y a lo sumo 60 s después. El mismo `nonce` no se acepta dos veces con la misma llave.
- El secreto se entrega en base64url; la llave HMAC son sus 32 bytes decodificados.

Respuestas: 401 `invalid_signature` (firma, reloj o llave), 401 `replayed_proof` (número repetido), 403 `permission_denied` con `detail` = `subject_route` (ruta que ese nombre no puede pedir), `subject_scope` (persona fuera de su alcance), `before_firm_entry` (día anterior a su entrada en la firma), `date_required`, `subject_required`, `subject_unknown`, `portal_self_only`; 422 `validation_failed` con `detail` = `subject_invalid`, `portal_account_invalid`, `subject_not_allowed`.

## Mapa de archivos

| Archivo | Responsabilidad |
|---|---|
| `backend-v4/migrations/0079_portal_keys.sql` (nuevo) | tipo `portal` en `integrations`, tablas `portal_keys`, `portal_key_nonces`, `portal_requests` |
| `backend-v4/src/PortalKeys.php` (nuevo) | crear, listar, revocar y autenticar llaves; cifrar el secreto |
| `backend-v4/src/PortalSignature.php` (nuevo) | leer y verificar la firma HMAC |
| `backend-v4/src/PortalSubject.php` (nuevo) | quién pide: rutas, permisos, personas, corte por entrada a la firma |
| `backend-v4/src/PortalKeyGate.php` (nuevo) | flujo del pedido con llave: firma → quién pide → operación → registro |
| `backend-v4/src/PortalRequestLog.php` (nuevo) | fila del registro de pedidos |
| `backend-v4/config/portal-key.php` (nuevo) | CLI de Koichi: create / list / revoke |
| `backend-v4/src/AccessScope.php` | alcance `people` |
| `backend-v4/src/AdminAccess.php` | rama de la llave, `usersSql('people')`, `teamOf()` |
| `backend-v4/src/Application.php` | enrutar `Bearer pk1.` a `PortalKeyGate` |
| `backend-v4/src/Portal.php` | `GET /portal/v1/firms` |
| `backend-v4/src/Integrations.php` | no mostrar ni tocar llaves `portal` en Integraciones |
| `backend-v4/src/DoorsApi.php` | pasos y resumen diario filtrados por persona para la llave |
| `docs/architecture/openapi-v4.yaml`, `backend-v4/config/contract.json` | `/portal/v1/firms` y el esquema de seguridad |
| `backend-v4/tests/portal-keys.php` (nuevo) | pruebas |
| `backend-v4/tests/smoke.php`, `backend-v4/tests/mysql-smoke.ps1`, `backend-v4/tests/engine.php` | registrar pruebas, límites de prueba, prueba de la tarea 5 con la llave |

Pruebas (desde `backend-v4`): `KEEPER_TEST_ENGINE_ONLY=1 powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090`. Salida esperada al final: `ENGINE SMOKE PASS: <n> assertions`.

---

# Entrega 1 — servidor

### Task 1: Migración 0079 y llaves (crear, listar, revocar)

**Files:**
- Create: `backend-v4/migrations/0079_portal_keys.sql`, `backend-v4/src/PortalKeys.php`, `backend-v4/config/portal-key.php`, `backend-v4/tests/portal-keys.php`
- Modify: `backend-v4/src/Integrations.php:46` y `:71`, `backend-v4/tests/smoke.php:54`, `:205`, `:532`

**Interfaces:**
- Produces: `PortalKeys::create(string $tenant, string $name): array{id:string,token:string,secret:string,expires_at:string}`, `PortalKeys::list(string $tenant): array`, `PortalKeys::revoke(string $tenant, string $id): bool`, `PortalKeys::seal(string): string`, `PortalKeys::open(string): string`, `PortalKeys::TOKEN_PREFIX = 'pk1.'`, `PortalKeys::DAYS = 365`. Test: `portalKeyTests(Database $db)`.

- [ ] **Step 1: prueba que falla.** Crear `backend-v4/tests/portal-keys.php`:

```php
<?php
declare(strict_types=1);
use Keeper\{AccessScope,Config,Database,PortalKeys,PortalSubject,Util,Validator};

// Llave del Portal (servidor a servidor, 2026-11-26). Plan: docs/superpowers/plans/2026-11-26-portal-llave-servidor.md
function portalKeyTests(Database $db): void
{
    portalKeyCreateTests($db);
}

function portalKeyCreateTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $k = (new PortalKeys($db))->create($t, 'Portal LawyerDesk');
    check(str_starts_with($k['token'], 'pk1.') && strlen($k['token']) === 47 && strlen(Util::unb64($k['secret'])) === 32, 'a key has a token and a 32-byte secret');
    $row = $db->one('SELECT * FROM portal_keys WHERE tenant_id=? AND id=?', [$t, Util::bin($k['id'])]);
    check($row['token_hash'] === hash('sha256', substr($k['token'], 4), true) && !str_contains($row['secret_ciphertext'], Util::unb64($k['secret'])), 'the token is hashed and the secret is not stored readable');
    check(PortalKeys::open($row['secret_ciphertext']) === Util::unb64($k['secret']), 'the secret can be read back by Keeper');
    check((bool) $db->one("SELECT p.id FROM principals p JOIN integrations i ON i.tenant_id=p.tenant_id AND i.id=p.integration_id WHERE p.tenant_id=? AND p.integration_id=? AND p.kind='integration' AND i.auth_type='portal'", [$t, Util::bin($k['id'])]), 'the key has its own principal for the audit');
    $listed = (new PortalKeys($db))->list($t);
    check(count($listed) === 1 && $listed[0]['id'] === $k['id'] && !isset($listed[0]['token']) && !isset($listed[0]['secret']), 'the list never shows the token or the secret');
    // Integraciones del panel no la muestra ni la toca.
    $admin = adminFixture($db, [], [], true); $admin['tenant'] = $t;
    $ids = array_column(expect(adminRequest($admin, 'GET', '/integrations'), 200, 'integrations list')['data'], 'id');
    check(!in_array($k['id'], $ids, true), 'Integrations does not list the Portal key');
    check(adminRequest($admin, 'DELETE', '/integrations/' . $k['id'])[0] === 404, 'Integrations cannot revoke it');
    check((new PortalKeys($db))->revoke($t, Util::bin($k['id'])) && !(new PortalKeys($db))->revoke($t, Util::bin($k['id'])), 'revoke works once');
    check((int) $db->one('SELECT active FROM integrations WHERE tenant_id=? AND id=?', [$t, Util::bin($k['id'])])['active'] === 0, 'a revoked key is inactive');
    // Una fila negada sin motivo no entra.
    try { $db->run("INSERT INTO portal_requests (tenant_id,id,key_id,at,operation,outcome,http_status,request_id) VALUES (?,?,?,UTC_TIMESTAMP(6),'getUser','denied',403,?)", [$t, Util::bin(Util::uuid()), Util::bin($k['id']), Util::bin(Util::uuid())]); $ok = false; }
    catch (PDOException) { $ok = true; }
    check($ok, 'a denied request needs its reason');
    echo 'PASS portal key create (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

`DELETE /integrations/{id}` busca la fila antes de pedir nada más (`Integrations::revoke` → `row()`), así que con la llave fuera de `row()` responde 404.

En `backend-v4/tests/smoke.php`: después de `require __DIR__ . '/portal.php';` (línea 54) agregar `require __DIR__ . '/portal-keys.php';`. En la línea 205, después de `portalExternalIdTests($db);`, agregar `portalKeyTests($db);`. En la línea 532, después de `portalTests($db); portalExternalIdTests($db);`, agregar `portalKeyTests($db);`.

- [ ] **Step 2: correr y ver que falla.** Comando de pruebas (arriba). Esperado: falla con `Class "Keeper\PortalKeys" not found` o `Table 'portal_keys' doesn't exist`.

- [ ] **Step 3: migración.** Crear `backend-v4/migrations/0079_portal_keys.sql`:

```sql
-- Llave del Portal (servidor a servidor, decision de Koichi 2026-11-26). Una integracion de tipo 'portal' por llave,
-- con su principal 'integration' para la auditoria. El token va con hash; el secreto de la firma, cifrado (Keeper lo
-- necesita para verificar). portal_requests: un pedido por fila, entregado o negado con su motivo; se borra a los 90 dias.
ALTER TABLE integrations MODIFY auth_type ENUM('api_key','oauth2','portal') NOT NULL;

CREATE TABLE IF NOT EXISTS portal_keys (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  token_hash BINARY(32) NOT NULL,
  secret_ciphertext VARBINARY(128) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  revoked_at DATETIME(6) NULL,
  last_used_at DATETIME(6) NULL,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY portal_keys_token (token_hash),
  FOREIGN KEY (tenant_id, id) REFERENCES integrations (tenant_id, id),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS portal_key_nonces (
  tenant_id BINARY(16) NOT NULL,
  key_id BINARY(16) NOT NULL,
  nonce_hash BINARY(32) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, key_id, nonce_hash),
  KEY portal_key_nonces_expires (tenant_id, key_id, expires_at),
  FOREIGN KEY (tenant_id, key_id) REFERENCES portal_keys (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS portal_requests (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  key_id BINARY(16) NOT NULL,
  at DATETIME(6) NOT NULL,
  subject_kind ENUM('firm','person','boss') NULL,
  subject_id BINARY(16) NULL,
  portal_account VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
  operation VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_user_id BINARY(16) NULL,
  outcome ENUM('delivered','denied') NOT NULL,
  reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  http_status SMALLINT UNSIGNED NOT NULL,
  request_id BINARY(16) NOT NULL,
  PRIMARY KEY (tenant_id, id),
  KEY portal_requests_subject (tenant_id, subject_kind, subject_id, at),
  KEY portal_requests_target (tenant_id, target_user_id, at),
  KEY portal_requests_at (tenant_id, at),
  FOREIGN KEY (tenant_id, key_id) REFERENCES portal_keys (tenant_id, id),
  CONSTRAINT portal_requests_subject_pair CHECK ((subject_kind IS NULL) = (subject_id IS NULL)),
  CONSTRAINT portal_requests_reason CHECK (outcome = 'delivered' OR reason IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

- [ ] **Step 4: `PortalKeys` (crear, listar, revocar).** Crear `backend-v4/src/PortalKeys.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Llave del Portal (servidor a servidor, decision de Koichi 2026-11-26). Una integracion de tipo 'portal' por llave, con
 * su principal 'integration' para la auditoria. El Portal manda el token (Bearer pk1.<token>) y firma cada pedido con el
 * secreto (PortalSignature). Keeper guarda el hash del token y el secreto cifrado. Se crean, listan y revocan solo desde
 * config/portal-key.php, en el servidor.
 */
final class PortalKeys
{
    public const TOKEN_PREFIX = 'pk1.';
    /** Vigencia de una llave en dias. Limite puesto por el plan 2026-11-26: se rota creando otra antes de que venza. */
    public const DAYS = 365;
    private const AAD = 'keeper.portal_key';

    public function __construct(private Database $db) {}

    /** Token y secreto salen solo aqui, una vez. */
    public function create(string $tenant, string $name): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) { throw new \InvalidArgumentException('name 1..120'); }
        if (!$this->db->one("SELECT tenant_id FROM tenants WHERE tenant_id=? AND status='active' AND deleted_at IS NULL", [$tenant])) { throw new \InvalidArgumentException('tenant_not_found'); }
        $id = Util::bin(Util::uuid()); $token = Util::b64(random_bytes(32)); $secret = random_bytes(32);
        return $this->db->transaction(function () use ($tenant, $name, $id, $token, $secret): array {
            $this->db->run("INSERT INTO integrations (tenant_id,id,name,auth_type,created_at,expires_at) VALUES (?,?,?,'portal',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL ? DAY)", [$tenant, $id, $name, self::DAYS]);
            $this->db->run("INSERT INTO principals (tenant_id,id,kind,integration_id) VALUES (?,?,'integration',?)", [$tenant, Util::bin(Util::uuid()), $id]);
            $this->db->run('INSERT INTO portal_keys (tenant_id,id,token_hash,secret_ciphertext,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6))', [$tenant, $id, hash('sha256', $token, true), self::seal($secret)]);
            $expires = $this->db->one('SELECT expires_at FROM integrations WHERE tenant_id=? AND id=?', [$tenant, $id])['expires_at'];
            return ['id' => Util::id($id), 'token' => self::TOKEN_PREFIX . $token, 'secret' => Util::b64($secret), 'expires_at' => Util::time($expires)];
        });
    }

    /** Llaves de la empresa, sin token ni secreto. */
    public function list(string $tenant): array
    {
        $time = static fn (?string $v): ?string => $v === null ? null : Util::time($v);
        return array_map(static fn (array $k): array => ['id' => Util::id($k['id']), 'name' => $k['name'], 'created_at' => $time($k['created_at']), 'expires_at' => $time($k['expires_at']),
            'last_used_at' => $time($k['last_used_at']), 'revoked_at' => $time($k['revoked_at'])],
            $this->db->run('SELECT k.id,i.name,k.created_at,i.expires_at,k.last_used_at,k.revoked_at FROM portal_keys k JOIN integrations i ON i.tenant_id=k.tenant_id AND i.id=k.id WHERE k.tenant_id=? ORDER BY k.created_at DESC,k.id', [$tenant])->fetchAll());
    }

    /** true si habia una llave activa con ese id. */
    public function revoke(string $tenant, string $id): bool
    {
        return $this->db->transaction(function () use ($tenant, $id): bool {
            $n = $this->db->run('UPDATE portal_keys SET revoked_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=? AND revoked_at IS NULL', [$tenant, $id])->rowCount();
            if ($n === 1) { $this->db->run("UPDATE integrations SET active=FALSE,revoked_at=COALESCE(revoked_at,UTC_TIMESTAMP(6)),auth_version=auth_version+1 WHERE tenant_id=? AND id=? AND auth_type='portal'", [$tenant, $id]); }
            return $n === 1;
        });
    }

    public static function seal(string $secret): string
    {
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', Config::key(), OPENSSL_RAW_DATA, $iv, $tag, self::AAD, 16);
        return $iv . $tag . $cipher;
    }

    public static function open(string $sealed): string
    {
        $plain = openssl_decrypt(substr($sealed, 28), 'aes-256-gcm', Config::key(), OPENSSL_RAW_DATA, substr($sealed, 0, 12), substr($sealed, 12, 16), self::AAD);
        if ($plain === false || strlen($plain) !== 32) { throw new \RuntimeException('portal key secret unreadable'); }
        return $plain;
    }
}
```

- [ ] **Step 5: Integraciones no las toca.** En `backend-v4/src/Integrations.php:46` cambiar `'SELECT * FROM integrations WHERE tenant_id=? ORDER BY created_at DESC,id LIMIT 200'` por `"SELECT * FROM integrations WHERE tenant_id=? AND auth_type<>'portal' ORDER BY created_at DESC,id LIMIT 200"`. En `:71` cambiar `'SELECT * FROM integrations WHERE tenant_id=? AND id=? FOR UPDATE'` por `"SELECT * FROM integrations WHERE tenant_id=? AND id=? AND auth_type<>'portal' FOR UPDATE"`.

- [ ] **Step 6: CLI.** Crear `backend-v4/config/portal-key.php`:

```php
<?php
declare(strict_types=1);
// Llave del Portal (servidor a servidor, 2026-11-26). La corre Koichi en el servidor como el usuario keeper: el token y el
// secreto salen una vez por esta terminal y no se guardan legibles en ningun otro lado.
//   php config/portal-key.php create --tenant=<uuid> --name="Portal LawyerDesk"
//   php config/portal-key.php list --tenant=<uuid>
//   php config/portal-key.php revoke --tenant=<uuid> --id=<uuid>
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{Database,PortalKeys,Util,Validator};
$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (!preg_match('/^--(tenant|name|id)=(.*)$/sD', $a, $m)) { fwrite(STDERR, "argumento desconocido: $a\n"); exit(2); }
    $args[$m[1]] = $m[2];
}
try {
    $v = new Validator(); $v->check(['type' => 'string', 'format' => 'uuid'], $args['tenant'] ?? '');
    $tenant = Util::bin(strtolower($args['tenant'])); $keys = new PortalKeys(new Database());
    switch ($argv[1] ?? '') {
        case 'create':
            $k = $keys->create($tenant, $args['name'] ?? 'Portal LawyerDesk');
            echo "Llave creada. Copia el token y el secreto en el Portal ahora: no se vuelven a mostrar.\n";
            echo 'id:      ' . $k['id'] . "\ntoken:   " . $k['token'] . "\nsecreto: " . $k['secret'] . "\nvence:   " . $k['expires_at'] . "\n";
            exit(0);
        case 'list':
            echo Util::json($keys->list($tenant)) . "\n"; exit(0);
        case 'revoke':
            $v->check(['type' => 'string', 'format' => 'uuid'], $args['id'] ?? '');
            echo $keys->revoke($tenant, Util::bin(strtolower($args['id']))) ? "revocada\n" : "no habia una llave activa con ese id\n"; exit(0);
        default:
            fwrite(STDERR, "uso: create|list|revoke --tenant=<uuid> [--name=...] [--id=<uuid>]\n"); exit(2);
    }
} catch (Throwable $e) { fwrite(STDERR, 'portal_key_failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n"); exit(1); }
```

- [ ] **Step 7: correr y ver que pasa.** Comando de pruebas. Esperado: `PASS portal key create (<n> assertions)` y `ENGINE SMOKE PASS`.

- [ ] **Step 8: commit.**

```bash
git add backend-v4/migrations/0079_portal_keys.sql backend-v4/src/PortalKeys.php backend-v4/config/portal-key.php backend-v4/src/Integrations.php backend-v4/tests/portal-keys.php backend-v4/tests/smoke.php
git commit -m "Llave del Portal: migracion 0079 y llaves (crear, listar, revocar)

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

### Task 2: Pedido firmado (HMAC) y `GET /portal/v1/firms`

**Files:**
- Create: `backend-v4/src/PortalSignature.php`, `backend-v4/src/PortalRequestLog.php`, `backend-v4/src/PortalKeyGate.php`
- Modify: `backend-v4/src/PortalKeys.php` (agregar `authenticate`), `backend-v4/src/Portal.php:66` y `session()`, `docs/architecture/openapi-v4.yaml` (ruta nueva), `backend-v4/config/contract.json` (exportado), `backend-v4/tests/portal-keys.php`, `backend-v4/tests/mysql-smoke.ps1:28` y `:73`

**Interfaces:**
- Consumes: `PortalKeys` (Task 1).
- Produces: `PortalSignature::SUBJECT = 'keeper-on-behalf'`, `PortalSignature::ACCOUNT = 'keeper-portal-account'`, `PortalSignature::params(Request): array`, `PortalSignature::verify(Request, array, string): void`, `PortalSignature::$lastReason`; `PortalKeys::authenticate(Request): array{tenant_id,id,principal_id,timezone,name}`; `PortalRequestLog::insert(...)` y `::write(...)` con firma `(Database $db, array $key, ?PortalSubject $s, Request $r, ?string $target, int $status, ?ApiError $e): void`; `PortalKeyGate::__construct(Database, RateLimiter)`, `PortalKeyGate::usesKey(Request): bool`, `PortalKeyGate::firms(Request): array`, `PortalKeyGate::account(Request): string`. Pruebas: `portalKeySign(...)`, `portalKeyRequest(array $key, string $method, string $path, mixed $body = null, ?string $subject = null, array $over = []): array` → `[status, json, headers, raw]`.

- [ ] **Step 1: pruebas que fallan.** En `backend-v4/tests/portal-keys.php` agregar `portalKeySignatureTests($db);` al final de `portalKeyTests()`, y al final del archivo:

```php
/** Encabezados firmados como los firma el Portal. $over: created, nonce, secret, signed_uri (para probar alteraciones). */
function portalKeySign(array $key, string $method, string $uri, string $body, array $headers, array $over = []): array
{
    $components = ['@method', '@target-uri', 'authorization'];
    foreach (['keeper-on-behalf', 'keeper-portal-account', 'idempotency-key'] as $h) { if (isset($headers[$h])) { $components[] = $h; } }
    if ($body !== '') {
        $headers['content-type'] = 'application/json'; $headers['content-digest'] = 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':';
        $components[] = 'content-type'; $components[] = 'content-digest';
    }
    $created = $over['created'] ?? time();
    $params = '(' . implode(' ', array_map(static fn ($c) => '"' . $c . '"', $components)) . ');created=' . $created . ';expires=' . ($created + 30)
        . ';nonce="' . ($over['nonce'] ?? Util::b64(random_bytes(18))) . '";keyid="' . $key['id'] . '";alg="hmac-sha256"';
    $lines = [];
    foreach ($components as $c) { $lines[] = '"' . $c . '": ' . match ($c) { '@method' => $method, '@target-uri' => $over['signed_uri'] ?? $uri, default => $headers[$c] }; }
    $lines[] = '"@signature-params": ' . $params;
    $headers['signature-input'] = 'sig1=' . $params;
    $headers['signature'] = 'sig1=:' . base64_encode(hash_hmac('sha256', implode("\n", $lines), Util::unb64($over['secret'] ?? $key['secret']), true)) . ':';
    return $headers;
}

/** Pedido con la llave. $subject: "firm=<uuid>" etc. $over: account, idempotency, send_subject, send_body, send_path y los de portalKeySign. */
function portalKeyRequest(array $key, string $method, string $path, mixed $body = null, ?string $subject = null, array $over = []): array
{
    $uri = Config::get('ORIGIN') . '/portal/v1' . $path; $raw = $body === null ? '' : Util::json($body);
    $headers = ['authorization' => 'Bearer ' . $key['token'], 'keeper-portal-account' => $over['account'] ?? 'portal:prueba'];
    if ($subject !== null) { $headers['keeper-on-behalf'] = $subject; }
    if (isset($over['idempotency'])) { $headers['idempotency-key'] = $over['idempotency']; }
    $headers = portalKeySign($key, $method, $uri, $raw, $headers, $over);
    if (isset($over['send_subject'])) { $headers['keeper-on-behalf'] = $over['send_subject']; }
    if (isset($over['send_body'])) { $raw = Util::json($over['send_body']); }
    $sent = isset($over['send_path']) ? Config::get('ORIGIN') . '/portal/v1' . $over['send_path'] : $uri;
    $received = [];
    $curl = curl_init($sent);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => array_map(static fn ($k, $v) => $k . ': ' . $v, array_keys($headers), $headers),
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$received): int { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $received[strtolower($k)] = trim($v); } return strlen($line); }]);
    if ($raw !== '') { curl_setopt($curl, CURLOPT_POSTFIELDS, $raw); }
    $response = curl_exec($curl);
    if ($response === false) { throw new RuntimeException('HTTP connection failed'); }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
    $json = $response === '' ? null : json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    if ($status >= 400) { (new Validator())->named('Problem', json_decode($response)); }
    return [$status, $json, $received, $response];
}

function portalKeySignatureTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Firma');
    $firms = expect(portalKeyRequest($key, 'GET', '/firms'), 200, 'firms with a signed request')['data'];
    check(in_array(Util::id($o['base']['firm_id']), array_column($firms, 'id'), true) && array_key_exists('external_id', $firms[0]), 'the key lists the firms with their One number');
    $nonce = Util::b64(random_bytes(18));
    expect(portalKeyRequest($key, 'GET', '/firms', null, null, ['nonce' => $nonce]), 200, 'first use of a nonce');
    [$s, $j] = portalKeyRequest($key, 'GET', '/firms', null, null, ['nonce' => $nonce]);
    check($s === 401 && $j['code'] === 'replayed_proof', 'the same nonce is not accepted twice');
    [$s] = portalKeyRequest($key, 'GET', '/firms', null, null, ['created' => time() - 120]);
    check($s === 401, 'an old signature is rejected');
    [$s] = portalKeyRequest($key, 'GET', '/firms', null, null, ['secret' => Util::b64(random_bytes(32))]);
    check($s === 401, 'a wrong secret is rejected');
    [$s] = portalKeyRequest($key, 'GET', '/firms?x=1', null, null, ['signed_uri' => Config::get('ORIGIN') . '/portal/v1/firms']);
    check($s === 401 || $s === 422, 'a query added after signing is rejected');
    [$s, $j] = portalKeyRequest($key, 'GET', '/firms', null, 'firm=' . Util::id($o['base']['firm_id']));
    check($s === 422 && $j['detail'] === 'subject_not_allowed', 'firms is asked without a name');
    [$s, $j] = portalKeyRequest($key, 'GET', '/firms', null, null, ['account' => 'otro:1']);
    check($s === 422 && $j['detail'] === 'portal_account_invalid', 'the Portal account must be keeper:<id> or portal:<id>');
    $log = $db->run('SELECT operation,outcome,portal_account FROM portal_requests WHERE tenant_id=? AND key_id=? ORDER BY at', [$t, Util::bin($key['id'])])->fetchAll();
    check(count($log) === 2 && $log[0]['operation'] === 'listPortalFirms' && $log[0]['outcome'] === 'delivered' && $log[0]['portal_account'] === 'portal:prueba', 'each delivered firms request leaves its row ' . json_encode($log));
    (new PortalKeys($db))->revoke($t, Util::bin($key['id']));
    [$s] = portalKeyRequest($key, 'GET', '/firms');
    check($s === 401, 'a revoked key stops working at once');
    echo 'PASS portal key signature (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

- [ ] **Step 2: correr y ver que falla.** Esperado: `firms with a signed request` falla con 404 (la ruta no existe).

- [ ] **Step 3: contrato.** En `docs/architecture/openapi-v4.yaml`, antes de `  /portal/v1/password:` (línea 212), agregar (mismo fin de línea que el archivo, CRLF):

```yaml
  /portal/v1/firms:
    get:
      tags:
      - auth
      operationId: listPortalFirms
      summary: Firmas de la empresa de la llave del Portal
      description: Solo con la llave del Portal (portalKey), sin Keeper-On-Behalf. Id de Keeper, nombre y número de la fuente dueña de las firmas (One).
      security:
      - portalKey: []
      x-tenant-boundary: Tenant de la llave.
      x-resources:
      - PortalFirm
      responses:
        '200':
          description: Firmas
          content:
            application/json:
              schema:
                $ref: '#/components/schemas/PortalFirmList'
        '401':
          $ref: '#/components/responses/Unauthorized'
        '422':
          $ref: '#/components/responses/Unprocessable'
        '429':
          $ref: '#/components/responses/RateLimited'
        '500':
          $ref: '#/components/responses/InternalError'
      parameters: []
      x-permission: sesion
      x-max-body-bytes: 0
```

En `components.schemas` (junto a `Problem`, línea ~23145), agregar:

```yaml
    PortalFirmList:
      type: object
      additionalProperties: false
      required:
      - data
      properties:
        data:
          type: array
          maxItems: 2000
          items:
            type: object
            additionalProperties: false
            required:
            - id
            - name
            - external_id
            properties:
              id:
                type: string
                format: uuid
              name:
                type: string
                maxLength: 160
              external_id:
                anyOf:
                - type: string
                  maxLength: 160
                - type: 'null'
```

En `components.securitySchemes`, después de `portalBearer` (línea ~29677), agregar:

```yaml
    portalKey:
      type: http
      scheme: bearer
      bearerFormat: pk1
      description: Llave del Portal (servidor a servidor, 2026-11-26). Bearer pk1.<token> y cada pedido firmado con HMAC-SHA256
        (Signature-Input / Signature, alg hmac-sha256) sobre @method, @target-uri, authorization, keeper-on-behalf,
        keeper-portal-account y, con cuerpo, content-type y content-digest. Keeper-On-Behalf firm=|person=|boss=<uuid> decide
        qué rutas y qué personas. Detalle en docs/superpowers/plans/2026-11-26-portal-llave-servidor.md.
```

(`external_id` nulo se escribe con `anyOf`, como en `docs/architecture/openapi-v4.yaml:20916`.) Luego, desde `backend-v4`: `python tests/export-contract.py`. Esperado: sin errores y `config/contract.json` cambia.

- [ ] **Step 4: `PortalSignature`.** Crear `backend-v4/src/PortalSignature.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Firma de un pedido con la llave del Portal (2026-11-26): el mismo formato que la de los equipos (Signature::verify,
 * RFC 9421), con HMAC-SHA256 y el secreto de la llave. Firma metodo, URL completa con su consulta, Authorization, quien
 * pide, cuenta del Portal y, con cuerpo, su tipo y su hash: nada del pedido se puede cambiar sin romperla.
 */
final class PortalSignature
{
    public const ALG = 'hmac-sha256';
    public const SUBJECT = 'keeper-on-behalf';
    public const ACCOUNT = 'keeper-portal-account';
    /** Motivo del ultimo 401, solo para el registro del servidor (nunca va en la respuesta). */
    public static ?string $lastReason = null;

    /** Parametros validados de Signature-Input (sin verificar aun el HMAC). */
    public static function params(Request $r): array
    {
        $input = $r->header('signature-input');
        if (strlen($input) > 4096 || !preg_match('/^sig1=(\((?:"[a-z@-]+" ?)+\))((?:;[a-z]+=(?:"[A-Za-z0-9_@.\/:=-]+"|[0-9]+))+)$/D', $input, $m)) { self::fail('signature_input'); }
        preg_match_all('/"([a-z@-]+)"/', $m[1], $c); $components = $c[1];
        if (count(array_unique($components)) !== count($components)) { self::fail('signature_input'); }
        preg_match_all('/;([a-z]+)=("[^"]+"|[0-9]+)/', $m[2], $params, PREG_SET_ORDER);
        $p = [];
        foreach ($params as $param) {
            if (isset($p[$param[1]]) || !in_array($param[1], ['created', 'expires', 'nonce', 'keyid', 'alg'], true)) { self::fail('signature_input'); }
            if (in_array($param[1], ['created', 'expires'], true) === str_starts_with($param[2], '"')) { self::fail('signature_input'); }
            $p[$param[1]] = trim($param[2], '"');
        }
        foreach (['created', 'expires', 'nonce', 'keyid', 'alg'] as $k) { if (!isset($p[$k])) { self::fail('signature_input'); } }
        $created = (int) $p['created']; $expires = (int) $p['expires']; $now = time();
        if (abs($now - $created) > 60 || $expires <= $created || $expires - $created > 60 || $expires < $now - 60) { self::fail('clock:' . ($created - $now) . 's'); }
        if ($p['alg'] !== self::ALG || strlen($p['nonce']) > 160 || strlen((string) Util::unb64($p['nonce'])) < 16 || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $p['keyid'])) { self::fail('signature_params'); }
        $required = ['@method', '@target-uri', 'authorization'];
        foreach ([self::SUBJECT, self::ACCOUNT, 'idempotency-key'] as $h) { if ($r->header($h) !== '') { $required[] = $h; } }
        if ($r->raw !== '') {
            array_push($required, 'content-type', 'content-digest');
            if (!hash_equals('sha-256=:' . base64_encode(hash('sha256', $r->raw, true)) . ':', $r->header('content-digest'))) { self::fail('content_digest'); }
        }
        if (array_diff($required, $components)) { self::fail('components'); }
        $p['components'] = $components; $p['input'] = substr($input, 5);
        return $p;
    }

    public static function verify(Request $r, array $p, string $secret): void
    {
        $lines = [];
        foreach ($p['components'] as $component) {
            $value = match ($component) { '@method' => $r->method, '@target-uri' => $r->target, default => str_starts_with($component, '@') ? '' : $r->header($component) };
            if ($value === '') { self::fail('component_empty'); }
            $lines[] = '"' . $component . '": ' . $value;
        }
        $lines[] = '"@signature-params": ' . $p['input'];
        if (!preg_match('/^sig1=:([A-Za-z0-9+\/]+={0,2}):$/D', $r->header('signature'), $sig) || ($raw = base64_decode($sig[1], true)) === false) { self::fail('signature'); }
        if (!hash_equals(hash_hmac('sha256', implode("\n", $lines), $secret, true), $raw)) { self::fail('signature'); }
    }

    private static function fail(string $reason): never { self::$lastReason = $reason; throw new ApiError(401, 'invalid_signature'); }
}
```

- [ ] **Step 5: `PortalKeys::authenticate`.** Agregar a `backend-v4/src/PortalKeys.php`, antes de `seal()`:

```php
    /**
     * Pedido firmado con una llave vigente: su fila (empresa, principal, zona). Gasta el numero de un solo uso; el que lo
     * llama lo hace en su propia transaccion para que quede gastado aunque el pedido falle. Una vez por minuto y llave:
     * last_used_at, numeros vencidos y registro de mas de 90 dias (decision 2026-11-26), 1.000 filas como maximo.
     */
    public function authenticate(Request $r): array
    {
        PortalSignature::$lastReason = null;
        if (!preg_match('~^Bearer pk1\.([A-Za-z0-9_-]{43})$~D', $r->header('authorization'), $m)) { throw new ApiError(401, 'session_expired'); }
        $p = PortalSignature::params($r);
        $k = $this->db->one("SELECT k.tenant_id,k.id,k.secret_ciphertext,(k.last_used_at IS NULL OR k.last_used_at<UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE) touch_due,i.name,p.id principal_id,t.timezone
            FROM portal_keys k JOIN integrations i ON i.tenant_id=k.tenant_id AND i.id=k.id AND i.auth_type='portal'
            JOIN principals p ON p.tenant_id=k.tenant_id AND p.integration_id=k.id AND p.kind='integration'
            JOIN tenants t ON t.tenant_id=k.tenant_id
            WHERE k.token_hash=? AND k.revoked_at IS NULL AND i.active=TRUE AND i.expires_at>UTC_TIMESTAMP(6) AND t.status='active' AND t.deleted_at IS NULL", [hash('sha256', $m[1], true)]);
        if (!$k || !hash_equals(Util::id($k['id']), $p['keyid'])) { PortalSignature::$lastReason = 'unknown_key'; throw new ApiError(401, 'invalid_signature'); }
        PortalSignature::verify($r, $p, self::open($k['secret_ciphertext']));
        try {
            $this->db->run('INSERT INTO portal_key_nonces (tenant_id,key_id,nonce_hash,expires_at) VALUES (?,?,?,UTC_TIMESTAMP(6)+INTERVAL 120 SECOND)', [$k['tenant_id'], $k['id'], hash('sha256', $p['nonce'], true)]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) { PortalSignature::$lastReason = 'replayed'; throw new ApiError(401, 'replayed_proof'); }
            throw $e;
        }
        if ($k['touch_due']) {
            $this->db->run('UPDATE portal_keys SET last_used_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?', [$k['tenant_id'], $k['id']]);
            $this->db->run('DELETE FROM portal_key_nonces WHERE tenant_id=? AND key_id=? AND expires_at<UTC_TIMESTAMP(6) LIMIT 1000', [$k['tenant_id'], $k['id']]);
            $this->db->run('DELETE FROM portal_requests WHERE tenant_id=? AND at<UTC_TIMESTAMP(6)-INTERVAL 90 DAY LIMIT 1000', [$k['tenant_id']]);
        }
        unset($k['secret_ciphertext'], $k['touch_due']);
        return $k;
    }
```

- [ ] **Step 6: `PortalRequestLog`.** Crear `backend-v4/src/PortalRequestLog.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/** Registro de pedidos con la llave del Portal (punto 3 del pedido de Koichi, 2026-11-26): uno por fila, entregado o negado con su motivo. */
final class PortalRequestLog
{
    /** Dentro de la transaccion del que llama. */
    public static function insert(Database $db, array $key, ?PortalSubject $s, Request $r, ?string $target, int $status, ?ApiError $e): void
    {
        $account = $r->header(PortalSignature::ACCOUNT);
        $db->run('INSERT INTO portal_requests (tenant_id,id,key_id,at,subject_kind,subject_id,portal_account,operation,target_user_id,outcome,reason,http_status,request_id) VALUES (?,?,?,UTC_TIMESTAMP(6),?,?,?,?,?,?,?,?,?)',
            [$key['tenant_id'], Util::bin(Util::uuid()), $key['id'], $s?->kind, $s?->id, PortalKeyGate::validAccount($account) ? $account : null,
             substr((string) ($r->operation['operationId'] ?? ''), 0, 64), $target, $e === null ? 'delivered' : 'denied', $e === null ? null : substr($e->detail ?? $e->errorCode, 0, 64), $status, Util::bin($r->requestId)]);
    }

    /** En su propia transaccion, despues del pedido. Nunca tapa la respuesta ni el error. */
    public static function write(Database $db, array $key, ?PortalSubject $s, Request $r, ?string $target, int $status, ?ApiError $e): void
    {
        try { $db->transaction(fn () => self::insert($db, $key, $s, $r, $target, $status, $e)); }
        catch (\Throwable $x) { error_log('keeper portal_request_log_failed=' . get_class($x)); }
    }
}
```

- [ ] **Step 7: `PortalKeyGate` (parte de esta tarea: `usesKey`, `account`, `firms`).** Crear `backend-v4/src/PortalKeyGate.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Pedidos con la llave del Portal (servidor a servidor, 2026-11-26). Firma y numero de un solo uso primero (PortalKeys);
 * despues quien pide (PortalSubject) y la operacion del panel con ese alcance; siempre una fila en portal_requests.
 */
final class PortalKeyGate
{
    public function __construct(private Database $db, private RateLimiter $limiter) {}

    public static function usesKey(Request $r): bool { return str_starts_with($r->header('authorization'), 'Bearer ' . PortalKeys::TOKEN_PREFIX); }

    public static function validAccount(string $account): bool { return (bool) preg_match('/^(keeper|portal):[A-Za-z0-9_-]{1,64}$/D', $account); }

    /** Cuenta del Portal que hizo el pedido (keeper:<id> o portal:<id>): solo para el registro, pero obligatoria. */
    public function account(Request $r): string
    {
        $account = $r->header(PortalSignature::ACCOUNT);
        if (!self::validAccount($account)) { throw new ApiError(422, 'validation_failed', [], 'portal_account_invalid'); }
        return $account;
    }

    /** GET /portal/v1/firms: id de Keeper, nombre y numero de One de cada firma. Sin nombre de quien pide. */
    public function firms(Request $r): array
    {
        try { $key = (new PortalKeys($this->db))->authenticate($r); }
        catch (ApiError $e) { error_log('keeper portal_key_rejected reason=' . (PortalSignature::$lastReason ?? $e->errorCode)); throw $e; }
        $this->account($r);
        if ($r->header(PortalSignature::SUBJECT) !== '') { throw new ApiError(422, 'validation_failed', [], 'subject_not_allowed'); }
        $this->limiter->take([['portal-key', bin2hex($key['tenant_id'] . $key['id']), Config::number('PORTAL_KEY_RATE', 120), Config::number('PORTAL_KEY_BURST', 30)]]);
        $rows = $this->db->run("SELECT id,name FROM org_units WHERE tenant_id=? AND kind='firm' AND deleted_at IS NULL ORDER BY name,id", [$key['tenant_id']])->fetchAll();
        $data = array_map(fn (array $o): array => ['id' => Util::id($o['id']), 'name' => $o['name'], 'external_id' => DataSources::externalId($this->db, $key['tenant_id'], 'firmas', 'org_unit', $o['id'])], $rows);
        PortalRequestLog::insert($this->db, $key, null, $r, null, 200, null);
        return AdminApi::response(['data' => $data], 200, ['Cache-Control' => 'no-store']);
    }
}
```

Con `firms()` dentro de la transacción de `Portal::session`, un pedido negado después de la firma (422) no deja fila: se deshace con la transacción. La prueba del Step 1 cuenta solo los entregados (2).

- [ ] **Step 8: Portal.** En `backend-v4/src/Portal.php:66` cambiar `public const SESSION = ['POST /portal/v1/login', 'POST /portal/v1/refresh', 'POST /portal/v1/logout', 'POST /portal/v1/password'];` por `public const SESSION = ['POST /portal/v1/login', 'POST /portal/v1/refresh', 'POST /portal/v1/logout', 'POST /portal/v1/password', 'GET /portal/v1/firms'];`. En `session()`, antes de `default =>`, agregar `self::PREFIX . '/firms' => (new PortalKeyGate($this->db, $this->limiter))->firms($r),`.

- [ ] **Step 9: límites de prueba.** En `backend-v4/tests/mysql-smoke.ps1:28` agregar `'KEEPER_PORTAL_KEY_RATE','KEEPER_PORTAL_KEY_BURST'` a la lista de la línea. Después de `$env:KEEPER_ADMIN_TENANT_BURST = '1000'` (línea 73) agregar `$env:KEEPER_PORTAL_KEY_RATE = '12000'` y `$env:KEEPER_PORTAL_KEY_BURST = '1000'`.

- [ ] **Step 10: correr y ver que pasa.** Esperado: `PASS portal key signature (<n> assertions)`.

- [ ] **Step 11: commit.** `git add` de los archivos de la tarea, mensaje `Llave del Portal: pedido firmado (HMAC) y lista de firmas`, con la línea `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

### Task 3: Quién pide (firma, persona, jefe) y registro de cada pedido

**Files:**
- Create: `backend-v4/src/PortalSubject.php`
- Modify: `backend-v4/src/AccessScope.php:14`, `backend-v4/src/AdminAccess.php:18-31`, `:48-74`, `backend-v4/src/PortalKeyGate.php`, `backend-v4/src/Application.php:40-46`, `backend-v4/tests/portal-keys.php`

**Interfaces:**
- Consumes: `PortalKeys::authenticate`, `PortalRequestLog::write`, `PortalKeyGate::account` (Task 2).
- Produces: `PortalSubject::OPERATIONS`, `::PERMISSIONS`, `::FIRM_NEEDS_DATE`, `PortalSubject::resolve(Database, array $key, Request): ?PortalSubject`, `PortalSubject::target(Database, string $tenant, Request): ?string`, `$subject->check(Database, Request, ?string $target): void`, `$subject->scope(): AccessScope`, `$subject->permissions(): array`, propiedades `kind`, `id`, `people`, `day`; `AccessScope` con `people`; `AdminAccess::teamOf(Database, string $tenant, string $user): array`; `PortalKeyGate::keyed(Request, callable $run): array`.

- [ ] **Step 1: pruebas que fallan.** Agregar `portalKeySubjectTests($db);` a `portalKeyTests()` y al final del archivo:

```php
function portalKeySubjectTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Quien pide');
    $id = fn (string $k): string => Util::id($o[$k]['id']);
    $get = fn (string $path, string $subject): array => portalKeyRequest($key, 'GET', $path, null, $subject);
    $detail = fn (array $r): ?string => $r[1]['detail'] ?? null;
    // Permisos fijos por tipo = los x-permission de sus rutas (+ titulos para firma y jefe): si el contrato cambia, esto avisa.
    $contract = (new Validator())->contract;
    foreach (PortalSubject::OPERATIONS as $kind => $ops) {
        $need = [];
        foreach ($contract['paths'] as $methods) { foreach ($methods as $op) { if (is_array($op) && in_array($op['operationId'] ?? '', $ops, true)) { $need[] = $op['x-permission']; } } }
        $need = array_values(array_unique($need));
        check(array_diff($need, PortalSubject::PERMISSIONS[$kind]) === [] && array_values(array_diff(PortalSubject::PERMISSIONS[$kind], $need)) === ($kind === 'person' ? [] : ['actividad.titulos_ver']), "permissions of $kind match its routes");
    }
    // Persona: solo lo suyo y nunca su actividad.
    $me = 'person=' . $id('agTorre');
    check($get('/users/' . $id('agTorre'), $me)[0] === 200, 'a person reads her own record');
    check($detail($get('/users/' . $id('juan'), $me)) === 'subject_scope', 'a person does not read someone else');
    check($detail($get('/users/' . $id('agTorre') . '/activity?from=2026-09-10&to=2026-09-11', $me)) === 'subject_route', 'a person never gets her activity');
    check($detail($get('/me', $me)) === 'subject_route', 'there is no "me" with the key');
    $absence = ['kind' => 'vacaciones', 'starts_at' => '2026-10-05T05:00:00Z', 'ends_at' => '2026-10-06T05:00:00Z', 'all_day' => true];
    check(portalKeyRequest($key, 'POST', '/absences', ['user_id' => $id('agTorre')] + $absence, $me)[0] === 201, 'a person registers her own absence');
    check($detail(portalKeyRequest($key, 'POST', '/absences', ['user_id' => $id('juan')] + $absence, $me)) === 'portal_self_only', 'and nobody else\'s');
    check($detail(portalKeyRequest($key, 'POST', '/absences', ['user_id' => $id('juan')] + $absence, 'firm=' . Util::id($o['base']['firm_id']))) === 'subject_route', 'a firm does not register absences');
    // Jefe: quienes le reportan, sin el mismo.
    $boss = 'boss=' . $id('coord2');
    check($get('/users/' . $id('jur808'), $boss)[0] === 200, 'a boss reads someone two levels below');
    check($detail($get('/users/' . $id('coord2'), $boss)) === 'subject_scope', 'a boss does not read himself as boss');
    check($detail($get('/users/' . $id('juan'), $boss)) === 'subject_scope', 'a boss does not read outside his team');
    // Nombre que falta, mal escrito, de otra empresa o desconocido.
    check($detail(portalKeyRequest($key, 'GET', '/users/' . $id('juan'))) === 'subject_required', 'without Keeper-On-Behalf there is no data');
    check($detail($get('/users/' . $id('juan'), 'firm=x')) === 'subject_invalid', 'a malformed name is a 422');
    $foreign = secondTenant($db);
    check($detail($get('/users/' . $id('juan'), 'firm=' . Util::id($foreign['firm_id']))) === 'subject_unknown', 'a firm of another company does not exist here');
    check($get('/tenants/' . Util::id($foreign['tenant_id']) . '/devices', 'firm=' . Util::id($o['base']['firm_id']))[0] === 404, 'another company in the route is 404');
    // El nombre va firmado: cambiarlo despues de firmar rompe la firma.
    [$s] = portalKeyRequest($key, 'GET', '/users/' . $id('juan'), null, $me, ['send_subject' => 'firm=' . Util::id($o['base']['firm_id'])]);
    check($s === 401, 'the name cannot be swapped after signing');
    [$s] = portalKeyRequest($key, 'GET', '/users/' . $id('agTorre'), null, $me, ['send_path' => '/users/' . $id('juan')]);
    check($s === 401, 'the person in the route cannot be swapped after signing');
    check(portalKeyRequest($key, 'GET', '/absences?from=2026-09-10', null, $me)[0] === 200, 'a signed query works');
    [$s] = portalKeyRequest($key, 'GET', '/absences?from=2026-09-10', null, $me, ['send_path' => '/absences?from=2026-01-01']);
    check($s === 401, 'the query cannot be changed after signing');
    // Registro: entregado con su persona, negado con su motivo, cuenta del Portal guardada.
    $rows = $db->run('SELECT operation,outcome,reason,subject_kind,target_user_id,portal_account FROM portal_requests WHERE tenant_id=? AND key_id=?', [$t, Util::bin($key['id'])])->fetchAll();
    $hit = fn (callable $f): bool => (bool) array_filter($rows, $f);
    check($hit(fn ($x) => $x['operation'] === 'getUser' && $x['outcome'] === 'delivered' && $x['subject_kind'] === 'person' && $x['target_user_id'] === $o['agTorre']['id'] && $x['portal_account'] === 'portal:prueba'), 'a delivered request is logged with its person');
    check($hit(fn ($x) => $x['operation'] === 'getUserActivity' && $x['outcome'] === 'denied' && $x['reason'] === 'subject_route'), 'a denied request is logged with its reason');
    // Limite por llave + quien pide: su contador existe aparte del de la empresa.
    $bucket = hash('sha256', 'portal-key:' . bin2hex($t . Util::bin($key['id']) . 'person' . $o['agTorre']['id']));
    check(is_file(Config::get('RATE_DIR') . '/' . substr($bucket, 0, 2) . '/' . $bucket . '.json'), 'the limit counts per key and name');
    echo 'PASS portal key subject (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

Si en las pruebas el servidor usa APCu en vez de archivos para el límite, la última comprobación se cambia por la cabecera `X-RateLimit-Scope` de una respuesta con `KEEPER_PORTAL_KEY_RATE` más bajo que `KEEPER_ADMIN_TENANT_RATE` en `mysql-smoke.ps1` (por ejemplo 11000 contra 12000).

- [ ] **Step 2: correr y ver que falla.** Esperado: `Class "Keeper\PortalSubject" not found`.

- [ ] **Step 3: alcance `people`.** En `backend-v4/src/AccessScope.php:14` agregar el parámetro al final del constructor: `public readonly array $areas = [], public readonly array $people = []) {}`, y en el comentario de la clase (línea 7-8) agregar `people = lista fija de personas (llave del Portal, PortalSubject; nunca se guarda en access_grants).`

En `backend-v4/src/AdminAccess.php`, dentro de `usersSql()` (línea 50-55), agregar al `match` antes de `'filters'`:

```php
            'people' => $this->scope->people ? ["$alias.$userKey IN (" . implode(',', array_fill(0, count($this->scope->people), '?')) . ')', $this->scope->people] : ['1=0', []],
```

Reemplazar `team()` (línea 59-73) por:

```php
    /** La persona de la cuenta y quienes le reportan, directa o indirectamente (alcance "team", §4). */
    public function team(): array
    {
        if ($this->teamIds !== null) { return $this->teamIds; }
        return $this->teamIds = ($this->c['user_id'] ?? null) === null ? [] : self::teamOf($this->db, $this->c['tenant_id'], $this->c['user_id']);
    }

    /** $user y quienes le reportan, directa o indirectamente (hasta 20 niveles). */
    public static function teamOf(Database $db, string $tenant, string $user): array
    {
        $seen = [bin2hex($user) => $user]; $level = [$user];
        for ($depth = 0; $level && $depth < 20; $depth++) {
            $next = [];
            foreach ($db->run('SELECT id FROM users WHERE tenant_id=? AND reports_to_user_id IN (' . implode(',', array_fill(0, count($level), '?')) . ')', [$tenant, ...$level])->fetchAll() as $row) {
                if (!isset($seen[bin2hex($row['id'])])) { $seen[bin2hex($row['id'])] = $row['id']; $next[] = $row['id']; }
            }
            $level = $next;
        }
        return array_values($seen);
    }
```

En el constructor, después del bloque `if ($c['platform']) { ... }` (línea 19-23), agregar:

```php
        // Pedido con la llave del Portal (2026-11-26): permisos fijos de su tipo y alcance = sus personas (PortalSubject).
        if (($c['portal_subject'] ?? null) instanceof PortalSubject) {
            $this->permissions = $c['portal_subject']->permissions();
            if (!in_array($permission, $this->permissions, true)) { throw new ApiError(403, 'permission_denied'); }
            $this->scope = $c['portal_subject']->scope();
            $feature = Features::forOperation($operation ?? '', $permission);
            if ($feature !== null && !Features::has($db, $c['tenant_id'], $feature)) { throw new ApiError(403, 'permission_denied', [], "feature_not_contracted:$feature"); }
            return;
        }
```

- [ ] **Step 4: `PortalSubject`.** Crear `backend-v4/src/PortalSubject.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * A nombre de quien pide el Portal con su llave (Keeper-On-Behalf: firm=|person=|boss=<uuid>, decision de Koichi
 * 2026-11-26). Decide que operaciones puede pedir y que personas ve; un pedido fuera de eso se niega (403 con motivo)
 * aunque el Portal se equivoque. Keeper no puede saber si el Portal dice la verdad sobre quien pide: lo registra.
 */
final class PortalSubject
{
    /** Firma y jefe (lista aprobada 2026-11-26, sin cumplimiento, sin administracion de planes, /tenants, /features, /me ni /organization). */
    private const SHARED = ['getAdminDashboard', 'getDashboardProblems', 'listUsers', 'getUser', 'getUserActivity', 'getUserWindows', 'getUserTimeline', 'getUserDaySummary',
        'getUserEffectivePlan', 'listUserEffectivePlans', 'getPeopleReport', 'getPresenceReport', 'getProductivity', 'getAppsReport', 'getSupervisorOverview',
        'getSupervisorPersonSummary', 'listHolidays', 'listHolidayCalendars', 'listAbsences', 'listTenantDevices', 'getDevice', 'getTenantProtection', 'listSchedules',
        'getDoorDaily', 'listDoorPasses', 'listInstallCoverage', 'getDeviceSecurity'];
    public const OPERATIONS = [
        'firm' => self::SHARED,
        'boss' => self::SHARED,
        // Persona: lo suyo, nunca su actividad (entrega 4 del Portal). Sus pasos por puerta si: dependen de su plan (funcion
        // 'puertas', por persona), que el Portal lee en effective-plan (decision de Koichi 2026-11-26).
        'person' => ['getUser', 'getUserEffectivePlan', 'listUserEffectivePlans', 'listHolidays', 'listHolidayCalendars', 'listAbsences', 'createAbsence',
            'listTenantDevices', 'getDevice', 'getDeviceSecurity', 'listSchedules', 'getDoorDaily', 'listDoorPasses'],
    ];
    /** x-permission de esas operaciones (la prueba lo compara con el contrato) + titulos de ventanas para firma y jefe. */
    public const PERMISSIONS = [
        'firm' => ['reportes.ver', 'usuarios.ver', 'festivos.ver', 'presencia.ver', 'equipos.ver', 'horarios.ver', 'organizacion.ver', 'cobertura.ver', 'actividad.titulos_ver'],
        'boss' => ['reportes.ver', 'usuarios.ver', 'festivos.ver', 'presencia.ver', 'equipos.ver', 'horarios.ver', 'organizacion.ver', 'cobertura.ver', 'actividad.titulos_ver'],
        'person' => ['usuarios.ver', 'reportes.ver', 'festivos.ver', 'presencia.ver', 'usuarios.editar', 'equipos.ver', 'horarios.ver', 'organizacion.ver'],
    ];
    /** Sin from devolverian toda la historia, tambien la de antes de entrar a la firma. */
    public const FIRM_NEEDS_DATE = ['listAbsences', 'getAdminDashboard'];

    /** @param list<string> $people ids binarios */
    private function __construct(public readonly string $kind, public readonly string $id, public readonly array $people, public readonly string $day, private readonly string $tenant) {}

    /** null: pedido sin nombre (solo sirve para /portal/v1/firms). */
    public static function resolve(Database $db, array $key, Request $r): ?self
    {
        $h = $r->header(PortalSignature::SUBJECT);
        if ($h === '') { return null; }
        if (!preg_match('/^(firm|person|boss)=([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/D', $h, $m)) { throw new ApiError(422, 'validation_failed', [], 'subject_invalid'); }
        $kind = $m[1]; $id = Util::bin($m[2]); $t = $key['tenant_id'];
        $exists = $kind === 'firm'
            ? $db->one("SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind='firm' AND deleted_at IS NULL", [$t, $id])
            : $db->one("SELECT id FROM users WHERE tenant_id=? AND id=? AND status='active'", [$t, $id]);
        if (!$exists) { throw new ApiError(403, 'permission_denied', [], 'subject_unknown'); }
        $day = self::day($key['timezone']);
        $people = match ($kind) {
            'person' => [$id],
            'boss' => array_values(array_filter(AdminAccess::teamOf($db, $t, $id), static fn (string $u): bool => $u !== $id)),
            'firm' => self::firmPeople($db, $t, $id, $day, $key['timezone']),
        };
        return new self($kind, $id, $people, $day, $t);
    }

    /** Primer dia del pedido (from, day o date, ya validados por el contrato); sin fecha, hoy en la zona de la empresa. */
    private static function day(string $zone): string
    {
        foreach (['from', 'day', 'date'] as $q) { if (isset($_GET[$q]) && is_string($_GET[$q]) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $_GET[$q])) { return $_GET[$q]; } }
        return (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d');
    }

    /**
     * Personas de la firma que ya estaban en ella el dia $day (decision 2026-11-26: la firma ve a la persona solo desde que
     * entro). Entrada = inicio del ultimo tramo seguido en esa firma (user_assignments); debe ser anterior al fin de $day.
     * Sin asignaciones, la persona no se ve.
     */
    private static function firmPeople(Database $db, string $tenant, string $firm, string $day, string $zone): array
    {
        $end = (new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone($zone)))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        return array_column($db->run("SELECT u.id FROM users u WHERE u.tenant_id=? AND u.firm_id=?
              AND (SELECT MIN(a.starts_at) FROM user_assignments a WHERE a.tenant_id=u.tenant_id AND a.user_id=u.id AND a.firm_id=u.firm_id
                     AND a.starts_at>COALESCE((SELECT MAX(x.starts_at) FROM user_assignments x WHERE x.tenant_id=u.tenant_id AND x.user_id=u.id AND x.firm_id<>u.firm_id),'1000-01-01'))<?
            ORDER BY u.id", [$tenant, $firm, $end])->fetchAll(), 'id');
    }

    /** Persona a la que apunta el pedido: {id} de /users/{id}..., el dueno del equipo de /devices/{id}..., user_id del cuerpo o del filtro. */
    public static function target(Database $db, string $tenant, Request $r): ?string
    {
        if ($r->resourceId !== null && str_starts_with($r->route, '/users/{id}')) { return Util::bin($r->resourceId); }
        if ($r->resourceId !== null && str_starts_with($r->route, '/devices/{id}')) { return $db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$tenant, Util::bin($r->resourceId)])['user_id'] ?? null; }
        if (is_object($r->body) && isset($r->body->user_id) && is_string($r->body->user_id)) { return Util::bin($r->body->user_id); }
        return isset($_GET['user_id']) && is_string($_GET['user_id']) ? Util::bin($_GET['user_id']) : null;
    }

    /** Niega lo que este nombre no puede pedir; lo demas lo filtra scope(). */
    public function check(Database $db, Request $r, ?string $target): void
    {
        $op = $r->operation['operationId'];
        if (!in_array($op, self::OPERATIONS[$this->kind], true)) { throw new ApiError(403, 'permission_denied', [], 'subject_route'); }
        if ($this->kind === 'firm' && in_array($op, self::FIRM_NEEDS_DATE, true) && !isset($_GET['from'])) { throw new ApiError(403, 'permission_denied', [], 'date_required'); }
        if ($op === 'createAbsence' && $target !== $this->id) { throw new ApiError(403, 'permission_denied', [], 'portal_self_only'); }
        $single = $r->resourceId !== null && (str_starts_with($r->route, '/users/{id}') || str_starts_with($r->route, '/devices/{id}'));
        if (($single || $target !== null) && !in_array($target, $this->people, true)) {
            $inFirm = $this->kind === 'firm' && $target !== null && $db->one('SELECT id FROM users WHERE tenant_id=? AND id=? AND firm_id=?', [$this->tenant, $target, $this->id]);
            throw new ApiError(403, 'permission_denied', [], $inFirm ? 'before_firm_entry' : 'subject_scope');
        }
    }

    public function scope(): AccessScope { return new AccessScope('people', [], [], [], [], $this->people); }

    public function permissions(): array { return self::PERMISSIONS[$this->kind]; }
}
```

- [ ] **Step 5: `PortalKeyGate::keyed` y contexto.** Agregar a `backend-v4/src/PortalKeyGate.php`, después de `account()`:

```php
    /**
     * Pedido de datos con la llave. $run recibe el autenticador para Application::admin (misma operacion del panel).
     * Firma y numero en su propia transaccion (quedan gastados aunque el pedido falle); siempre una fila en el registro.
     */
    public function keyed(Request $r, callable $run): array
    {
        try { $key = $this->db->transaction(fn () => (new PortalKeys($this->db))->authenticate($r)); }
        catch (ApiError $e) { error_log('keeper portal_key_rejected reason=' . (PortalSignature::$lastReason ?? $e->errorCode)); throw $e; }
        $subject = null; $target = null;
        try {
            $this->account($r);
            [$subject, $target] = $this->db->transaction(fn (): array => [PortalSubject::resolve($this->db, $key, $r), PortalSubject::target($this->db, $key['tenant_id'], $r)]);
            $response = $run(fn (): array => $this->context($r, $key, $subject, $target));
            PortalRequestLog::write($this->db, $key, $subject, $r, $target, (int) ($response['status'] ?? 200), null);
            return $response;
        } catch (ApiError $e) {
            PortalRequestLog::write($this->db, $key, $subject, $r, $target, $e->status, $e);
            throw $e;
        }
    }

    /** Contexto de la operacion: empresa de la llave, actor 'integration', alcance de quien pide. */
    private function context(Request $r, array $key, ?PortalSubject $subject, ?string $target): array
    {
        $tenant = $key['tenant_id'];
        $routeTenant = str_starts_with($r->route, '/tenants/{id}') ? Util::bin($r->resourceId) : null;
        $headerTenant = $r->header('x-tenant-id') !== '' ? Util::bin($r->header('x-tenant-id')) : null;
        if (($routeTenant ?? $tenant) !== $tenant || ($headerTenant ?? $tenant) !== $tenant) { throw new ApiError(404, 'resource_not_found'); }
        if ($subject === null) { throw new ApiError(403, 'permission_denied', [], 'subject_required'); }
        $subject->check($this->db, $r, $target);
        // Limite por llave + quien pide (decision 2026-11-26): 120/min, rafaga 30, como el de una cuenta; el de la empresa no cambia.
        $this->limiter->take([['portal-key', bin2hex($tenant . $key['id'] . $subject->kind . $subject->id), Config::number('PORTAL_KEY_RATE', 120), Config::number('PORTAL_KEY_BURST', 30)],
            ['tenant', 'admin:' . bin2hex($tenant), Config::number('ADMIN_TENANT_RATE', 600), Config::number('ADMIN_TENANT_BURST', 100)]]);
        $t = $this->db->one('SELECT * FROM tenants WHERE tenant_id=?' . ($r->method === 'GET' ? '' : ' FOR UPDATE'), [$tenant]);
        if (!$t || $t['deleted_at'] !== null) { throw new ApiError(404, 'resource_not_found'); }
        if ($t['archived_at'] !== null && $r->method !== 'GET') { throw new ApiError(409, 'invalid_transition', [], 'tenant_archived'); }
        // admin_id = id de la llave: algunas rutas arman cursores con el; no hay cuenta del panel detras.
        return ['tenant_id' => $tenant, 'admin_tenant_id' => $tenant, 'admin_id' => $key['id'], 'user_id' => $subject->kind === 'person' ? $subject->id : null, 'group_id' => null,
            'platform' => false, 'actor_type' => 'integration', 'integration_id' => $key['id'], 'principal_id' => $key['principal_id'], 'timezone' => $t['timezone'],
            'auth_revision' => (int) $t['auth_version'], 'session_id' => null, 'reauthenticated_at' => null, 'channel' => 'portal', 'portal_subject' => $subject];
    }
```

- [ ] **Step 6: Application.** En `backend-v4/src/Application.php:40-46` reemplazar el bloque `elseif ($r->portal) { ... }` por:

```php
            elseif ($r->portal) {
                // Misma API, otra puerta: sesion propia del Portal, llave del Portal (servidor a servidor) o token de persona.
                $portal = new Portal($db, $this->limiter);
                if (str_starts_with($r->route, Portal::PREFIX . '/')) { $response = $this->afterRollback($db, fn () => $db->transaction(fn () => $portal->session($r))); }
                elseif (PortalKeyGate::usesKey($r)) { $response = (new PortalKeyGate($db, $this->limiter))->keyed($r, fn (callable $context): array => $this->admin($db, $r, $context, $id)); }
                else { $response = $this->admin($db, $r, fn () => $portal->context($r), $id); }
            }
```

- [ ] **Step 7: correr y ver que pasa.** Esperado: `PASS portal key subject (<n> assertions)`. Si una comprobación de `POST /absences` falla con 428 o 422 por `Idempotency-Key`, pasar `['idempotency' => Util::uuid()]` en `$over`.

- [ ] **Step 8: commit.** Mensaje `Llave del Portal: a nombre de firma, persona o jefe, y registro de cada pedido`.

### Task 4: La firma ve a la persona solo desde que entró

**Files:** Modify `backend-v4/tests/portal-keys.php` (la regla ya está en `PortalSubject::firmPeople` y `check`; esta tarea la prueba con fechas).

**Interfaces:**
- Produces: `portalKeyMoveToNewFirm(Database $db, array $o, array $keys, string $name, string $at): string` (id binario de la firma nueva), usado también en Task 5.

- [ ] **Step 1: pruebas.** Agregar `portalKeyFirmEntryTests($db);` a `portalKeyTests()` y al final del archivo:

```php
/** Mueve a esas personas de accessOrg a una firma nueva desde $at (UTC): cierra su asignacion abierta y abre otra. */
function portalKeyMoveToNewFirm(Database $db, array $o, array $keys, string $name, string $at): string
{
    $t = $o['tenant']; $firm = Util::bin(Util::uuid());
    $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm',?)", [$t, $firm, $name]);
    foreach ($keys as $k) {
        $u = $o[$k]['id'];
        $open = $db->one('SELECT * FROM user_assignments WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', [$t, $u]);
        $db->run('UPDATE user_assignments SET ends_at=? WHERE tenant_id=? AND id=?', [$at, $t, $open['id']]);
        $db->run('INSERT INTO user_assignments (tenant_id,id,user_id,firm_id,site_id,area_id,position_id,schedule_id,company_id,starts_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$t, Util::bin(Util::uuid()), $u, $firm, $open['site_id'], $open['area_id'], $open['position_id'], $open['schedule_id'], $open['company_id'], $at]);
        $db->run('UPDATE users SET firm_id=? WHERE tenant_id=? AND id=?', [$firm, $t, $u]);
    }
    return $firm;
}

function portalKeyFirmEntryTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Entrada');
    // juan pasa de la firma A a la B el 2026-09-10 a mediodia UTC (ese dia en cualquier zona de America).
    $firmB = portalKeyMoveToNewFirm($db, $o, ['juan'], 'Firma B', '2026-09-10 12:00:00');
    $a = 'firm=' . Util::id($o['base']['firm_id']); $b = 'firm=' . Util::id($firmB); $juan = Util::id($o['juan']['id']);
    $get = fn (string $subject, string $path): array => portalKeyRequest($key, 'GET', $path, null, $subject);
    $r = $get($b, "/users/$juan/day-summary?day=2026-09-09");
    check($r[0] === 403 && $r[1]['detail'] === 'before_firm_entry', 'firm B does not see the day before juan joined');
    check($get($b, "/users/$juan/day-summary?day=2026-09-10")[0] === 200, 'firm B sees the day juan joined');
    $r = $get($a, "/users/$juan/day-summary?day=2026-09-09");
    check($r[0] === 403 && $r[1]['detail'] === 'subject_scope', 'firm A no longer sees juan, not even his days there');
    $before10 = $get($b, '/reports/people?from=2026-09-09&to=2026-09-12'); $from10 = $get($b, '/reports/people?from=2026-09-10&to=2026-09-12');
    check($before10[0] === 200 && !str_contains($before10[3], $juan) && $from10[0] === 200 && str_contains($from10[3], $juan), 'a report that starts before he joined leaves him out');
    $r = $get($b, '/absences');
    check($r[0] === 403 && $r[1]['detail'] === 'date_required', 'firm absences need a start date');
    check($get($b, '/absences?from=2026-09-10')[0] === 200, 'with a start date they are fine');
    // Vuelve a A el 2026-09-12: A lo ve desde su regreso, no desde su primer tramo.
    $o['juan'] = $db->one('SELECT * FROM users WHERE tenant_id=? AND id=?', [$t, $o['juan']['id']]);
    $db->run('UPDATE user_assignments SET ends_at=? WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', ['2026-09-12 12:00:00', $t, $o['juan']['id']]);
    $open = $db->one('SELECT * FROM user_assignments WHERE tenant_id=? AND user_id=? ORDER BY starts_at DESC LIMIT 1', [$t, $o['juan']['id']]);
    $db->run('INSERT INTO user_assignments (tenant_id,id,user_id,firm_id,site_id,area_id,position_id,schedule_id,company_id,starts_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$t, Util::bin(Util::uuid()), $o['juan']['id'], $o['base']['firm_id'], $open['site_id'], $open['area_id'], $open['position_id'], $open['schedule_id'], $open['company_id'], '2026-09-12 12:00:00']);
    $db->run('UPDATE users SET firm_id=? WHERE tenant_id=? AND id=?', [$o['base']['firm_id'], $t, $o['juan']['id']]);
    check($get($a, "/users/$juan/day-summary?day=2026-09-09")[1]['detail'] === 'before_firm_entry' && $get($a, "/users/$juan/day-summary?day=2026-09-12")[0] === 200, 'back in A, A sees him only from his return');
    echo 'PASS portal key firm entry (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

- [ ] **Step 2: correr.** Esperado: `PASS portal key firm entry (<n> assertions)`. Si `/reports/people` no trae el id de cada persona en la respuesta, usar `/reports/presence?from=...&to=...`, que lista personas; la regla probada es la misma. Si `day-summary` del 2026-09-10 responde algo distinto de 200 porque la ruta valida otra cosa del día (por ejemplo días futuros), leer el `detail` y usar la ruta `/users/{id}/timeline?day=` en su lugar; la regla probada es la misma.

- [ ] **Step 3: commit.** Mensaje `Llave del Portal: la firma ve a la persona desde que entro (pruebas)`.

### Task 5: Revisión ruta por ruta (nadie de fuera se cuela) y puertas

**Files:**
- Modify: `backend-v4/src/DoorsApi.php:13-15`, `daily()` y `passes()`; `backend-v4/tests/portal-keys.php`

**Interfaces:**
- Consumes: `portalKeyMoveToNewFirm` (Task 4), `PortalSubject::OPERATIONS` (Task 3).

- [ ] **Step 1: pruebas que fallan.** Agregar `portalKeyLeakTests($db);` a `portalKeyTests()` y al final del archivo:

```php
/** Un pedido GET por operacion de la lista, sobre la persona $probe (y su equipo). */
function portalKeyCalls(Database $db, array $o, string $probe): array
{
    $t = $o['tenant']; $u = Util::id($o[$probe]['id']); $tid = Util::id($t);
    $dev = Util::id($db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$probe]['id']])['id']);
    $d = 'from=2026-09-10&to=2026-09-11';
    return ['getAdminDashboard' => "/dashboard?$d", 'getDashboardProblems' => '/dashboard/problems', 'listUsers' => '/users?limit=100', 'getUser' => "/users/$u",
        'getUserActivity' => "/users/$u/activity?$d", 'getUserWindows' => "/users/$u/windows?$d", 'getUserTimeline' => "/users/$u/timeline?day=2026-09-10",
        'getUserDaySummary' => "/users/$u/day-summary?day=2026-09-10", 'getUserEffectivePlan' => "/users/$u/effective-plan", 'listUserEffectivePlans' => "/users/effective-plans?user_ids=$u",
        'getPeopleReport' => "/reports/people?$d", 'getPresenceReport' => '/reports/presence?day=2026-09-10', 'getProductivity' => "/reports/productivity?$d", 'getAppsReport' => "/reports/apps?$d",
        'getSupervisorOverview' => '/reports/supervisor', 'getSupervisorPersonSummary' => "/users/$u/supervisor-summary?day=2026-09-10", 'listHolidays' => '/schedules/holidays',
        'listHolidayCalendars' => '/schedules/holiday-calendars', 'listAbsences' => "/absences?$d", 'listTenantDevices' => "/tenants/$tid/devices?limit=100", 'getDevice' => "/devices/$dev",
        'getTenantProtection' => "/tenants/$tid/protection", 'listSchedules' => '/schedules', 'getDoorDaily' => '/doors/daily?date=2026-09-10', 'listDoorPasses' => '/doors/passes?date=2026-09-10',
        'listInstallCoverage' => '/devices/install-coverage', 'getDeviceSecurity' => "/devices/$dev/security",
        'listOrganization' => '/organization?limit=100', 'listTenants' => '/tenants', 'listDualJobAlerts' => '/reports/dual-job-alerts', 'getAppClassification' => '/app-classification', 'listDoors' => '/doors'];
}

/** Numeros de una respuesta, por ruta JSON, salvo los de configuracion. */
function portalKeyNumbers(mixed $v, array $skip, string $path = ''): array
{
    if (is_int($v) || is_float($v)) { return [$path => $v]; }
    if (!is_array($v)) { return []; }
    $out = [];
    foreach ($v as $k => $x) { if (!in_array((string) $k, $skip, true)) { $out += portalKeyNumbers($x, $skip, "$path/$k"); } }
    return $out;
}

function portalKeyLeakTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Fugas');
    portalKeyMoveToNewFirm($db, $o, ['jur808', 'zafra'], 'Firma B', '2026-09-02 12:00:00');
    $everyone = ['zafra', 'bl1', 'bl2', 'juan', 'ag808', 'agTorre', 'jur808', 'coord2'];
    $ids = function (array $keys) use ($db, $o, $t): array {
        $out = [];
        foreach ($keys as $k) { $out[] = Util::id($o[$k]['id']); $out[] = Util::id($db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$k]['id']])['id']); }
        return $out;
    };
    $cases = [['firm', Util::id($o['base']['firm_id']), 'juan', array_diff($everyone, ['jur808', 'zafra'])],
        ['boss', Util::id($o['coord2']['id']), 'ag808', ['ag808', 'jur808']], ['person', Util::id($o['agTorre']['id']), 'agTorre', ['agTorre']]];
    foreach ($cases as [$kind, $sid, $probe, $visible]) {
        // El id de quien pide puede salir (p. ej. reports_to del equipo de un jefe): el Portal ya lo mando.
        $hidden = array_values(array_diff($ids(array_diff($everyone, $visible)), [$sid]));
        foreach (portalKeyCalls($db, $o, $probe) as $op => $path) {
            [$status, $json, , $raw] = portalKeyRequest($key, 'GET', $path, null, "$kind=$sid");
            if (!in_array($op, PortalSubject::OPERATIONS[$kind], true)) { check($status === 403 && ($json['detail'] ?? '') === 'subject_route', "$kind cannot call $op ($status)"); continue; }
            check($status === 200, "$kind calls $op ($status " . substr($raw, 0, 300) . ')');
            $leak = array_values(array_filter($hidden, static fn (string $x): bool => str_contains($raw, $x)));
            check($leak === [], "$kind $op shows nobody outside its people " . json_encode($leak));
        }
    }
    // Firma sin personas: ningun numero de personas, equipos, tiempos ni pasos puede salir distinto de 0. Si sale, esa ruta
    // suma a toda la empresa: se arregla para usar AdminAccess::usersSql o se saca de la lista (ver Step 3).
    $empty = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm','Firma vacia')", [$t, $empty]);
    $config = ['limit', 'offset', 'version', 'calculation_version'];
    $tenantConfig = ['listHolidays', 'listHolidayCalendars', 'listSchedules'];
    foreach (portalKeyCalls($db, $o, 'juan') as $op => $path) {
        if (!in_array($op, PortalSubject::OPERATIONS['firm'], true) || in_array($op, $tenantConfig, true) || str_contains($path, Util::id($o['juan']['id'])) || str_contains($path, '/devices/') && !str_contains($path, 'install-coverage')) { continue; }
        [$status, $json, , $raw] = portalKeyRequest($key, 'GET', $path, null, 'firm=' . Util::id($empty));
        check($status === 200, "empty firm $op ($status)");
        $numbers = array_filter(portalKeyNumbers($json, $config));
        check($numbers === [], "empty firm $op adds up nobody " . json_encode($numbers));
    }
    echo 'PASS portal key leaks (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

- [ ] **Step 2: correr y ver qué falla.** Esperado: fallan al menos `firm calls getDoorDaily (403 ...scope_denied)` y `firm calls listDoorPasses`, porque `DoorsApi` exige alcance total.

- [ ] **Step 3: arreglar o sacar, ruta por ruta.** Para cada comprobación que falle:
  1. Si la ruta exige alcance total o no filtra por persona y es de **puertas** (`getDoorDaily`, `listDoorPasses`): arreglarla con el Step 4.
  2. Si es otra ruta que responde 401, 403 `scope_denied` o 500 con la llave (por ejemplo `getSupervisorOverview`, que arma sus contextos desde la sesión del panel), o deja ver a alguien de fuera, o suma a toda la empresa: **sacarla** de `PortalSubject::SHARED`, y de `OPERATIONS['person']` si estaba, y del `PERMISSIONS` que corresponda si ese permiso ya no lo usa ninguna operación del tipo (la prueba de permisos de la Task 3 lo marca). Anotar en el Resultado de este plan: operación, qué falló y por qué no se arregla aquí.
  3. Si un número distinto de 0 en la firma vacía es configuración de la empresa y no de personas (por ejemplo una meta de minutos de un horario), agregar esa clave a `$config` con un comentario que diga de dónde sale.
  No se cambia ninguna otra ruta del panel en esta tarea.

- [ ] **Step 4: puertas para la llave.** En `backend-v4/src/DoorsApi.php`, en `dispatch()` (línea 13-15) reemplazar `$this->access->requireFull();` por:

```php
        // Llave del Portal (2026-11-26): firma y jefe ven los pasos y el resumen diario de sus personas. El resto de puertas,
        // y estas mismas para las cuentas del panel, siguen siendo de alcance total.
        if (!(isset($this->c['portal_subject']) && in_array($op, ['listDoorPasses', 'getDoorDaily'], true))) { $this->access->requireFull(); }
```

En `daily()`, antes de `$rows = ...`, agregar `[$scope, $scopeArgs] = $this->access->usersSql('u');`; en la primera consulta cambiar `WHERE c.tenant_id=? AND c.source='door' AND c.occurred_at>=? AND c.occurred_at<?` por `WHERE c.tenant_id=? AND c.source='door' AND c.occurred_at>=? AND c.occurred_at<? AND $scope` y sus parámetros por `[$this->tenant, $from, $to, $this->tenant, $from, $to, ...$scopeArgs]`. En la consulta de nombres de puertas, cambiar `FROM check_ins c JOIN doors d ON d.tenant_id=c.tenant_id AND d.id=c.door_id` por `FROM check_ins c JOIN doors d ON d.tenant_id=c.tenant_id AND d.id=c.door_id JOIN users u ON u.tenant_id=c.tenant_id AND u.id=c.user_id`, agregar `AND $scope` al final de su `WHERE` y `...$scopeArgs` al final de sus parámetros. Cambiar la línea de `$waiting` por:

```php
        // Pasos sin persona: son de la empresa, no de las personas del alcance.
        $waiting = $this->access->full() ? (int) $this->db->one('SELECT COUNT(*) n FROM unmatched_check_ins WHERE tenant_id=? AND occurred_at>=? AND occurred_at<?', [$this->tenant, $from, $to])['n'] : 0;
```

En `passes()`, después de `$params = [$this->tenant, $from, $to];` agregar `[$scope, $scopeArgs] = $this->access->usersSql('u'); $sql .= " AND $scope"; array_push($params, ...$scopeArgs);`. Con alcance total `usersSql` da `1=1`: el panel no cambia.

- [ ] **Step 5: correr hasta que pase.** Esperado: `PASS portal key leaks (<n> assertions)` y la suite de motor completa en verde.

- [ ] **Step 6: commit.** Mensaje `Llave del Portal: revision ruta por ruta y puertas por persona`.

### Task 6: Prueba de la tarea 5 con la llave, documento, verificación completa

**Files:**
- Modify: `backend-v4/tests/engine.php:237-244`, este plan (Resultado)

- [ ] **Step 1: la prueba de la tarea 5 usa la llave.** En `backend-v4/tests/engine.php`, reemplazar las líneas 237-244 (desde `// Lo que dice «se entrega» ...` hasta el `check(... 'the Portal receives the same numbers')`) por:

```php
    // Lo que dice «se entrega» es lo mismo que recibe el Portal con su llave, a nombre de la firma de la persona, campo por campo.
    $key = (new PortalKeys($db))->create($t, 'Entrega');
    $path = '/users/' . Util::id($o['bl1']['id']) . '/activity?from=2026-09-10&to=2026-09-11';
    $panel = expect(adminRequest($platform, 'GET', $path), 200, 'panel activity');
    $portal = expect(portalKeyRequest($key, 'GET', $path, null, 'firm=' . Util::id($o['bl1']['firm_id'])), 200, 'portal activity');
    check($panel['totals'] === $portal['totals'] && $panel['data'] === $portal['data'] && $panel['totals']['active_seconds'] > 0, 'the Portal receives the same numbers');
    accessResetPreloginQuota();
    $a = accessAccount($db, $o, 'zafra', ['usuarios.ver', 'reportes.ver', 'equipos.ver'], AccessScope::all());
```

(Las dos últimas líneas conservan `$a`, que usa la comprobación siguiente.) Agregar `PortalKeys` al `use Keeper\{...}` del archivo. Correr la suite de motor. Esperado: `PASS engine delivery`.

- [ ] **Step 2: suite completa en segundo plano.** Desde `backend-v4`: `powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090` (unos 12 minutos). Esperado: `SMOKE PASS`. Navegador: `KEEPER_PLAYWRIGHT_MODULE=C:/Users/FumiWork/proyectos/portal-azc/node_modules/playwright KEEPER_BROWSER=firefox node tests/motor-panel.cjs` y lo mismo con `chromium`. Esperado: las 259 comprobaciones de cada uno.

- [ ] **Step 3: variante devkeep.** Mezclar en `C:\Users\FumiWork\Documents\AZCKeeper-motor-dk` (rama `motor-1125-devkeep`) y correr la suite allí (`scratchpad/suite-f3dk.sh` con otros puertos). Comparar MD5 con devkeep (`scratchpad/md5-dk.sh`) y listar los archivos a copiar. `config/portal-key.php` va en la lista; el plan no.

- [ ] **Step 4: Resultado y pedir la frase.** Escribir en este plan la sección «Resultado de la entrega 1»: commits, aserciones, rutas sacadas en la Task 5 y por qué, archivos a publicar. Pedir a Koichi: «autorizo publicar en devkeep la llave del Portal con la migración 0079». Hasta esa frase no se toca devkeep. Con la frase: contar filas de `integrations` antes y después de la migración, correr la migración, copiar, recargar php-fpm, comparar MD5, `EXPLAIN` de la consulta de `firmPeople` con una firma real, vigilar una hora. Koichi crea la llave él mismo con `config/portal-key.php create` y la pone en el Portal.

---

# Entrega 2 — motor (diseño; los pasos se escriben al terminar la entrega 1)

Todo en el motor, solo para Koichi (plataforma). Nada nuevo para el Portal.

1. **`GET /engine/portal-requests`** (plataforma): filtros `user_id` o `firm_id`, `from`/`to`, `outcome`, `cursor`, 100 por página. Por persona: filas con `target_user_id` = ella, o `subject_kind='person'` y `subject_id` = ella. Por firma: `subject_kind='firm'` y `subject_id` = la firma. Cada fila: cuándo, a nombre de quién (tipo y nombre), cuenta del Portal, qué dato (operación → nombre en español del dato), entregado o negado con su motivo en español.
2. **Ficha de la persona** (`ficha.js`), sección «Qué se entrega al Portal»: la fila de cada dato pasa a tener tres columnas (firma, jefe, persona). Estado por columna: «no se entrega a este tipo» si la operación no está en `PortalSubject::OPERATIONS`; si está, el estado de hoy (`PersonDelivery::state`). Debajo, «Pedidos del Portal»: los últimos 50 de la persona; lo negado resaltado con su motivo.
3. **Página «Portal»** (nueva, en el menú del motor): selector de firma (`/engine/companies` + firmas de la empresa). Muestra las personas de la firma con su fecha de entrada (la misma regla de `firmPeople`) y los pedidos hechos a nombre de esa firma; lo negado resaltado. Arriba, las llaves de la empresa (`PortalKeys::list`: nombre, creada, vence, último uso, revocada), sin token ni secreto. Revocar sigue siendo por `config/portal-key.php` hasta que Koichi pida un botón.
4. **`PersonDelivery`** expone por fila `by: {firm, boss, person}` con el estado de cada tipo, para que la ficha no repita la lista.
5. **Pruebas:** `tests/engine.php` (endpoint, filtros, motivo en español) y `tests/motor-panel.cjs` (las tres columnas, el registro con lo negado resaltado, la página Portal con su selector), en Firefox y Chromium.

Tamaño esperado: como el arreglo de equipos entregados (unos 8 archivos). Sin migración.

---

## Resultado de la entrega 1 (2026-11-26)

- Commits en `motor-1125`: `a51ed9c` (0079 y llaves), `6fc4da5` (firma HMAC y lista de firmas), `3e17eac` (quién pide y registro), `9f014af` (entrada a la firma), `d1f9822` (revisión ruta por ruta y puertas), `9f077e5` (prueba de la tarea 5 con la llave), `91c586f` (prueba de la lista blanca con `portalKey`). Variante: `motor-1125-devkeep` en `b68ea77`.
- Pruebas: llaves 15, firma 11, quién pide 24, entrada a la firma 7, fugas 4 (junta todas las rutas en una sola comprobación), entrega 73. Suite completa: 9.726. Navegador: 259 + 259.
- Comprobado que las pruebas fallan cuando la regla falla: regla de entrada a la firma rota → falla «firm B does not see the day before juan joined»; filtro de puertas en «todos» → fuga en pasos y resumen diario para firma, jefe y persona, y la firma vacía suma 8 personas.
- Cambios sobre el plan:
  - Persona **con** sus pasos por puerta (decisión de Koichi: «que dependa del plan en portal»; función `puertas`, por persona). Permiso `organizacion.ver` agregado al tipo persona.
  - Fuera de la lista por la revisión: `getSupervisorOverview` y `getSupervisorPersonSummary` (500: arman su contexto desde la sesión del panel, `AdminAuth::supervisorContexts`), `listHolidays` (403 `scope_denied`: exige alcance total). Abrirlas para la llave es otro cambio.
  - `getDeviceSecurity` sin reporte da 404 también con alcance total: la prueba lo compara con el panel.
  - `tests/portal.php:600`: la lista blanca se compara con `portalBearer` o `portalKey`.
- Pendiente de Koichi: el número de pedidos por minuto (hoy 120, ráfaga 30, por llave + nombre; `PORTAL_KEY_RATE` / `PORTAL_KEY_BURST` en la configuración, sin código). La sesión del Portal advierte que una firma de 40 personas pedida persona por persona pasa la ráfaga; se le indicaron los informes de varias personas.
- Publicar arrastra la parte A de la fase 4: `migrate.php` corre 0078 antes de 0079 y `AdminAccess.php` lleva los dos cambios. 22 archivos (9 nuevos); los 13 existentes en devkeep son iguales a `1d3f815`. `POLICY-COMPILER.md` no se copia. Frase: «autorizo publicar en devkeep la parte A de la fase 4 y la llave del Portal con las migraciones 0078 y 0079».

## Self-review

- Pedido 1 (llave, a nombre de quién, firma HMAC, cuenta del Portal): Tasks 1-3. Pedido 2 (límites por tipo, negado aunque el Portal se equivoque): Tasks 3-5. Pedido 3 (registro): Tasks 2-3, vistas en entrega 2. Pedido 4a-d: entrega 2. Pedido 4e: Task 6 Step 1.
- Decisiones 2026-11-26: firma desde que entró (Task 4), lista sin cumplimiento (`PortalSubject::SHARED`, prueba de la Task 5 con `listDualJobAlerts`), límite por llave + quién pide (Task 3), 90 días (Task 2 Step 5).
- Nombres usados entre tareas: `PortalKeys::create/list/revoke/authenticate/seal/open`, `PortalSignature::SUBJECT/ACCOUNT/params/verify/$lastReason`, `PortalSubject::OPERATIONS/PERMISSIONS/FIRM_NEEDS_DATE/resolve/target/check/scope/permissions`, `PortalRequestLog::insert/write`, `PortalKeyGate::usesKey/validAccount/account/firms/keyed`, `AdminAccess::teamOf`, `portalKeyRequest`, `portalKeyMoveToNewFirm`, `portalKeyCalls`.
