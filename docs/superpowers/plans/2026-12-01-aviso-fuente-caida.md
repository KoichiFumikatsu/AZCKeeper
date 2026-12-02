# Aviso de fuente caída o frenada: plan de implementación

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que Keeper avise por la campana del panel y por correo cuando una fuente de datos pasa 2 horas sin una vuelta buena, cuando una vuelta queda frenada y cuando se recupera, una sola vez por episodio.

**Architecture:** Una tabla nueva `source_alerts` (migración 0082) guarda cada episodio. `SourceHealth` la abre, la actualiza y la cierra leyendo `sync_runs`, y manda los correos pendientes por `SmtpMailer` (cliente SMTP mínimo, sin dependencias). Un comando propio, `config/source-health.php`, corre cada 10 minutos y se registra en `CronRun`. La campana (`PanelNotifications`) lee la misma tabla.

**Tech Stack:** PHP 8.2+ sin Composer (autoload PSR-4 `Keeper\` → `src/`), MySQL/MariaDB, OpenAPI `docs/architecture/openapi-v4.yaml` → `backend-v4/config/contract.json`, pruebas propias en `backend-v4/tests/*.php` con `check()`.

**Spec:** `docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md` (motor-1125 c7b39c3).

## Global Constraints

- Rama `motor-1125` en `C:\Users\FumiWork\Documents\AZCKeeper-motor`. No se sube nada a GitHub (repositorio público). Nada se publica en devkeep: lo decide Koichi con su frase («autorizo publicar en devkeep el aviso de fuentes con la migración 0082»).
- Vuelta buena = `sync_runs.status='applied' AND error_code IS NULL`. (Revisión final, Koichi 2026-12-02: además solo cuentan las vueltas del cron, `trigger_kind='schedule' AND simulate=FALSE AND status<>'running'`; umbral = máx(2 h, 2 intervalos); una fuente sin vuelta buena cuenta desde su primera vuelta del cron; con freno abierto se abre caída si la última vuelta ya no es un freno. Ver la spec.)
- Fuente vigilada = `data_sources.active=TRUE AND kind='rest' AND interval_minutes IS NOT NULL AND mode='live'` y la empresa con la función `one` en `tenant_features`.
- Límites (únicos permitidos): caída a las **2 horas** (`SourceHealth::STALE_SECONDS = 7200`, decisión de Koichi); recuperación visible **24 horas** en la campana (`PanelNotifications::RECOVERED_SECONDS = 86400`); reintento de un correo durante **24 horas** (`SourceHealth::MAIL_RETRY_SECONDS = 86400`); **10 s** de espera SMTP (`SmtpMailer::TIMEOUT = 10`); `CronRun` marca atrasado el trabajo `source_alerts` a los **30 minutos** (como `health`); el nombre de la fuente se corta a **80 caracteres** en los títulos de la campana (el contrato limita el título a 160). Ninguno más; si hace falta otro, decirle a Koichi qué, archivo y línea.
- Correo y registros sin datos de personas: empresa, fuente, qué pasó, desde cuándo, último error o motivo del freno, vueltas fallidas, duración y el enlace a Fuentes. Los errores SMTP son códigos `smtp_<paso>_<respuesta>`; nunca incluyen usuario ni contraseña.
- Configuración del correo solo en el `.env` del servidor (`KEEPER_ALERT_SMTP_HOST`, `KEEPER_ALERT_SMTP_PORT`, `KEEPER_ALERT_SMTP_USER`, `KEEPER_ALERT_SMTP_PASS`, `KEEPER_ALERT_MAIL_FROM`, `KEEPER_ALERT_MAIL_TO`); nunca en el repositorio ni en el chat. Ninguna prueba manda correo real.
- No cambian `public/assets/notifications.js` ni el menú lateral (la UI del supervisor está congelada).
- Comentarios del código en español sin tildes, como el resto del repositorio; los textos para personas (títulos, correos) sí llevan tildes. Commits con `-m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"`; agrega solo los archivos de tu tarea (nada de `.superpowers/`).
- Prohibido: `git push`; `git stash` sin etiqueta; matar procesos por nombre (solo PIDs propios); tocar devkeep o cualquier servidor; imprimir secretos.

## Entorno

- Windows 11. Suite de iteración, desde `C:\Users\FumiWork\Documents\AZCKeeper-motor\backend-v4`, con timeout 600000 ms (si no alcanza, `run_in_background` y esperar la notificación):
  - Git Bash: `KEEPER_TEST_ENGINE_ONLY=1 powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090`
  - PowerShell: `$env:KEEPER_TEST_ENGINE_ONLY='1'; powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090`
- Suite completa: el mismo comando sin `KEEPER_TEST_ENGINE_ONLY` (en PowerShell: `Remove-Item Env:KEEPER_TEST_ENGINE_ONLY -ErrorAction SilentlyContinue` antes). Termina con `SMOKE PASS: N assertions`.
- El contrato se regenera desde la raíz del repositorio: `python backend-v4/tests/export-contract.py`.
- Varios archivos usan CRLF: edita con la herramienta Edit copiando exacto el texto existente. No uses `Get-Content`/`Set-Content` de PowerShell para editar (rompen UTF-8).

## Archivos

| Archivo | Qué hace | Tarea |
|---|---|---|
| `backend-v4/src/SmtpMailer.php` (nuevo) | Cliente SMTP mínimo y lectura de `KEEPER_ALERT_*` | 1 |
| `backend-v4/tests/source-health.php` (nuevo) | Pruebas del aviso | 1-4 |
| `backend-v4/tests/smoke.php` | Registra `sourceHealthTests` | 1 |
| `backend-v4/migrations/0082_source_alerts.sql` (nuevo) | Tabla de episodios | 2 |
| `backend-v4/src/SourceHealth.php` (nuevo) | Abre, cierra y avisa | 2 |
| `backend-v4/src/DataSources.php` | Borrar una fuente borra sus episodios | 2 |
| `backend-v4/config/source-health.php` (nuevo) | Comando del cron y `--test-mail` | 3 |
| `backend-v4/src/CronRun.php` | Trabajo `source_alerts` en Salud del servidor | 3 |
| `backend-v4/tests/cron-runs.php`, `backend-v4/tests/panel-architecture.php` | Lista de trabajos con `source_alerts` | 3 |
| `backend-v4/src/PanelNotifications.php` | Sección de fuentes en la campana | 4 |
| `backend-v4/tests/notifications.php` | `data_sources` en las listas de secciones | 4 |
| `docs/architecture/openapi-v4.yaml`, `backend-v4/config/contract.json` | Trabajo nuevo; tipos y sección de la campana | 3, 4 |

---

### Task 1: Cliente SMTP

**Files:**
- Create: `backend-v4/src/SmtpMailer.php`
- Create: `backend-v4/tests/source-health.php`
- Modify: `backend-v4/tests/smoke.php` (require y llamadas)

**Interfaces:**
- Produces:
  - `Keeper\SmtpMailer::config(callable $get): ?array` (`$get(string $name): string` lee la variable sin el prefijo `KEEPER_`; devuelve `['host','port'(int),'user','pass','from','to'(list),'helo']` o `null`).
  - `Keeper\SmtpMailer::fromConfig(): ?SmtpMailer`.
  - `new SmtpMailer(array $cfg, ?callable $connect = null)`; `$connect(string $host, int $port): array{read: callable(): string, write: callable(string): void, tls: callable(): void, close: callable(): void}`.
  - `SmtpMailer::send(string $subject, string $body): void` (lanza `\RuntimeException('smtp_...')`).
  - `SmtpMailer::message(array $cfg, string $subject, string $body, string $date, string $messageId): string`.
  - En `tests/source-health.php`: `sourceHealthTests(Database $db): void`, `smtpFake(array $replies, array &$log): callable`, `smtpMailerTests(): void`.

- [ ] **Step 1: Escribir la prueba que falla**

Crear `backend-v4/tests/source-health.php`:

```php
<?php
declare(strict_types=1);
use Keeper\{Database,SmtpMailer,SourceHealth,Util};

// Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md): correo SMTP con un
// servidor falso, episodios de caida y freno, cada correo una sola vez, comando del cron y campana del panel.
function sourceHealthTests(Database $db): void
{
    smtpMailerTests();
}

/** Servidor SMTP falso: respuestas guionadas; registra lo escrito, si se subio a TLS y si se cerro. */
function smtpFake(array $replies, array &$log): callable
{
    return function (string $host, int $port) use (&$replies, &$log): array {
        $log = ['host' => $host, 'port' => $port, 'writes' => [], 'tls' => false, 'closed' => false];
        return [
            'read' => function () use (&$replies): string { if ($replies === []) { throw new RuntimeException('smtp_closed'); } return array_shift($replies); },
            'write' => function (string $data) use (&$log): void { $log['writes'][] = $data; },
            'tls' => function () use (&$log): void { $log['tls'] = true; },
            'close' => function () use (&$log): void { $log['closed'] = true; },
        ];
    };
}

function smtpMailerTests(): void
{
    $before = $GLOBALS['checks'];
    $env = ['ALERT_SMTP_HOST' => 'smtp.example.test', 'ALERT_SMTP_PORT' => '587', 'ALERT_SMTP_USER' => 'avisos@example.test', 'ALERT_SMTP_PASS' => 'clave-de-prueba',
        'ALERT_MAIL_FROM' => 'avisos@example.test', 'ALERT_MAIL_TO' => 'ops@example.test, otro@example.test', 'ORIGIN' => 'https://keeper.test'];
    $config = fn (array $over) => SmtpMailer::config(fn (string $name): string => ($over + $env)[$name] ?? '');
    $cfg = $config([]);
    check($cfg === ['host' => 'smtp.example.test', 'port' => 587, 'user' => 'avisos@example.test', 'pass' => 'clave-de-prueba', 'from' => 'avisos@example.test',
        'to' => ['ops@example.test', 'otro@example.test'], 'helo' => 'keeper.test'], 'configuration read from KEEPER_ALERT_*');
    check($config(['ALERT_SMTP_PASS' => '']) === null && $config(['ALERT_MAIL_TO' => '']) === null && $config(['ALERT_SMTP_PORT' => 'x']) === null, 'incomplete configuration: no mail');
    check($config(['ALERT_MAIL_TO' => "ops@example.test\r\nBcc: x@example.test"]) === null && $config(['ALERT_MAIL_FROM' => 'no-es-correo']) === null, 'addresses with line breaks or invalid are refused');

    $ok587 = ['220 smtp.example.test listo', '250-smtp.example.test hola', '250-STARTTLS', '250 AUTH LOGIN PLAIN', '220 adelante',
        '250-smtp.example.test hola', '250 AUTH LOGIN PLAIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok', '250 remitente ok', '250 destino ok', '251 destino ok', '354 enviar', '250 en cola', '221 adios'];
    $log = [];
    (new SmtpMailer($cfg, smtpFake($ok587, $log)))->send('Keeper: prueba ñ con tilde', "Línea uno\r\nLínea dos\r\n");
    $w = $log['writes'];
    check($log['host'] === 'smtp.example.test' && $log['port'] === 587 && $log['tls'] && $log['closed'], '587: STARTTLS before credentials, connection closed');
    check(array_slice($w, 0, 6) === ["EHLO keeper.test\r\n", "STARTTLS\r\n", "EHLO keeper.test\r\n", "AUTH LOGIN\r\n", base64_encode('avisos@example.test') . "\r\n", base64_encode('clave-de-prueba') . "\r\n"], 'EHLO, STARTTLS, EHLO again and AUTH LOGIN');
    check(array_slice($w, 6, 4) === ["MAIL FROM:<avisos@example.test>\r\n", "RCPT TO:<ops@example.test>\r\n", "RCPT TO:<otro@example.test>\r\n", "DATA\r\n"] && $w[11] === "QUIT\r\n", 'sender, every recipient, data and quit');
    $msg = $w[10];
    [$head, $body] = explode("\r\n\r\n", $msg, 2);
    check(str_ends_with($msg, "\r\n.\r\n") && !preg_match("/(?<!\r)\n/", $msg), 'message ends with the dot line and uses CRLF only');
    preg_match('/^Subject: (.+?)\r\nMessage-ID:/ms', $head, $m);
    check(mb_decode_mimeheader(str_replace("\r\n", '', $m[1] ?? '')) === 'Keeper: prueba ñ con tilde', 'subject encoded in UTF-8');
    check(str_contains($head, "\r\nTo: ops@example.test, otro@example.test\r\n") && str_contains($head, 'Content-Type: text/plain; charset=UTF-8') && str_contains($head, 'Content-Transfer-Encoding: base64')
        && base64_decode(str_replace("\r\n", '', substr($body, 0, -5))) === "Línea uno\r\nLínea dos\r\n", 'body in base64 with the text');

    $ok465 = ['220 listo', '250-hola', '250 AUTH LOGIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok', '250 ok', '250 ok', '250 ok', '354 enviar', '250 en cola', '221 adios'];
    (new SmtpMailer(['port' => 465] + $cfg, smtpFake($ok465, $log)))->send('a', 'b');
    check($log['port'] === 465 && !$log['tls'] && !in_array("STARTTLS\r\n", $log['writes'], true), '465: TLS from the start, no STARTTLS');

    $fail = function (array $replies) use ($cfg, &$log): string {
        try { (new SmtpMailer($cfg, smtpFake($replies, $log)))->send('a', 'b'); return 'sent'; } catch (RuntimeException $e) { return $e->getMessage(); }
    };
    check($fail(['220 listo', '250-hola', '250 AUTH LOGIN']) === 'smtp_no_starttls' && !in_array(base64_encode('clave-de-prueba') . "\r\n", $log['writes'], true), 'without STARTTLS on 587 no credentials are sent');
    $e = $fail(['220 listo', '250-hola', '250 STARTTLS', '220 adelante', '250 hola', '334 x', '334 y', '535 credenciales malas']);
    check($e === 'smtp_auth_535' && !str_contains($e, 'clave') && $log['closed'], 'refused login: error code without the password, connection closed');
    check($fail(['421 ocupado']) === 'smtp_greeting_421', 'a 4xx greeting fails');
    check($fail(['220 listo', '250-hola', '250 STARTTLS', '220 adelante', '250 hola', '334 x', '334 y', '235 ok', '250 ok', '550 no existe']) === 'smtp_rcpt_550', 'a refused recipient fails');
    echo 'PASS smtp mailer (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En `backend-v4/tests/smoke.php`:
- Después de `require __DIR__ . '/notifications.php';` agregar `require __DIR__ . '/source-health.php';`.
- En la línea de `KEEPER_TEST_ENGINE_ONLY`, cambiar `portalScoreTests($db); portalExternalIdTests($db);` por `portalScoreTests($db); sourceHealthTests($db); portalExternalIdTests($db);`.
- En la lista completa, cambiar la línea `    notificationTests($db);` por:

```php
    notificationTests($db);
    sourceHealthTests($db);
```

- [ ] **Step 2: Correr la suite de iteración y ver que falla**

Esperado: falla con `Class "Keeper\SmtpMailer" not found`.

- [ ] **Step 3: Escribir `backend-v4/src/SmtpMailer.php`**

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Correo del aviso de fuentes (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md): cliente SMTP minimo, sin
 * dependencias. Puerto 465 con TLS desde el inicio; cualquier otro con STARTTLS obligatorio (sin STARTTLS no se mandan
 * las credenciales). AUTH LOGIN; texto UTF-8 en base64. Los errores son codigos smtp_<paso>_<respuesta>, sin datos de la
 * cuenta. Configuracion: KEEPER_ALERT_* del .env (la pone Koichi en el servidor).
 */
final class SmtpMailer
{
    /** Segundos de espera para conectar y para cada respuesta. */
    public const TIMEOUT = 10;
    /** @var callable(string $host, int $port): array */
    private $connect;

    public function __construct(private array $cfg, ?callable $connect = null) { $this->connect = $connect ?? self::socket(...); }

    /** Configuracion completa y valida, o null (sin correo: solo la campana). $get lee una variable sin el prefijo KEEPER_. */
    public static function config(callable $get): ?array
    {
        $host = $get('ALERT_SMTP_HOST'); $port = $get('ALERT_SMTP_PORT'); $user = $get('ALERT_SMTP_USER'); $pass = $get('ALERT_SMTP_PASS'); $from = $get('ALERT_MAIL_FROM');
        $to = array_values(array_filter(array_map('trim', explode(',', $get('ALERT_MAIL_TO'))), static fn (string $a): bool => $a !== ''));
        $valid = static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n<>,]/', $a);
        if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $host) || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535 || $user === '' || $pass === ''
            || !$valid($from) || $to === [] || count(array_filter($to, $valid)) !== count($to)) { return null; }
        return ['host' => $host, 'port' => (int) $port, 'user' => $user, 'pass' => $pass, 'from' => $from, 'to' => $to, 'helo' => parse_url($get('ORIGIN'), PHP_URL_HOST) ?: 'localhost'];
    }

    public static function fromConfig(): ?self
    {
        $cfg = self::config(static fn (string $name): string => Config::get($name));
        return $cfg === null ? null : new self($cfg);
    }

    /** Manda un correo a todos los destinatarios configurados. Lanza \RuntimeException('smtp_...') si algo falla. */
    public function send(string $subject, string $body): void
    {
        $c = $this->cfg; $io = ($this->connect)($c['host'], $c['port']);
        try {
            $this->reply($io, 'greeting', [220]);
            $features = $this->ehlo($io);
            if ($c['port'] !== 465) {
                if (!in_array('STARTTLS', $features, true)) { throw new \RuntimeException('smtp_no_starttls'); }
                $this->command($io, 'STARTTLS', 'starttls', [220]);
                ($io['tls'])();
                $this->ehlo($io);
            }
            $this->command($io, 'AUTH LOGIN', 'auth', [334]);
            $this->command($io, base64_encode($c['user']), 'auth', [334]);
            $this->command($io, base64_encode($c['pass']), 'auth', [235]);
            $this->command($io, 'MAIL FROM:<' . $c['from'] . '>', 'from', [250]);
            foreach ($c['to'] as $to) { $this->command($io, 'RCPT TO:<' . $to . '>', 'rcpt', [250, 251]); }
            $this->command($io, 'DATA', 'data', [354]);
            $domain = substr((string) strrchr($c['from'], '@'), 1);
            $this->command($io, self::message($c, $subject, $body, gmdate('D, d M Y H:i:s') . ' +0000', '<' . Util::uuid() . '@' . $domain . '>') . "\r\n.", 'message', [250]);
            try { $this->command($io, 'QUIT', 'quit', [221]); } catch (\RuntimeException) { /* el correo ya quedo en cola */ }
        } finally {
            try { ($io['close'])(); } catch (\Throwable) { /* nada que cerrar */ }
        }
    }

    /** Mensaje completo (cabeceras + cuerpo) con CRLF, listo para DATA. */
    public static function message(array $cfg, string $subject, string $body, string $date, string $messageId): string
    {
        $head = ['Date: ' . $date, 'From: ' . $cfg['from'], 'To: ' . implode(', ', $cfg['to']), 'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n", 9),
            'Message-ID: ' . $messageId, 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
        return implode("\r\n", $head) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n"), "\r\n");
    }

    /** Conexion real: TLS desde el inicio en 465; en otro puerto, TCP y STARTTLS. Verifica el certificado del servidor. */
    private static function socket(string $host, int $port): array
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $s = @stream_socket_client(($port === 465 ? 'ssl' : 'tcp') . "://$host:$port", $errno, $errstr, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if ($s === false) { throw new \RuntimeException('smtp_connect'); }
        stream_set_timeout($s, self::TIMEOUT);
        return [
            'read' => static function () use ($s): string {
                $line = fgets($s, 2048);
                if ($line === false) { throw new \RuntimeException(stream_get_meta_data($s)['timed_out'] ? 'smtp_timeout' : 'smtp_closed'); }
                return rtrim($line, "\r\n");
            },
            'write' => static function (string $data) use ($s): void {
                for ($done = 0, $len = strlen($data); $done < $len; $done += $n) {
                    $n = fwrite($s, substr($data, $done));
                    if ($n === false || $n === 0) { throw new \RuntimeException('smtp_write'); }
                }
            },
            'tls' => static function () use ($s): void {
                if (stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) { throw new \RuntimeException('smtp_tls'); }
            },
            'close' => static function () use ($s): void { fclose($s); },
        ];
    }

    private function command(array $io, string $line, string $step, array $ok): void
    {
        ($io['write'])($line . "\r\n");
        $this->reply($io, $step, $ok);
    }

    /** Lee una respuesta (varias lineas «250-...» hasta la que lleva espacio) y exige uno de los codigos esperados. */
    private function reply(array $io, string $step, array $ok): array
    {
        $lines = [];
        do { $line = ($io['read'])(); $lines[] = $line; } while (strlen($line) >= 4 && $line[3] === '-');
        $code = (int) substr($line, 0, 3);
        if (!in_array($code, $ok, true)) { throw new \RuntimeException('smtp_' . $step . '_' . $code); }
        return $lines;
    }

    /** EHLO; devuelve las extensiones que anuncia el servidor en mayusculas («STARTTLS», «AUTH LOGIN PLAIN»...). */
    private function ehlo(array $io): array
    {
        ($io['write'])('EHLO ' . $this->cfg['helo'] . "\r\n");
        return array_map(static fn (string $l): string => strtoupper(trim(substr($l, 4))), $this->reply($io, 'ehlo', [250]));
    }
}
```

- [ ] **Step 4: Correr la suite de iteración y ver que pasa**

Esperado: `PASS smtp mailer (14 assertions)` y `ENGINE SMOKE PASS: N assertions`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/SmtpMailer.php backend-v4/tests/source-health.php backend-v4/tests/smoke.php
git commit -m "Aviso de fuentes: cliente SMTP minimo con STARTTLS obligatorio" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Episodios de caída y freno, y sus correos

**Files:**
- Create: `backend-v4/migrations/0082_source_alerts.sql`
- Create: `backend-v4/src/SourceHealth.php`
- Modify: `backend-v4/src/DataSources.php:122-125` (función `delete`)
- Modify: `backend-v4/tests/source-health.php`

**Interfaces:**
- Consumes: nada de la Task 1 en el código (el correo llega como `callable`); las pruebas usan `secondTenant()` (`tests/smoke.php`), `sharedPlatform()`, `adminRequest()`, `expect()` (`tests/admin.php`, `tests/smoke.php`).
- Produces:
  - Tabla `source_alerts` (columnas en el Step 3).
  - `new Keeper\SourceHealth(Database $db, ?callable $mail = null, string $origin = '')`; `$mail(string $subject, string $body): void`.
  - `SourceHealth::check(\DateTimeImmutable $now, ?string $tenant = null): array` → `['sources'=>int,'opened'=>int,'closed'=>int,'mailed'=>int,'mail_failed'=>int]` más `'mail_error'=>string` si falló algún correo, o `['skipped'=>true]` si otra pasada tiene el candado `source-health`.
  - Constantes `SourceHealth::STALE_SECONDS = 7200`, `SourceHealth::MAIL_RETRY_SECONDS = 86400`.
  - En pruebas: `sourceHealthFixture(Database $db, DateTimeImmutable $now): array` → `[$u, $t, $s, $run]` con `$run(string $status, DateTimeImmutable $at, ?string $error = null, ?string $blocked = null): void`.

- [ ] **Step 1: Escribir las pruebas que fallan**

En `backend-v4/tests/source-health.php`, reemplazar el cuerpo de `sourceHealthTests`:

```php
function sourceHealthTests(Database $db): void
{
    smtpMailerTests();
    sourceHealthStateTests($db);
    sourceHealthMailTests($db);
}
```

Y agregar al final del archivo:

```php
/** Empresa aislada (con todas las funciones) y su fuente vigilada «AZC One», creada hace 30 dias. $run guarda una vuelta que empieza y termina en $at. */
function sourceHealthFixture(Database $db, DateTimeImmutable $now): array
{
    $u = secondTenant($db); $t = $u['tenant_id']; $s = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'AZC One','rest','x',10,'live',TRUE,?)",
        [$t, $s, $now->modify('-30 days')->format('Y-m-d H:i:s.u')]);
    $run = function (string $status, DateTimeImmutable $at, ?string $error = null, ?string $blocked = null) use ($db, $t, $s): void {
        $time = $at->format('Y-m-d H:i:s.u');
        $db->run("INSERT INTO sync_runs (tenant_id,id,source_id,kind,trigger_kind,simulate,status,started_at,finished_at,blocked_reason,error_code) VALUES (?,?,?,'incremental','schedule',0,?,?,?,?,?)",
            [$t, Util::bin(Util::uuid()), $s, $status, $time, $time, $blocked, $error]);
    };
    return [$u, $t, $s, $run];
}

function sourceHealthStateTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    [, $t, $s, $run] = sourceHealthFixture($db, $now);
    $h = new SourceHealth($db, null, 'https://keeper.test');
    $rows = fn () => $db->run('SELECT kind,closed_at IS NULL abierta,last_good_at,last_error,failed_runs,open_mail,close_mail FROM source_alerts WHERE tenant_id=? AND source_id=? ORDER BY opened_at,kind', [$t, $s])->fetchAll();
    // Fuentes de la misma empresa que no se vigilan (en simulacion, inactiva, sin intervalo); ninguna tuvo una vuelta buena.
    foreach ([["'simulate'", 'TRUE', '10'], ["'live'", 'FALSE', '10'], ["'live'", 'TRUE', 'NULL']] as [$mode, $active, $interval]) {
        $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'no vigilada','rest','x',$interval,$mode,$active,?)",
            [$t, Util::bin(Util::uuid()), $now->modify('-30 days')->format('Y-m-d H:i:s.u')]);
    }
    $run('applied', $now->modify('-2 hours +1 minute'));
    $run('failed', $now->modify('-10 minutes'), 'source_http_401');
    check($h->check($now, $t) === ['sources' => 1, 'opened' => 0, 'closed' => 0, 'mailed' => 0, 'mail_failed' => 0] && $rows() === [], '1 h 59 min without a good round: no alert; unwatched sources ignored');
    check($h->check($now->modify('+1 minute'), $t)['opened'] === 1, 'at 2 h an outage opens');
    $a = $rows();
    check(count($a) === 1 && $a[0]['kind'] === 'stale' && (int) $a[0]['abierta'] === 1 && $a[0]['last_error'] === 'source_http_401' && (int) $a[0]['failed_runs'] === 1
        && $a[0]['open_mail'] === 'skipped' && $a[0]['close_mail'] === null && $a[0]['last_good_at'] !== null, 'one outage with the last error; without mail configured the mail is skipped');
    check($h->check($now->modify('+11 minutes'), $t)['opened'] === 0 && count($rows()) === 1, 'the next pass does not open another one');
    // Vuelta aplicada pero con error de las entradas por puerta: no es buena.
    $run('applied', $now->modify('+20 minutes'), 'door_events_invalid_envelope');
    $h->check($now->modify('+21 minutes'), $t);
    $a = $rows();
    check(count($a) === 1 && (int) $a[0]['abierta'] === 1 && (int) $a[0]['failed_runs'] === 2 && $a[0]['last_error'] === 'door_events_invalid_envelope', 'an applied round with a door error is not good');
    // Recuperada con la primera vuelta buena.
    $run('applied', $now->modify('+30 minutes'));
    check($h->check($now->modify('+31 minutes'), $t)['closed'] === 1, 'the first good round closes it');
    $a = $rows();
    check((int) $a[0]['abierta'] === 0 && (int) $a[0]['failed_runs'] === 2 && $a[0]['close_mail'] === 'skipped', 'closed with the failed rounds; close mail skipped without configuration');
    check($db->one('SELECT closed_at FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t, $s])['closed_at'] === $now->modify('+30 minutes')->format('Y-m-d H:i:s.u'), 'closed at the end of the good round');
    // Freno: avisa enseguida; mientras esta abierto no se abre caida; una vuelta buena posterior lo cierra.
    $run('blocked', $now->modify('+40 minutes'), null, 'too_many_deactivations');
    check($h->check($now->modify('+41 minutes'), $t)['opened'] === 1, 'a blocked round opens at once');
    $b = $rows()[1];
    check($b['kind'] === 'blocked' && (int) $b['abierta'] === 1 && $b['last_error'] === 'too_many_deactivations', 'blocked with its reason');
    $run('failed', $now->modify('+3 hours'), 'source_unreachable');
    check($h->check($now->modify('+4 hours'), $t)['opened'] === 0 && count($rows()) === 2, 'with a blocked episode open no outage opens');
    $run('applied', $now->modify('+4 hours +5 minutes'));
    check($h->check($now->modify('+4 hours +10 minutes'), $t)['closed'] === 1 && (int) $rows()[1]['abierta'] === 0, 'a later good round closes the blocked episode');
    // Fuente sin ninguna vuelta buena: cuenta desde que se creo.
    $fresh = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'Nueva','rest','x',10,'live',TRUE,?)",
        [$t, $fresh, $now->modify('-3 hours')->format('Y-m-d H:i:s.u')]);
    $r = $h->check($now, $t);
    $n = $db->one('SELECT last_good_at,last_error,failed_runs FROM source_alerts WHERE tenant_id=? AND source_id=? AND closed_at IS NULL', [$t, $fresh]);
    check($r['sources'] === 2 && $r['opened'] === 1 && $n['last_good_at'] === null && $n['last_error'] === null && (int) $n['failed_runs'] === 0, 'never a good round: counts from its creation');
    // Una fuente que deja de vigilarse pierde su episodio abierto; lo cerrado de las demas queda.
    $db->run("UPDATE data_sources SET mode='simulate' WHERE tenant_id=? AND id=?", [$t, $fresh]);
    $h->check($now, $t);
    check(!$db->one('SELECT 1 x FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t, $fresh]) && count($rows()) === 2, 'an unwatched source loses its open episode; closed history stays');
    // Una fuente descartada con episodios se puede borrar (sus episodios se van con ella).
    $db->run("INSERT INTO source_alerts (tenant_id,id,source_id,kind,opened_at,closed_at,open_mail,close_mail) VALUES (?,?,?,'stale',UTC_TIMESTAMP(6)-INTERVAL 1 DAY,UTC_TIMESTAMP(6),'skipped','skipped')", [$t, Util::bin(Util::uuid()), $fresh]);
    $platform = sharedPlatform($db); $platform['tenant'] = $t;
    expect(adminRequest($platform, 'DELETE', '/data-sources/' . Util::id($fresh)), 204, 'delete a discarded source with episodes');
    check(!$db->one('SELECT 1 x FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t, $fresh]), 'its episodes go with it');
    // Sin la funcion One no se vigila; dos pasadas a la vez: la segunda no hace nada.
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='one'", [$t]);
    check($h->check($now->modify('+1 day'), $t)['sources'] === 0, 'a company without the One connection is not watched');
    $db->run("INSERT INTO tenant_features (tenant_id,feature_code) VALUES (?,'one')", [$t]);
    $db->run("SELECT GET_LOCK('source-health',0)"); $other = new Database();
    check((new SourceHealth($other))->check($now, $t) === ['skipped' => true], 'two passes at once: the second is skipped');
    $db->run("DO RELEASE_LOCK('source-health')");
    echo 'PASS source health state (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function sourceHealthMailTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $sent = []; $down = false;
    $mail = function (string $subject, string $body) use (&$sent, &$down): void { if ($down) { throw new RuntimeException('smtp_connect'); } $sent[] = [$subject, $body]; };
    $h = new SourceHealth($db, $mail, 'https://keeper.test/');
    [, $t, $s, $run] = sourceHealthFixture($db, $now);
    $alert = fn () => $db->one('SELECT open_mail,close_mail,mail_attempts FROM source_alerts WHERE tenant_id=? AND source_id=? ORDER BY opened_at DESC LIMIT 1', [$t, $s]);
    $run('applied', $now->modify('-3 hours'));
    $run('failed', $now->modify('-10 minutes'), 'source_http_401');
    $down = true;
    $r = $h->check($now, $t);
    $a = $alert();
    check($r['opened'] === 1 && $r['mailed'] === 0 && $r['mail_failed'] === 1 && $r['mail_error'] === 'smtp_connect' && $a['open_mail'] === 'pending' && $a['close_mail'] === null
        && (int) $a['mail_attempts'] === 1 && $sent === [], 'a mail that fails stays pending with one attempt');
    $down = false;
    check($h->check($now->modify('+10 minutes'), $t)['mailed'] === 1 && count($sent) === 1 && $alert()['open_mail'] === 'sent', 'the retry sends it');
    [$subject, $body] = $sent[0];
    check($subject === 'Keeper: AZC One lleva 3 h sin sincronizar (smoke isolated tenant)', 'subject: source, hours and company ' . $subject);
    check(str_contains($body, "Empresa: smoke isolated tenant\r\nFuente: AZC One\r\nQué pasó: La fuente lleva 3 h sin una vuelta buena.\r\n") && str_contains($body, "Último error: source_http_401\r\n")
        && str_contains($body, "Vueltas fallidas: 1\r\n") && str_contains($body, 'Desde: ' . $now->modify('-3 hours')->format('Y-m-d H:i') . ' UTC (') && str_ends_with($body, "Revisar: https://keeper.test/fuentes.php\r\n"), 'body without personal data, with the link');
    check($h->check($now->modify('+20 minutes'), $t)['mailed'] === 0 && count($sent) === 1, 'sent once');
    $run('applied', $now->modify('+25 minutes'));
    $r = $h->check($now->modify('+30 minutes'), $t);
    check($r['closed'] === 1 && $r['mailed'] === 1 && $alert()['close_mail'] === 'sent', 'recovery mailed once');
    [$subject, $body] = $sent[1];
    check($subject === 'Keeper: AZC One volvió a sincronizar (smoke isolated tenant)' && str_contains($body, "Duración: 3 h 25 min\r\n") && str_contains($body, "Vueltas fallidas: 1\r\n"), 'recovery says how long and how many rounds failed');
    $run('blocked', $now->modify('+40 minutes'), null, 'too_many_deactivations');
    $h->check($now->modify('+41 minutes'), $t);
    $last = end($sent);
    check($last[0] === 'Keeper: AZC One tiene una vuelta frenada (smoke isolated tenant)' && str_contains($last[1], "Último error: too_many_deactivations\r\n"), 'blocked mail with its reason');
    // Un correo que no sale en 24 horas queda failed, sin otro intento.
    [, $t2, $s2, $run2] = sourceHealthFixture($db, $now);
    $run2('applied', $now->modify('-3 hours'));
    $down = true; $h->check($now, $t2);
    $h->check($now->modify('+24 hours +1 minute'), $t2);
    $x = $db->one('SELECT open_mail,mail_attempts FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t2, $s2]);
    check($x['open_mail'] === 'failed' && (int) $x['mail_attempts'] === 1, 'after 24 hours the mail is given up without another attempt');
    $down = false; $h->check($now->modify('+25 hours'), $t2);
    check($db->one('SELECT open_mail FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t2, $s2])['open_mail'] === 'failed', 'failed is final');
    // Una caida que termina antes de que salga su correo no manda ninguno.
    [, $t3, $s3, $run3] = sourceHealthFixture($db, $now);
    $run3('applied', $now->modify('-3 hours'));
    $down = true; $h->check($now, $t3);
    $run3('applied', $now->modify('+5 minutes'));
    $down = false; $count = count($sent);
    $h->check($now->modify('+10 minutes'), $t3);
    check($db->one('SELECT open_mail,close_mail FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t3, $s3]) === ['open_mail' => 'skipped', 'close_mail' => 'skipped'] && count($sent) === $count, 'an outage that ends before its mail left sends nothing');
    echo 'PASS source health mail (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

- [ ] **Step 2: Correr la suite de iteración y ver que falla**

Esperado: falla con `Class "Keeper\SourceHealth" not found`.

- [ ] **Step 3: Escribir la migración `backend-v4/migrations/0082_source_alerts.sql`**

```sql
-- Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md): un episodio por
-- fila. SourceHealth (config/source-health.php) lo abre, lo actualiza y lo cierra; cada correo sale una sola vez.
-- open_source_id solo tiene valor mientras el episodio esta abierto: un solo episodio abierto por fuente y tipo.
-- Sin ON DELETE CASCADE (MySQL no lo permite sobre la columna base de una columna generada): DataSources::delete los borra.
CREATE TABLE IF NOT EXISTS source_alerts (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  source_id BINARY(16) NOT NULL,
  kind ENUM('stale','blocked') NOT NULL,
  opened_at DATETIME(6) NOT NULL,
  last_good_at DATETIME(6) NULL,
  last_error VARCHAR(80) NULL,
  failed_runs INT UNSIGNED NOT NULL DEFAULT 0,
  closed_at DATETIME(6) NULL,
  open_mail ENUM('pending','sent','skipped','failed') NOT NULL,
  close_mail ENUM('pending','sent','skipped','failed') NULL,
  mail_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  open_source_id BINARY(16) GENERATED ALWAYS AS (IF(closed_at IS NULL, source_id, NULL)) STORED,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY source_alerts_open (tenant_id, open_source_id, kind),
  KEY source_alerts_source (tenant_id, source_id, closed_at),
  FOREIGN KEY (tenant_id, source_id) REFERENCES data_sources (tenant_id, id),
  CONSTRAINT source_alerts_close CHECK ((closed_at IS NULL) = (close_mail IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

- [ ] **Step 4: Escribir `backend-v4/src/SourceHealth.php`**

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md). Lo corre
 * config/source-health.php cada 10 minutos. Cada caida o freno es una fila de source_alerts: se abre una vez, se cierra con
 * la primera vuelta buena y cada correo (apertura y cierre) sale una sola vez.
 */
final class SourceHealth
{
    /** Sin vuelta buena por 2 horas = caida (Koichi 2026-12-01, «Si, con 2 horas»): 12 vueltas del cron de 10 minutos. */
    public const STALE_SECONDS = 7200;
    /** Un correo que no sale se reintenta en cada pasada; a las 24 horas del evento queda failed. */
    public const MAIL_RETRY_SECONDS = 86400;
    /** Vuelta buena: aplicada y sin error (tampoco de las entradas por puerta, que no frenan la vuelta). */
    private const GOOD = "status='applied' AND error_code IS NULL";
    /** Las fuentes que corre el cron (DataSync::due), solo en vivo: una en simulacion nunca tiene vueltas aplicadas. */
    private const WATCHED = "s.active=TRUE AND s.kind='rest' AND s.interval_minutes IS NOT NULL AND s.mode='live'
        AND EXISTS (SELECT 1 FROM tenant_features f WHERE f.tenant_id=s.tenant_id AND f.feature_code='one')";

    /** @param null|callable(string $subject, string $body): void $mail null = correo sin configurar (solo la campana). */
    public function __construct(private Database $db, private $mail = null, private string $origin = '') {}

    /** Una pasada sobre todas las empresas ($tenant limita a una: pruebas). Dos pasadas a la vez: la segunda no hace nada. */
    public function check(\DateTimeImmutable $now, ?string $tenant = null): array
    {
        if ((int) ($this->db->one("SELECT GET_LOCK('source-health',0) l")['l'] ?? 0) !== 1) { return ['skipped' => true]; }
        try {
            $out = ['sources' => 0, 'opened' => 0, 'closed' => 0, 'mailed' => 0, 'mail_failed' => 0];
            [$filter, $args] = $tenant === null ? ['', []] : [' AND s.tenant_id=?', [$tenant]];
            // Una fuente que dejo de vigilarse (inactiva, en simulacion, sin la funcion One): su episodio abierto ya no aplica.
            $this->db->run('DELETE a FROM source_alerts a JOIN data_sources s ON s.tenant_id=a.tenant_id AND s.id=a.source_id WHERE a.closed_at IS NULL AND NOT (' . self::WATCHED . ')' . $filter, $args);
            $at = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            foreach ($this->db->run('SELECT s.tenant_id,s.id,s.created_at FROM data_sources s WHERE ' . self::WATCHED . $filter . ' ORDER BY s.tenant_id,s.id', $args)->fetchAll() as $s) {
                [$opened, $closed] = $this->db->transaction(fn (): array => $this->evaluate($s, $now, $at));
                $out['sources']++; $out['opened'] += $opened; $out['closed'] += $closed;
            }
            [$out['mailed'], $out['mail_failed'], $error] = $this->mailPending($now, $filter, $args);
            if ($error !== null) { $out['mail_error'] = $error; }
            return $out;
        } finally {
            $this->db->run("DO RELEASE_LOCK('source-health')");
        }
    }

    /** Cierra, actualiza y abre los episodios de una fuente. Devuelve [abiertos, cerrados]. */
    private function evaluate(array $s, \DateTimeImmutable $now, string $at): array
    {
        $key = [$s['tenant_id'], $s['id']];
        $good = $this->db->one('SELECT MAX(finished_at) t FROM sync_runs WHERE tenant_id=? AND source_id=? AND ' . self::GOOD, $key)['t'];
        $last = $this->db->one('SELECT status,error_code,blocked_reason FROM sync_runs WHERE tenant_id=? AND source_id=? ORDER BY started_at DESC,id DESC LIMIT 1', $key);
        $error = $last === null || ($last['status'] === 'applied' && $last['error_code'] === null) ? null : ($last['error_code'] ?? $last['blocked_reason'] ?? $last['status']);
        $mail = $this->mail === null ? 'skipped' : 'pending';
        $open = []; $opened = 0; $closed = 0;
        foreach ($this->db->run('SELECT id,kind,last_good_at FROM source_alerts WHERE tenant_id=? AND source_id=? AND closed_at IS NULL FOR UPDATE', $key)->fetchAll() as $a) {
            if ($good !== null && ($a['last_good_at'] === null || $good > $a['last_good_at'])) {
                // Recuperada. Correo de cierre solo si salio el de apertura; uno de apertura aun pendiente ya no se manda.
                // close_mail va antes que open_mail: MySQL asigna de izquierda a derecha y close_mail lee el open_mail original.
                $this->db->run("UPDATE source_alerts SET closed_at=?,failed_runs=?,close_mail=IF(open_mail='sent',?,'skipped'),open_mail=IF(open_mail='pending','skipped',open_mail),mail_attempts=0 WHERE tenant_id=? AND id=?",
                    [$good, $this->failed($s, $a['last_good_at'], $good), $mail, $s['tenant_id'], $a['id']]);
                $closed++;
                continue;
            }
            $this->db->run('UPDATE source_alerts SET failed_runs=?,last_error=COALESCE(?,last_error) WHERE tenant_id=? AND id=?', [$this->failed($s, $a['last_good_at'], null), $error, $s['tenant_id'], $a['id']]);
            $open[$a['kind']] = true;
        }
        if ($last !== null && $last['status'] === 'blocked' && !isset($open['blocked'])) {
            $this->open($s, 'blocked', $at, $good, $last['blocked_reason'] ?? 'blocked', $mail);
            $open['blocked'] = true; $opened++;
        }
        // Sin ninguna vuelta buena: cuenta desde que se creo la fuente. Con un freno abierto no se abre ademas una caida.
        $since = (new \DateTimeImmutable($good ?? $s['created_at'], new \DateTimeZone('UTC')))->getTimestamp();
        if ($open === [] && $now->getTimestamp() - $since >= self::STALE_SECONDS) {
            $this->open($s, 'stale', $at, $good, $error, $mail);
            $opened++;
        }
        return [$opened, $closed];
    }

    private function open(array $s, string $kind, string $at, ?string $good, ?string $error, string $mail): void
    {
        $this->db->run('INSERT INTO source_alerts (tenant_id,id,source_id,kind,opened_at,last_good_at,last_error,failed_runs,open_mail) VALUES (?,?,?,?,?,?,?,?,?)',
            [$s['tenant_id'], Util::bin(Util::uuid()), $s['id'], $kind, $at, $good, $error === null ? null : mb_substr($error, 0, 80), $this->failed($s, $good, null), $mail]);
    }

    /** Vueltas que no fueron buenas entre $since y $until (sin limite si son null). */
    private function failed(array $s, ?string $since, ?string $until): int
    {
        return (int) $this->db->one('SELECT COUNT(*) n FROM sync_runs WHERE tenant_id=? AND source_id=? AND started_at>? AND started_at<? AND NOT (' . self::GOOD . ')',
            [$s['tenant_id'], $s['id'], $since ?? '1000-01-01 00:00:00', $until ?? '9999-12-31 23:59:59'])['n'];
    }

    /** Correos pendientes, fuera de la transaccion del estado (SMTP puede tardar). Devuelve [enviados, fallidos, ultimo error]. */
    private function mailPending(\DateTimeImmutable $now, string $filter, array $args): array
    {
        $sent = 0; $failed = 0; $error = null;
        $rows = $this->db->run("SELECT a.*,s.name source_name,s.created_at source_created,t.name tenant_name,t.timezone FROM source_alerts a
            JOIN data_sources s ON s.tenant_id=a.tenant_id AND s.id=a.source_id JOIN tenants t ON t.tenant_id=a.tenant_id
            WHERE (a.open_mail='pending' OR a.close_mail='pending')$filter ORDER BY a.opened_at", $args)->fetchAll();
        foreach ($rows as $a) {
            $field = $a['open_mail'] === 'pending' ? 'open_mail' : 'close_mail';
            $event = $field === 'open_mail' ? $a['opened_at'] : $a['closed_at'];
            if ($this->mail === null || $now->getTimestamp() - self::ts($event) > self::MAIL_RETRY_SECONDS) {
                $this->db->run("UPDATE source_alerts SET $field=? WHERE tenant_id=? AND id=?", [$this->mail === null ? 'skipped' : 'failed', $a['tenant_id'], $a['id']]);
                continue;
            }
            [$subject, $body] = $this->compose($a, $field === 'close_mail', $now);
            try {
                ($this->mail)($subject, $body);
                $this->db->run("UPDATE source_alerts SET $field='sent',mail_attempts=0 WHERE tenant_id=? AND id=?", [$a['tenant_id'], $a['id']]);
                $sent++;
            } catch (\Throwable $e) {
                $this->db->run('UPDATE source_alerts SET mail_attempts=mail_attempts+1 WHERE tenant_id=? AND id=?', [$a['tenant_id'], $a['id']]);
                $failed++; $error = CronRun::clean($e->getMessage());
            }
        }
        return [$sent, $failed, $error];
    }

    /** Asunto y cuerpo sin datos de personas: empresa, fuente, que paso, desde cuando, ultimo error, vueltas fallidas y enlace. */
    private function compose(array $a, bool $closed, \DateTimeImmutable $now): array
    {
        $since = $a['kind'] === 'blocked' ? $a['opened_at'] : ($a['last_good_at'] ?? $a['source_created']);
        $hours = intdiv(max(0, $now->getTimestamp() - self::ts($since)), 3600);
        [$what, $tail] = match (true) {
            $closed => ['La fuente volvió a sincronizar.', ' volvió a sincronizar'],
            $a['kind'] === 'blocked' => ['Una vuelta quedó frenada y espera aprobación.', ' tiene una vuelta frenada'],
            default => ["La fuente lleva $hours h sin una vuelta buena.", " lleva $hours h sin sincronizar"],
        };
        $local = (new \DateTimeImmutable($since, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($a['timezone']))->format('Y-m-d H:i');
        $lines = ['Empresa: ' . $a['tenant_name'], 'Fuente: ' . $a['source_name'], 'Qué pasó: ' . $what, 'Desde: ' . substr($since, 0, 16) . " UTC ($local {$a['timezone']})",
            'Último error: ' . ($a['last_error'] ?? 'ninguno'), 'Vueltas fallidas: ' . $a['failed_runs']];
        if ($closed) { $lines[] = 'Duración: ' . self::duration(self::ts($a['closed_at']) - self::ts($since)); }
        $lines[] = 'Revisar: ' . rtrim($this->origin, '/') . '/fuentes.php';
        return ['Keeper: ' . $a['source_name'] . $tail . ' (' . $a['tenant_name'] . ')', implode("\r\n", $lines) . "\r\n"];
    }

    private static function ts(string $utc): int { return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp(); }

    private static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds); $d = intdiv($seconds, 86400); $h = intdiv($seconds % 86400, 3600); $m = intdiv($seconds % 3600, 60);
        return ($d > 0 ? "$d d " : '') . ($d > 0 || $h > 0 ? "$h h " : '') . "$m min";
    }
}
```

- [ ] **Step 5: Borrar los episodios al borrar una fuente**

En `backend-v4/src/DataSources.php`, función `delete`, cambiar:

```php
        $this->db->run('DELETE FROM sync_runs WHERE tenant_id=? AND source_id=?', [$this->tenant, $s['id']]);
```

por:

```php
        $this->db->run('DELETE FROM sync_runs WHERE tenant_id=? AND source_id=?', [$this->tenant, $s['id']]);
        $this->db->run('DELETE FROM source_alerts WHERE tenant_id=? AND source_id=?', [$this->tenant, $s['id']]);
```

- [ ] **Step 6: Correr la suite de iteración y ver que pasa**

Esperado: `PASS smtp mailer (14 assertions)`, `PASS source health state (…)`, `PASS source health mail (11 assertions)` y `ENGINE SMOKE PASS: N assertions`.

- [ ] **Step 7: Commit**

```bash
git add backend-v4/migrations/0082_source_alerts.sql backend-v4/src/SourceHealth.php backend-v4/src/DataSources.php backend-v4/tests/source-health.php
git commit -m "Aviso de fuentes: episodios de caida y freno con un correo por apertura y cierre" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Comando del cron y Salud del servidor

**Files:**
- Create: `backend-v4/config/source-health.php`
- Modify: `backend-v4/src/CronRun.php:11-15` (`JOBS`)
- Modify: `docs/architecture/openapi-v4.yaml` (enum de `jobs.job`) y regenerar `backend-v4/config/contract.json`
- Modify: `backend-v4/tests/cron-runs.php:22`, `backend-v4/tests/panel-architecture.php:58`
- Modify: `backend-v4/tests/source-health.php`

**Interfaces:**
- Consumes: `SmtpMailer::fromConfig(): ?SmtpMailer`, `SmtpMailer::send(string, string): void` (Task 1); `new SourceHealth(Database, ?callable, string)`, `SourceHealth::check(\DateTimeImmutable, ?string): array` (Task 2); `cronScript(string $script, array $args): array` y `cronJob(array $jobs, string $job): array` de `tests/cron-runs.php`.
- Produces: trabajo `source_alerts` en `CronRun::JOBS` (`label` «Aviso de fuentes caídas», `every` «cada 10 minutos», `stale_minutes` 30); comando `php config/source-health.php` (pasada) y `php config/source-health.php --test-mail` (correo de prueba; sin configuración sale con 1 y `mail_not_configured`).

- [ ] **Step 1: Escribir las pruebas que fallan**

En `backend-v4/tests/source-health.php`, agregar `sourceHealthCronTests($db);` al final de `sourceHealthTests` (después de `sourceHealthMailTests($db);`) y esta función al final del archivo:

```php
function sourceHealthCronTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $db->run("DELETE FROM cron_runs WHERE job='source_alerts'");
    [$exit, $err] = cronScript('source-health.php', []);
    $job = cronJob(Keeper\CronRun::health($db), 'source_alerts');
    check($exit === 0 && $err === '' && $job['status'] === 'ok' && $job['stale_after_minutes'] === 30 && $job['label'] === 'Aviso de fuentes caídas', 'the scheduled task runs and is seen in server health ' . $err);
    $db->run('RENAME TABLE source_alerts TO source_alerts_away');
    [$exit, $err] = cronScript('source-health.php', []);
    $db->run('RENAME TABLE source_alerts_away TO source_alerts');
    check($exit === 1 && str_starts_with($err, 'source_alerts_failed: PDOException') && cronJob(Keeper\CronRun::health($db), 'source_alerts')['status'] === 'failed', 'a failed pass is registered and exits with 1');
    [$exit, $err] = cronScript('source-health.php', ['--test-mail']);
    check($exit === 1 && trim($err) === 'mail_not_configured', 'test mail without configuration says so and sends nothing');
    echo 'PASS source health cron (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En `backend-v4/tests/cron-runs.php` línea 22 cambiar `['productivity', 'retention', 'health']` por `['productivity', 'retention', 'health', 'source_alerts']`.

En `backend-v4/tests/panel-architecture.php` línea 58 cambiar `['productivity','retention','health']` por `['productivity','retention','health','source_alerts']`.

- [ ] **Step 2: Correr la suite de iteración y ver que falla**

Esperado: falla en `the scheduled task runs and is seen in server health` (no existe el comando ni el trabajo).

- [ ] **Step 3: Agregar el trabajo a `backend-v4/src/CronRun.php`**

Cambiar:

```php
        'health' => ['label' => 'Estado de los módulos', 'every' => 'cada 10 minutos', 'stale_minutes' => 30],
    ];
```

por:

```php
        'health' => ['label' => 'Estado de los módulos', 'every' => 'cada 10 minutos', 'stale_minutes' => 30],
        'source_alerts' => ['label' => 'Aviso de fuentes caídas', 'every' => 'cada 10 minutos', 'stale_minutes' => 30],
    ];
```

- [ ] **Step 4: Escribir `backend-v4/config/source-health.php`**

```php
<?php
declare(strict_types=1);
// Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md).
// Cron: 5-59/10 * * * * (minutos 5, 15, 25...: cinco minutos despues de sync-cron.php).
// Correo (opcional): KEEPER_ALERT_SMTP_HOST, KEEPER_ALERT_SMTP_PORT, KEEPER_ALERT_SMTP_USER, KEEPER_ALERT_SMTP_PASS,
// KEEPER_ALERT_MAIL_FROM y KEEPER_ALERT_MAIL_TO; sin ellas, solo la campana del panel.
// --test-mail: manda un correo de prueba con esa configuracion y termina (no toca los avisos).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{Config,CronRun,Database,SmtpMailer,SourceHealth,Util};
$smtp = SmtpMailer::fromConfig();
if (in_array('--test-mail', array_slice($argv, 1), true)) {
    if ($smtp === null) { fwrite(STDERR, "mail_not_configured\n"); exit(1); }
    try {
        $smtp->send('Keeper: correo de prueba del aviso de fuentes', "Si llega este correo, el aviso de fuentes de Keeper puede escribir a esta dirección.\r\n");
        echo "test_mail_sent\n"; exit(0);
    } catch (Throwable $e) { fwrite(STDERR, 'test_mail_failed: ' . CronRun::clean($e->getMessage()) . PHP_EOL); exit(1); }
}
$db = null;
try {
    $db = new Database(); CronRun::start($db, 'source_alerts');
    $mail = $smtp === null ? null : static function (string $subject, string $body) use ($smtp): void { $smtp->send($subject, $body); };
    $result = (new SourceHealth($db, $mail, Config::get('ORIGIN')))->check(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    isset($result['skipped']) ? CronRun::skipped($db, 'source_alerts') : CronRun::ok($db, 'source_alerts');
    echo Util::json($result + ['mail' => $smtp === null ? 'not_configured' : 'configured']) . PHP_EOL;
} catch (Throwable $e) {
    try { CronRun::fail($db ?? new Database(), 'source_alerts', $e); } catch (Throwable) {}
    fwrite(STDERR, 'source_alerts_failed: ' . get_class($e) . ': ' . CronRun::clean($e->getMessage()) . PHP_EOL); exit(1);
}
```

- [ ] **Step 5: Contrato**

En `docs/architecture/openapi-v4.yaml`, dentro de `jobs` (esquema de Salud del servidor), cambiar:

```yaml
                enum: [productivity, retention, health]
```

por:

```yaml
                enum: [productivity, retention, health, source_alerts]
```

Regenerar desde la raíz: `python backend-v4/tests/export-contract.py`.

- [ ] **Step 6: Correr las suites y ver que pasan**

- Iteración. Esperado: `PASS source health cron (3 assertions)` y `ENGINE SMOKE PASS: N assertions`.
- Completa (toca `cron-runs.php` y `panel-architecture.php`, que solo corren ahí). Esperado: `SMOKE PASS: N assertions`.

- [ ] **Step 7: Commit**

```bash
git add backend-v4/config/source-health.php backend-v4/src/CronRun.php backend-v4/tests/source-health.php backend-v4/tests/cron-runs.php backend-v4/tests/panel-architecture.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json
git commit -m "Aviso de fuentes: comando del cron con correo de prueba y registro en Salud del servidor" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Campana del panel

**Files:**
- Modify: `backend-v4/src/PanelNotifications.php`
- Modify: `docs/architecture/openapi-v4.yaml` (`PanelNotifications.available`, `items`, `PanelNotificationItem.type`) y regenerar `backend-v4/config/contract.json`
- Modify: `backend-v4/tests/notifications.php:78,156,158,161`
- Modify: `backend-v4/tests/source-health.php`

**Interfaces:**
- Consumes: tabla `source_alerts` y `SourceHealth::check` (Task 2); `sourceHealthFixture` (Task 2); `adminFixture(Database, array $u, array $permissions, bool $platform = false, string $scope = 'tenant', array $scopeIds = [])`, `adminRequest`, `expect`, `accessResetPreloginQuota` (pruebas existentes).
- Produces: sección `data_sources` en `available`; tipos `source_down` y `source_blocked` (grupo `alerts`) y `source_recovered` (grupo `today`), con `href` `/fuentes.php`; constante `PanelNotifications::RECOVERED_SECONDS = 86400`.

- [ ] **Step 1: Escribir las pruebas que fallan**

En `backend-v4/tests/source-health.php`, agregar `sourceHealthPanelTests($db);` al final de `sourceHealthTests` y esta función al final del archivo:

```php
function sourceHealthPanelTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    [$u, $t, , $run] = sourceHealthFixture($db, $now);
    $person = function (string $name) use ($db, $u, $t): array {
        $id = Util::bin(Util::uuid());
        $db->run('INSERT INTO users (tenant_id,id,display_name,firm_id,site_id,area_id,position_id,schedule_id) VALUES (?,?,?,?,?,?,?,?)', [$t, $id, $name, $u['firm_id'], $u['site_id'], $u['area_id'], $u['position_id'], $u['schedule_id']]);
        return ['tenant_id' => $t, 'id' => $id];
    };
    accessResetPreloginQuota();
    $viewer = adminFixture($db, $u, ['integraciones.ver']);
    $siteViewer = adminFixture($db, $person('integraciones de una sede'), ['integraciones.ver'], false, 'site', [$u['site_id']]);
    $reports = adminFixture($db, $person('solo reportes'), ['reportes.ver']);
    $get = fn (array $a, string $label) => expect(adminRequest($a, 'GET', '/notifications'), 200, $label);
    $byType = fn (array $n) => array_column($n['items'], null, 'type');
    $h = new SourceHealth($db, null, 'https://keeper.test');

    $n = $get($viewer, 'integrations viewer without episodes');
    check($n['available'] === ['data_sources'] && $n['items'] === [] && $n['badge_count'] === 0, 'section available to integraciones.ver, nothing pending');
    check(!in_array('data_sources', $get($siteViewer, 'site-scoped integrations')['available'], true), 'the Fuentes screen is company-wide: a site scope does not see it');
    check(!in_array('data_sources', $get($reports, 'reports only')['available'], true), 'without integraciones.ver the section is hidden');
    // Dos fuentes caidas: AZC One (ultima vuelta buena hace 5 h) y «Otra fuente» (nunca tuvo una; creada hace 30 dias).
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'Otra fuente','rest','x',10,'live',TRUE,?)",
        [$t, Util::bin(Util::uuid()), $now->modify('-30 days')->format('Y-m-d H:i:s.u')]);
    $run('applied', $now->modify('-5 hours'));
    $run('failed', $now->modify('-150 minutes'), 'source_http_401');
    $h->check($now->modify('-2 hours'), $t);
    $n = $get($viewer, 'two sources down');
    check(($byType($n)['source_down'] ?? null) === ['type' => 'source_down', 'group' => 'alerts', 'count' => 2, 'unseen' => true, 'title' => '2 fuentes llevan horas sin sincronizar', 'href' => '/fuentes.php']
        && $n['badge_count'] === 2, 'open outages are alerts that count one per source');
    // AZC One se recupera; la otra sigue caida.
    $run('applied', $now->modify('-1 hour'));
    $h->check($now, $t);
    $n = $get($viewer, 'one recovered');
    check($byType($n)['source_down']['count'] === 1 && $byType($n)['source_down']['title'] === 'Otra fuente lleva 720 h sin sincronizar', 'a single source by name and hours');
    check(($byType($n)['source_recovered'] ?? null) === ['type' => 'source_recovered', 'group' => 'today', 'count' => 1, 'unseen' => true, 'title' => 'AZC One volvió a sincronizar', 'href' => '/fuentes.php']
        && $n['badge_count'] === 2, 'recovery in the day group, unseen');
    $n = expect(adminRequest($viewer, 'POST', '/notifications/seen'), 200, 'open the list');
    check($n['badge_count'] === 1 && $byType($n)['source_recovered']['unseen'] === false, 'opening the list marks the recovery seen');
    // Freno en AZC One: mientras la fuente tenga un episodio abierto no se muestra su recuperacion.
    $run('blocked', $now->modify('-30 minutes'), null, 'too_many_deactivations');
    $h->check($now, $t);
    $n = $get($viewer, 'blocked');
    check(($byType($n)['source_blocked'] ?? null) === ['type' => 'source_blocked', 'group' => 'alerts', 'count' => 1, 'unseen' => true, 'title' => 'AZC One tiene una vuelta frenada esperando aprobación', 'href' => '/fuentes.php']
        && !isset($byType($n)['source_recovered']) && $n['badge_count'] === 2, 'blocked alert; no recovery while the source has an open episode');
    // La recuperacion se ve 24 horas; sin la funcion One la seccion no existe.
    $run('applied', $now->modify('-10 minutes'));
    $h->check($now, $t);
    $db->run('UPDATE source_alerts SET closed_at=closed_at-INTERVAL 25 HOUR WHERE tenant_id=? AND closed_at IS NOT NULL', [$t]);
    $n = $get($viewer, 'old recovery');
    check(!isset($byType($n)['source_recovered']) && !isset($byType($n)['source_blocked']) && $byType($n)['source_down']['count'] === 1, 'recovery visible for 24 hours');
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='one'", [$t]);
    $n = $get($viewer, 'without One');
    check($n['available'] === [] && $n['items'] === [], 'a company without the One connection does not see the section');
    $db->run("INSERT INTO tenant_features (tenant_id,feature_code) VALUES (?,'one')", [$t]);
    echo 'PASS source health panel (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En `backend-v4/tests/notifications.php` (la cuenta de plataforma ahora también ve la sección de fuentes, porque la empresa de prueba tiene la función `one`):
- Línea 78: `['dual_job', 'suspicious_apps', 'late_arrivals', 'not_connected', 'absences']` → `['dual_job', 'suspicious_apps', 'late_arrivals', 'not_connected', 'absences', 'data_sources']`.
- Línea 156: `check($p['available'] === ['late_arrivals', 'not_connected'] && array_column(` → `check($p['available'] === ['late_arrivals', 'not_connected', 'data_sources'] && array_column(` (la línea 157, del coordinador, no cambia: su rol no tiene `integraciones.ver`).
- Línea 158: `feature_code='presencia'` → `feature_code IN ('presencia','one')`.
- Línea 161: `foreach (['cumplimiento', 'ausencias', 'presencia'] as $code)` → `foreach (['cumplimiento', 'ausencias', 'presencia', 'one'] as $code)`.

- [ ] **Step 2: Correr la suite de iteración y ver que falla**

Esperado: falla en `section available to integraciones.ver, nothing pending`.

- [ ] **Step 3: Contrato**

En `docs/architecture/openapi-v4.yaml`, esquema `PanelNotifications`, cambiar:

```yaml
          description: Secciones que esta cuenta puede ver (función comprada y permiso del rol).
          maxItems: 5
          items:
            type: string
            enum:
            - dual_job
            - suspicious_apps
            - late_arrivals
            - not_connected
            - absences
        items:
          type: array
          maxItems: 5
```

por:

```yaml
          description: Secciones que esta cuenta puede ver (función comprada y permiso del rol). data_sources = aviso de fuentes (función one, integraciones.ver y alcance de empresa completa).
          maxItems: 6
          items:
            type: string
            enum:
            - dual_job
            - suspicious_apps
            - late_arrivals
            - not_connected
            - absences
            - data_sources
        items:
          type: array
          maxItems: 8
```

Y en `PanelNotificationItem.type` cambiar:

```yaml
          enum:
          - dual_job
          - suspicious_apps
          - late_arrivals
          - not_connected
          - absences
        group:
```

por:

```yaml
          enum:
          - dual_job
          - suspicious_apps
          - late_arrivals
          - not_connected
          - absences
          - source_down
          - source_blocked
          - source_recovered
        group:
```

Regenerar desde la raíz: `python backend-v4/tests/export-contract.py`.

- [ ] **Step 4: Sección en `backend-v4/src/PanelNotifications.php`**

En el comentario de la clase, después de la línea ` * no una por persona.` agregar:

```php
 * Fuentes de datos (aviso de fuentes, spec 2026-12-01): caidas y frenos abiertos de source_alerts como alertas y las
 * recuperadas de las ultimas 24 horas en la jornada de hoy. Solo con alcance de empresa completa, como la pantalla Fuentes.
```

Después de `private const WINDOW_DAYS = 30;` agregar:

```php
    /** La recuperacion de una fuente se ve en la jornada de hoy durante 24 horas. */
    public const RECOVERED_SECONDS = 86400;
```

En `collect()`, cambiar:

```php
        $out = ['day' => $today, 'from' => $from, 'to' => $to, 'dual_job' => null, 'suspicious_apps' => null, 'late' => null, 'not_connected' => null, 'absent' => null];
```

por:

```php
        $out = ['day' => $today, 'from' => $from, 'to' => $to, 'dual_job' => null, 'suspicious_apps' => null, 'late' => null, 'not_connected' => null, 'absent' => null, 'sources' => null];
```

y, después de la línea `if ($access = $this->section('ausencias', 'presencia.ver', 'listAbsences')) { $out['absent'] = $this->absent($access, $today, $to); }`, agregar:

```php
        if (($access = $this->section('one', 'integraciones.ver', 'listDataSources')) && $access->full()) { $out['sources'] = $this->sources(); }
```

Antes de `private function render(array $d, ?array $state): array` agregar:

```php
    /** Episodios de fuentes de la empresa (SourceHealth los abre y cierra): abiertos y cerrados en las ultimas 24 horas. */
    private function sources(): array
    {
        return $this->db->run('SELECT a.source_id,a.kind,a.closed_at,a.last_good_at,s.name,s.created_at source_created FROM source_alerts a
            JOIN data_sources s ON s.tenant_id=a.tenant_id AND s.id=a.source_id
            WHERE a.tenant_id=? AND (a.closed_at IS NULL OR a.closed_at>UTC_TIMESTAMP(6)-INTERVAL ? SECOND) ORDER BY s.name,a.opened_at', [$this->tenant, self::RECOVERED_SECONDS])->fetchAll();
    }

    /** Caidas y frenos abiertos (alertas, una cuenta por fuente) y fuentes recuperadas sin episodio abierto (jornada de hoy). */
    private static function sourceItems(array $rows, ?string $seenAt): array
    {
        $name = static fn (array $a): string => mb_substr($a['name'], 0, 80);
        $open = []; $back = [];
        foreach ($rows as $a) { if ($a['closed_at'] === null) { $open[$a['kind']][] = $a; } }
        $busy = array_column(array_merge(...array_values($open)), 'source_id');
        foreach ($rows as $a) {
            if ($a['closed_at'] !== null && !in_array($a['source_id'], $busy, true) && $a['closed_at'] > ($back[$a['source_id']]['closed_at'] ?? '')) { $back[$a['source_id']] = $a; }
        }
        $items = [];
        if ($down = $open['stale'] ?? []) {
            $since = new \DateTimeImmutable($down[0]['last_good_at'] ?? $down[0]['source_created'], new \DateTimeZone('UTC'));
            $hours = intdiv(max(0, time() - $since->getTimestamp()), 3600);
            $items[] = ['type' => 'source_down', 'group' => 'alerts', 'count' => count($down), 'unseen' => true,
                'title' => count($down) === 1 ? $name($down[0]) . " lleva $hours h sin sincronizar" : count($down) . ' fuentes llevan horas sin sincronizar', 'href' => '/fuentes.php'];
        }
        if ($blocked = $open['blocked'] ?? []) {
            $items[] = ['type' => 'source_blocked', 'group' => 'alerts', 'count' => count($blocked), 'unseen' => true,
                'title' => count($blocked) === 1 ? $name($blocked[0]) . ' tiene una vuelta frenada esperando aprobación' : count($blocked) . ' fuentes tienen vueltas frenadas esperando aprobación', 'href' => '/fuentes.php'];
        }
        if ($back !== []) {
            $last = max(array_column($back, 'closed_at')); $first = reset($back);
            $items[] = ['type' => 'source_recovered', 'group' => 'today', 'count' => count($back), 'unseen' => $seenAt === null || $last > $seenAt,
                'title' => count($back) === 1 ? $name($first) . ' volvió a sincronizar' : count($back) . ' fuentes volvieron a sincronizar', 'href' => '/fuentes.php'];
        }
        return $items;
    }
```

En `render()`, antes de la línea `        $badge = 0; foreach ($items as $item) {`, agregar:

```php
        if ($d['sources'] !== null) {
            $available[] = 'data_sources';
            array_push($items, ...self::sourceItems($d['sources'], $state['seen_at'] ?? null));
        }
```

- [ ] **Step 5: Correr las suites y ver que pasan**

- Iteración. Esperado: `PASS source health panel (…)` y `ENGINE SMOKE PASS: N assertions`.
- Completa (toca `notifications.php`). Esperado: `PASS notifications (…)` y `SMOKE PASS: N assertions`.

- [ ] **Step 6: Commit**

```bash
git add backend-v4/src/PanelNotifications.php backend-v4/tests/source-health.php backend-v4/tests/notifications.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json
git commit -m "Aviso de fuentes: caidas, frenos y recuperaciones en la campana del panel" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Verificación final (controlador)

- [ ] **Step 1:** Suite completa en `motor-1125`. Esperado: `SMOKE PASS: N assertions` con `PASS smtp mailer`, `PASS source health state`, `PASS source health mail`, `PASS source health cron`, `PASS source health panel` y `PASS notifications`.
- [ ] **Step 2:** Revisión final de toda la rama contra la spec y estas restricciones (subagente, modelo más capaz).
- [ ] **Step 3:** Anotar el resultado al final de este plan (commits, suites) y en las dos memorias.

## Publicación en devkeep (NO es parte de este plan; solo con la frase de Koichi)

Frase: «autorizo publicar en devkeep el aviso de fuentes con la migración 0082». Antes de publicar se consulta la migración con Koichi. Orden corregido por la revisión final (2026-12-02):

1. Portar los commits a `motor-1125-devkeep` (worktree `AZCKeeper-motor-dk`, sin pantallazos) y correr ahí la suite de iteración.
2. Consulta previa de solo lectura en devkeep (EXPLAIN antes, menos de 10 s): por cada fuente vigilada, última vuelta buena del cron y estado de la última vuelta del cron. Lo que pase del umbral o esté frenado avisará en la primera pasada: decírselo a Koichi antes. Incluir en el EXPLAIN las dos consultas de `SourceHealth` que recorren el historial de la fuente (`MAX(finished_at)` de vueltas buenas y `MIN(finished_at)` de la primera buena después de `last_good_at`): `sync_runs` no tiene retención.
3. MD5 antes (contra el último publicado). Copiar al servidor y correr la migración 0082 como `keeper` ANTES de poner los archivos PHP en su lugar (la campana consulta `source_alerts`; sin la tabla devuelve 500). Archivos: nuevos `migrations/0082_source_alerts.sql`, `src/SourceHealth.php`, `src/SmtpMailer.php`, `config/source-health.php`; cambiados `src/CronRun.php`, `src/PanelNotifications.php`, `src/DataSources.php`, `config/contract.json`. `artifacts/deploy-files.sh` con respaldo; recargar `php8.3-fpm`; MD5 después.
4. Koichi pone en el `.env` las variables `KEEPER_ALERT_*` de un buzón de supremebox (no pasan por el chat) y corre `php config/source-health.php --test-mail` como `keeper`. Esperado: `test_mail_sent` y el correo en el buzón destino. Ojo: `Config::load` rechaza cualquier línea del `.env` que no sea `NOMBRE=valor` y eso tumba la web y los crons; el `--test-mail` lo comprueba enseguida.
5. Recién entonces la línea de cron del usuario `keeper` (Hestia): `5-59/10 * * * * /usr/bin/php /home/keeper/web/devkeep.azclegal.com/public_html/config/source-health.php >> /home/keeper/web/devkeep.azclegal.com/private/source-health.log 2>&1` (un episodio que se abre sin correo configurado queda `skipped` para siempre).
6. Vigilar `private/source-health.log` y Salud del servidor en las dos primeras pasadas.

## Resultado (2026-12-02)

- Commits en `motor-1125`: 89aba74 (SMTP), 00e36e4 + cdaf7ce (episodios; las simulaciones no cuentan), 3cd65c4 + e9d3a1b (comando del cron; pruebas sin correo real), 70a37a1 (campana), 4346393 (revisión final: solo vueltas del cron, umbral por intervalo, fuentes nuevas sin falso aviso, nombres sin caracteres de control, primera vuelta buena, candado por base), bc4601b (una fuente que no se puede evaluar marca el trabajo como fallido). Documentos: 3ff3b6b, de32a7f.
- Suite completa: `SMOKE PASS: 10041 assertions` (smtp mailer 15, source health state 25, mail 13, cron 5, panel 40, notifications 90).
- Revisión de cada tarea y revisión final de toda la rama (dos rondas) aprobadas. Decisiones de Koichi del 2026-12-02 en la spec («Definiciones» y «Consecuencias aceptadas»).
- No publicado en devkeep. Falta la frase de Koichi y portar los commits a `motor-1125-devkeep`.
