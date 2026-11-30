# Puntaje de la persona por la llave del Portal: plan técnico

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tres rutas para la llave del Portal (búsqueda por número de One, puntaje de la persona y tabla de su área) con ajustes que rigen desde una fecha.

**Architecture:** El puntaje se calcula en cada pedido (opción A) sobre las filas de `ActivityReports::readRows`, que ya traen la jornada, la llegada (equipo o puerta), los minutos tarde, el margen de la empresa y las partes de productividad de cada día. Una clase pura (`PersonScore::compute`) suma esas filas; los pesos y el límite viven en `score_settings` (migración 0081). La búsqueda por número de One va como `/portal/v1/firms` (sin quien pide); el puntaje y el área son operaciones del panel que solo responden con la llave a nombre de una persona.

**Tech Stack:** PHP 8.3, MySQL 8 en las pruebas y MariaDB en devkeep, contrato OpenAPI exportado con `backend-v4/tests/export-contract.py`, suite `backend-v4/tests/mysql-smoke.ps1`.

**Spec:** `docs/superpowers/specs/2026-11-30-puntaje-portal-design.md`.

## Global Constraints

- Rama `motor-1125` en `C:\Users\FumiWork\Documents\AZCKeeper-motor`. No se sube nada a GitHub (repositorio público): cada push lo decide Koichi.
- Nada se publica en devkeep sin la frase literal de Koichi. La migración 0081 se le consulta antes de correrla en devkeep.
- Medir en devkeep: solo SELECT sueltos, `READ UNCOMMITTED`, `max_statement_time` de 10 s o menos, `EXPLAIN` antes. Nada de `CREATE TABLE ... SELECT`.
- La pantalla del supervisor está congelada: los ajustes se cambian solo con el comando del servidor.
- Límites: solo los de la spec (62 días, pesos que suman 100, límite mayor que 0, `emp-` y dígitos, mínimo 7 días en la tabla del área) y `maxItems: 2000` en la tabla del área (igual que la lista de firmas). Ninguno más; si hace falta otro, decirle a Koichi qué, archivo y línea.
- Fórmula (spec §5): días que cuentan = jornada del calendario mayor que 0; asistido = datos del equipo o paso de entrada por puerta; tiempo productivo = peso × mín(1, P ÷ J) donde un día con datos del equipo suma su jornada (`workday_seconds`) a J y su `workday_productive_seconds` a P, un día sin equipo ni puerta suma su jornada a J y 0 a P, y un día solo con puerta queda fuera; si J = 0 la parte va `null` y el total se escala a 100: (asistencia + puntualidad) ÷ (peso de asistencia + peso de puntualidad) × 100, con `scaled: true` (Task 4b; si esos dos pesos son 0, total `null` y `scaled: false`) (decisión 5 de la spec); puntualidad = promedio sobre los días asistidos con hora de llegada de: 1 hasta el margen, 0 desde el límite, `(L − tarde) ÷ (L − M)` en medio; margen = el de la empresa (`max(0, margin_minutes)` de `readRows`); pesos de `mín(último día del periodo, hoy)`; límite, día por día. Total y puntos con un decimal; sin días que cuenten, `null`.
- Periodo: `from` incluido, `to` excluido (como todos los reportes), `from < to`, máximo 62 días; si no, 422 `invalid_period`.
- Comentarios del código en español sin tildes, como el resto del repositorio. Commits con la línea `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Pruebas desde `backend-v4`: iteración con `$env:KEEPER_TEST_ENGINE_ONLY='1'; powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090`; suite completa igual sin la variable. Contrato: `python backend-v4/tests/export-contract.py` desde la raíz del repositorio.

## Archivos

| Archivo | Qué hace |
|---|---|
| `backend-v4/migrations/0081_score_settings.sql` (nuevo) | Tabla `score_settings` |
| `backend-v4/src/ScoreSettings.php` (nuevo) | Ajustes con fecha: historia, vigentes un día, guardar |
| `backend-v4/config/score-settings.php` (nuevo) | Comando `show` / `set` del servidor |
| `backend-v4/src/PersonScore.php` (nuevo) | Periodo, cálculo puro y las dos rutas del puntaje |
| `backend-v4/src/PortalKeyGate.php` | `lookup()`: búsqueda por número de One |
| `backend-v4/src/Portal.php` | Rutas nuevas en `SESSION` y `ROUTES`; `session()` despacha la búsqueda |
| `backend-v4/src/PortalSubject.php` | Dos operaciones más para `person`; `withPeople()` |
| `backend-v4/src/AdminApi.php` | Despacho de `getPersonScore` y `listAreaScores` |
| `backend-v4/src/Application.php` | Las dos operaciones en `READ_ONLY` |
| `docs/architecture/openapi-v4.yaml` | Tres rutas, esquemas y la descripción de `To` |
| `backend-v4/tests/export-contract.py` | `score` en `admin_roots` |
| `backend-v4/config/contract.json` | Regenerado |
| `backend-v4/tests/portal-score.php` (nuevo) | Pruebas del puntaje |
| `backend-v4/tests/smoke.php` | `require` y llamada a `portalScoreTests` |
| `backend-v4/tests/portal-keys.php` | Las dos rutas en `portalKeyCalls` (prueba de fugas) |

---

### Task 1: Ajustes con fecha (migración 0081, `ScoreSettings`, comando)

**Files:**
- Create: `backend-v4/migrations/0081_score_settings.sql`
- Create: `backend-v4/src/ScoreSettings.php`
- Create: `backend-v4/config/score-settings.php`
- Create: `backend-v4/tests/portal-score.php`
- Modify: `backend-v4/tests/smoke.php` (require y llamadas)

**Interfaces:**
- Produces: `ScoreSettings::DEFAULTS` (array con `attendance_weight`, `productive_weight`, `punctuality_weight`, `late_limit_minutes`); `ScoreSettings::history(Database $db, string $tenant): array` (filas por `from_day` ascendente); `ScoreSettings::at(array $history, string $day): array` (mismas claves que `DEFAULTS`, enteros); `ScoreSettings::set(Database $db, string $tenant, string $from, int $attendance, int $productive, int $punctuality, int $limit): void` (422 `invalid_score_settings`).

- [ ] **Step 1: Escribir la prueba que falla**

Crear `backend-v4/tests/portal-score.php`:

```php
<?php
declare(strict_types=1);
use Keeper\{ApiError,Database,PersonScore,PortalKeys,ScoreSettings,Util};

/** Puntaje de la persona por la llave del Portal (docs/superpowers/specs/2026-11-30-puntaje-portal-design.md). */
function portalScoreTests(Database $db): void
{
    scoreSettingsTests($db);
}

/** Comando de ajustes: salida y codigo de salida. */
function scoreCli(array $args): array
{
    $proc = proc_open(array_merge([PHP_BINARY, dirname(__DIR__) . '/config/score-settings.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($proc), $out];
}

function scoreSettingsTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $t = secondTenant($db)['tenant_id'];
    check(ScoreSettings::at(ScoreSettings::history($db, $t), '2026-11-30') === ScoreSettings::DEFAULTS, 'without rows the score uses 30/50/20 and 60');
    ScoreSettings::set($db, $t, '2026-12-01', 40, 40, 20, 45);
    $h = ScoreSettings::history($db, $t);
    check(ScoreSettings::at($h, '2026-11-30') === ScoreSettings::DEFAULTS, 'a change does not reach the days before it');
    check(ScoreSettings::at($h, '2026-12-01') === ['attendance_weight' => 40, 'productive_weight' => 40, 'punctuality_weight' => 20, 'late_limit_minutes' => 45], 'and rules from its date');
    ScoreSettings::set($db, $t, '2026-12-01', 30, 50, 20, 50);
    check(count(ScoreSettings::history($db, $t)) === 1 && ScoreSettings::at(ScoreSettings::history($db, $t), '2026-12-05')['late_limit_minutes'] === 50, 'the same date is replaced, not duplicated');
    foreach ([[50, 50, 10, 60, '2026-12-02'], [30, 50, 20, 0, '2026-12-02'], [30, 50, 20, 60, '2026-13-40']] as [$a, $p, $q, $l, $from]) {
        try { ScoreSettings::set($db, $t, $from, $a, $p, $q, $l); check(false, 'invalid settings are refused'); }
        catch (ApiError $e) { check($e->detail === 'invalid_score_settings', "settings $a/$p/$q/$l from $from are refused"); }
    }
    $tid = Util::id($t);
    [$rc, $out] = scoreCli(['set', "--tenant=$tid", '--from=2026-12-10', '--attendance=20', '--productive=60', '--punctuality=20', '--limit=60']);
    check($rc === 0, 'the server command saves settings ' . $out);
    [$rc, $out] = scoreCli(['show', "--tenant=$tid"]);
    check($rc === 0 && str_contains($out, '2026-12-10'), 'and shows them ' . $out);
    [$rc] = scoreCli(['set', "--tenant=$tid", '--from=2026-12-11', '--attendance=20', '--productive=60', '--punctuality=30', '--limit=60']);
    check($rc === 1, 'a bad sum fails in the command too');
    echo 'PASS score settings (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En `backend-v4/tests/smoke.php`, después de `require __DIR__ . '/portal-keys.php';` agregar:

```php
require __DIR__ . '/portal-score.php';
```

y reemplazar (las dos apariciones, en la lista de `KEEPER_TEST_ENGINE_ONLY` y en la suite completa) `portalKeyTests($db);` por `portalKeyTests($db); portalScoreTests($db);`.

- [ ] **Step 2: Correr y ver que falla**

Run: `$env:KEEPER_TEST_ENGINE_ONLY='1'; powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090` (desde `backend-v4`)
Expected: FAIL con `Class "Keeper\ScoreSettings" not found`.

- [ ] **Step 3: Migración**

Crear `backend-v4/migrations/0081_score_settings.sql`:

```sql
-- Puntaje de la persona por la llave del Portal (decision de Koichi 2026-11-30): pesos y limite de la puntualidad, cada
-- cambio con la fecha desde la que rige. Sin filas: 30/50/20 y 60 (ScoreSettings::DEFAULTS). La tolerancia no esta aqui:
-- es el margen de la empresa (punctuality_margins), el mismo del reporte de presencia.
CREATE TABLE IF NOT EXISTS score_settings (
  tenant_id BINARY(16) NOT NULL,
  from_day DATE NOT NULL,
  attendance_weight TINYINT UNSIGNED NOT NULL,
  productive_weight TINYINT UNSIGNED NOT NULL,
  punctuality_weight TINYINT UNSIGNED NOT NULL,
  late_limit_minutes SMALLINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, from_day),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id),
  CONSTRAINT score_settings_weights CHECK (attendance_weight + productive_weight + punctuality_weight = 100),
  CONSTRAINT score_settings_limit CHECK (late_limit_minutes > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

- [ ] **Step 4: `ScoreSettings`**

Crear `backend-v4/src/ScoreSettings.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Pesos del puntaje y limite de la puntualidad (decision de Koichi 2026-11-30): cada cambio rige desde una fecha
 * (score_settings, 0081) y los dias anteriores conservan los suyos. Sin filas, los de por defecto. La tolerancia NO esta
 * aqui: es el margen de la empresa (punctuality_margins, ScheduleSettings), el mismo del reporte de presencia.
 */
final class ScoreSettings
{
    public const DEFAULTS = ['attendance_weight' => 30, 'productive_weight' => 50, 'punctuality_weight' => 20, 'late_limit_minutes' => 60];

    /** @return list<array> filas de la empresa, de la fecha mas vieja a la mas nueva */
    public static function history(Database $db, string $tenant): array
    {
        return $db->run('SELECT from_day,attendance_weight,productive_weight,punctuality_weight,late_limit_minutes FROM score_settings WHERE tenant_id=? ORDER BY from_day', [$tenant])->fetchAll();
    }

    /** Los vigentes el dia $day (AAAA-MM-DD): la ultima fila con from_day <= $day, o los de por defecto. */
    public static function at(array $history, string $day): array
    {
        $out = self::DEFAULTS;
        foreach ($history as $row) {
            if ($row['from_day'] > $day) { break; }
            foreach (array_keys(self::DEFAULTS) as $field) { $out[$field] = (int) $row[$field]; }
        }
        return $out;
    }

    /** Guarda los de una fecha (reemplaza los de esa misma fecha). Pesos de 0 o mas que suman 100; limite mayor que 0. */
    public static function set(Database $db, string $tenant, string $from, int $attendance, int $productive, int $punctuality, int $limit): void
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        if ($date === false || $date->format('Y-m-d') !== $from || min($attendance, $productive, $punctuality) < 0 || $attendance + $productive + $punctuality !== 100 || $limit < 1) {
            throw new ApiError(422, 'validation_failed', [], 'invalid_score_settings');
        }
        $db->transaction(function () use ($db, $tenant, $from, $attendance, $productive, $punctuality, $limit): void {
            $db->run('DELETE FROM score_settings WHERE tenant_id=? AND from_day=?', [$tenant, $from]);
            $db->run('INSERT INTO score_settings (tenant_id,from_day,attendance_weight,productive_weight,punctuality_weight,late_limit_minutes,created_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6))',
                [$tenant, $from, $attendance, $productive, $punctuality, $limit]);
        });
    }
}
```

- [ ] **Step 5: Comando del servidor**

Crear `backend-v4/config/score-settings.php`:

```php
<?php
declare(strict_types=1);
// Ajustes del puntaje del Portal (decision de Koichi 2026-11-30). Los cambia Koichi en el servidor como el usuario keeper:
//   php config/score-settings.php show --tenant=<uuid>
//   php config/score-settings.php set --tenant=<uuid> --from=AAAA-MM-DD --attendance=30 --productive=50 --punctuality=20 --limit=60
// Cada cambio rige desde --from; los dias anteriores conservan sus ajustes. La tolerancia es el margen de puntualidad de la empresa.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{ApiError,Database,ScoreSettings,Util,Validator};
$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (!preg_match('/^--(tenant|from|attendance|productive|punctuality|limit)=(.*)$/sD', $a, $m)) { fwrite(STDERR, "argumento desconocido: $a\n"); exit(2); }
    $args[$m[1]] = $m[2];
}
try {
    (new Validator())->check(['type' => 'string', 'format' => 'uuid'], $args['tenant'] ?? '');
    $tenant = Util::bin(strtolower($args['tenant'])); $db = new Database();
    switch ($argv[1] ?? '') {
        case 'show':
            echo Util::json(['defaults' => ScoreSettings::DEFAULTS, 'history' => ScoreSettings::history($db, $tenant)]) . "\n"; exit(0);
        case 'set':
            foreach (['from', 'attendance', 'productive', 'punctuality', 'limit'] as $k) {
                if (!isset($args[$k]) || ($k !== 'from' && !ctype_digit($args[$k]))) { fwrite(STDERR, "falta o no es un numero: --$k\n"); exit(2); }
            }
            ScoreSettings::set($db, $tenant, $args['from'], (int) $args['attendance'], (int) $args['productive'], (int) $args['punctuality'], (int) $args['limit']);
            echo "guardado desde {$args['from']}\n"; exit(0);
        default:
            fwrite(STDERR, "uso: show|set --tenant=<uuid> [--from=AAAA-MM-DD --attendance=N --productive=N --punctuality=N --limit=N]\n"); exit(2);
    }
} catch (ApiError $e) { fwrite(STDERR, 'score_settings_invalid: ' . ($e->detail ?? $e->errorCode) . "\n"); exit(1); }
catch (Throwable $e) { fwrite(STDERR, 'score_settings_failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n"); exit(1); }
```

- [ ] **Step 6: Correr y ver que pasa**

Run: el mismo comando del Step 2.
Expected: `PASS score settings (10 assertions)` y `SMOKE PASS`.

- [ ] **Step 7: Commit**

```bash
git add backend-v4/migrations/0081_score_settings.sql backend-v4/src/ScoreSettings.php backend-v4/config/score-settings.php backend-v4/tests/portal-score.php backend-v4/tests/smoke.php
git commit -m "Puntaje del Portal: ajustes con fecha (0081, ScoreSettings) y comando del servidor" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 2: Cálculo del puntaje (`PersonScore::compute`, puro)

**Files:**
- Create: `backend-v4/src/PersonScore.php`
- Modify: `backend-v4/tests/portal-score.php`

**Interfaces:**
- Consumes: `ScoreSettings::at(array $history, string $day): array`.
- Produces: `PersonScore::punctuality(int $lateSeconds, int $marginMinutes, int $limitMinutes): float`; `PersonScore::compute(array $rows, array $history, string $weightsDay): array` con claves `days` (`counted`, `attended`), `total`, `attendance` (`achieved`, `expected`, `points`, `max`), `productive` (`achieved_seconds`, `expected_seconds`, `points`, `max`), `punctuality` (`achieved`, `expected`, `points`, `max`), `settings` (`margin_minutes`, `limit_minutes`). Cada fila de `$rows` trae las claves de `ActivityReports::readRows`: `day`, `workday_seconds`, `measured`, `first_activity`, `late_seconds`, `margin_minutes`, `workday_productive_seconds`, `data_through`.

- [ ] **Step 1: Escribir la prueba que falla**

En `backend-v4/tests/portal-score.php`, cambiar `portalScoreTests` a:

```php
function portalScoreTests(Database $db): void
{
    scoreSettingsTests($db);
    scoreFormulaTests();
}
```

y agregar al final:

```php
/**
 * Formula con filas como las de ActivityReports::readRows. Semana del 14 al 18 de septiembre de 2026, horario de 9 h:
 * 14 con equipo, 5 min tarde; 15 con equipo, 35 min tarde; 16 solo puerta, a tiempo; 17 de vacaciones; 18 sin nada.
 */
function scoreFormulaTests(): void
{
    $before = $GLOBALS['checks'];
    check(PersonScore::punctuality(10 * 60, 15, 60) === 1.0, 'up to the margin the day is on time');
    check(abs(PersonScore::punctuality(35 * 60, 15, 60) - 25 / 45) < 1e-9, '35 minutes late with margin 15 is 0.556');
    check(PersonScore::punctuality(60 * 60, 15, 60) === 0.0 && PersonScore::punctuality(90 * 60, 15, 60) === 0.0, 'from the limit on it is 0');
    check(PersonScore::punctuality(16 * 60, 15, 15) === 0.0 && PersonScore::punctuality(15 * 60, 15, 15) === 1.0, 'a limit not above the margin is all or nothing');
    $day = fn (string $d, int $workday, bool $measured, ?int $late, int $j = 0, int $p = 0, int $margin = 15, bool $arrived = true): array => ['day' => $d,
        'workday_seconds' => $workday, 'measured' => $measured, 'first_activity' => $arrived ? "$d 13:00:00" : null, 'late_seconds' => $late,
        'margin_minutes' => $margin, 'workday_expected_seconds' => $j, 'workday_productive_seconds' => $p, 'data_through' => "$d 22:00:00"];
    $rows = [$day('2026-09-14', 32400, true, 300, 32400, 16200), $day('2026-09-15', 32400, true, 2100, 32400, 16200), $day('2026-09-16', 32400, false, 0),
        $day('2026-09-17', 0, false, null, 0, 0, 15, false), $day('2026-09-18', 32400, false, null, 0, 0, 15, false)];
    $s = PersonScore::compute($rows, [], '2026-09-18');
    check($s['days'] === ['counted' => 4, 'attended' => 3], 'a day off does not count; a day without computer and door is not attended');
    check($s['attendance'] === ['achieved' => 3, 'expected' => 4, 'points' => 22.5, 'max' => 30], 'attendance is proportional');
    check($s['productive'] === ['achieved_seconds' => 32400, 'expected_seconds' => 97200, 'points' => 16.7, 'max' => 50], 'days with computer and days not attended enter productive time; the door-only day stays out');
    check($s['punctuality']['expected'] === 3 && $s['punctuality']['points'] === 17.0, 'punctuality averages the attended days ' . json_encode($s['punctuality']));
    check($s['total'] === 56.2 && $s['settings'] === ['margin_minutes' => 15, 'limit_minutes' => 60], 'the total adds the three parts');
    // Caso del Portal: 1 dia de 20, al 100 % y a tiempo, sin puerta los otros 19: 24,0 y no 71,5. Faltar todo: 0, no vacio.
    $absent = fn (int $from, int $n): array => array_map(fn (int $i): array => $day(sprintf('2026-10-%02d', $i), 32400, false, null, 0, 0, 15, false), range($from, $from + $n - 1));
    check(PersonScore::compute(array_merge([$day('2026-10-01', 32400, true, 0, 32400, 32400)], $absent(2, 19)), [], '2026-10-20')['total'] === 24.0, 'coming 1 day of 20 lowers attendance and productive time');
    $s = PersonScore::compute($absent(1, 20), [], '2026-10-20');
    check($s['total'] === 0.0 && $s['productive']['points'] === 0.0, 'missing every day gives 0, not empty');
    // Ajustes con fecha: pesos del ultimo dia del periodo; el limite, dia por dia.
    $h = [['from_day' => '2026-09-15', 'attendance_weight' => 50, 'productive_weight' => 30, 'punctuality_weight' => 20, 'late_limit_minutes' => 35]];
    $s = PersonScore::compute($rows, $h, '2026-09-18');
    check($s['attendance']['points'] === 37.5 && $s['productive']['points'] === 10.0 && $s['punctuality']['points'] === 13.3 && $s['total'] === 60.8, 'weights of the last day, limit per day ' . json_encode($s));
    $s = PersonScore::compute([$rows[0]], $h, '2026-09-14');
    check($s['total'] === 75.0 && $s['attendance']['max'] === 30, 'a period before the change keeps the old weights');
    // Sin dias que cuenten: vacio, no 0. Solo dias con puerta: productivo vacio y el total suma asistencia y puntualidad.
    $s = PersonScore::compute([$rows[3]], [], '2026-09-17');
    check($s['total'] === null && $s['attendance']['points'] === null && $s['days']['counted'] === 0, 'no counted day gives an empty score');
    $s = PersonScore::compute([$rows[2]], [], '2026-09-16');
    check($s['productive']['points'] === null && $s['productive']['expected_seconds'] === 0 && $s['attendance']['points'] === 30.0 && $s['punctuality']['points'] === 20.0 && $s['total'] === 50.0, 'door-only days: productive time empty, total is attendance plus punctuality');
    // Con datos del equipo y sin hora de llegada: asistido, fuera de la puntualidad. Margen -1 (antes de la primera fila) es 0.
    $s = PersonScore::compute([$day('2026-09-14', 32400, true, null, 32400, 0, 15, false)], [], '2026-09-14');
    check($s['days']['attended'] === 1 && $s['punctuality']['expected'] === 0 && $s['punctuality']['points'] === 0.0, 'attended without arrival time stays out of punctuality');
    check(PersonScore::compute([$day('2026-09-14', 32400, true, 60, 32400, 0, -1)], [], '2026-09-14')['punctuality']['points'] === 19.7, 'before the first company margin the tolerance is 0, as in the reports');
    echo 'PASS score formula (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

- [ ] **Step 2: Correr y ver que falla**

Run: el comando de iteración.
Expected: FAIL con `Class "Keeper\PersonScore" not found`.

- [ ] **Step 3: `PersonScore` con el cálculo**

Crear `backend-v4/src/PersonScore.php`:

```php
<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Puntaje de 0 a 100 de una persona por la llave del Portal (pedido del Portal y decisiones de Koichi 2026-11-30,
 * docs/superpowers/specs/2026-11-30-puntaje-portal-design.md). Se calcula en cada pedido sobre las filas de los reportes
 * (ActivityReports::readRows): la misma jornada, la misma llegada (equipo o puerta) y el mismo margen de puntualidad que
 * el reporte de presencia. Nada de ventanas, apps ni horas sueltas de llegada o salida sale de aqui.
 */
final class PersonScore
{
    public const MAX_DAYS = 62;

    public function __construct(private Database $db, private array $c) {}

    /** Valor de puntualidad de un dia, de 0 a 1: completo hasta el margen, 0 desde el limite, en linea recta en medio. */
    public static function punctuality(int $lateSeconds, int $marginMinutes, int $limitMinutes): float
    {
        $late = $lateSeconds / 60;
        if ($late <= $marginMinutes) { return 1.0; }
        if ($late >= $limitMinutes || $limitMinutes <= $marginMinutes) { return 0.0; }
        return ($limitMinutes - $late) / ($limitMinutes - $marginMinutes);
    }

    /**
     * Puntaje de un periodo con las filas de readRows de UNA persona (una por dia).
     * @param list<array> $history ScoreSettings::history; $weightsDay dia de los pesos (el ultimo del periodo o hoy)
     */
    public static function compute(array $rows, array $history, string $weightsDay): array
    {
        $w = ScoreSettings::at($history, $weightsDay);
        $counted = 0; $attended = 0; $j = 0; $p = 0; $timed = 0; $punctual = 0.0;
        foreach ($rows as $r) {
            // Festivo, ausencia de jornada completa, dia sin franja o futuro: jornada 0, el dia no cuenta.
            if ((int) $r['workday_seconds'] <= 0) { continue; }
            $counted++;
            // Solo puerta: asistio con el equipo apagado (la llegada de los reportes ya incluye la puerta).
            $doorOnly = !$r['measured'] && $r['first_activity'] !== null;
            // Tiempo productivo (decision de Koichi 2026-11-30): con datos del equipo, su jornada y su tiempo productivo; sin equipo
            // ni puerta (no asistio), su jornada con 0 (P de un dia sin datos es 0, ProductivityFormula::day); solo puerta, fuera.
            // Por eso no coincide con el % del panel, que deja fuera todos los dias sin datos (decision 2026-11-24).
            if (!$doorOnly) { $j += (int) $r['workday_seconds']; $p += (int) $r['workday_productive_seconds']; }
            if (!$r['measured'] && !$doorOnly) { continue; }
            $attended++;
            // Sin hora de llegada no hay puntualidad que medir: asistio, pero no entra en el promedio.
            if ($r['late_seconds'] === null) { continue; }
            $timed++;
            $punctual += self::punctuality((int) $r['late_seconds'], max(0, (int) $r['margin_minutes']), ScoreSettings::at($history, (string) $r['day'])['late_limit_minutes']);
        }
        // Sin jornada esperada (todos los dias que cuentan fueron solo con puerta): tiempo productivo vacio, no 0; el total
        // suma asistencia y puntualidad (decision de Koichi 2026-11-30).
        $raw = $counted === 0 ? [null, null, null] : [$w['attendance_weight'] * $attended / $counted,
            $j > 0 ? $w['productive_weight'] * min(1, $p / $j) : null, $w['punctuality_weight'] * ($timed > 0 ? $punctual / $timed : 0)];
        $points = array_map(static fn (int|float|null $x): ?float => $x === null ? null : round($x, 1), $raw);
        $last = $rows === [] ? null : $rows[array_key_last($rows)];
        return ['days' => ['counted' => $counted, 'attended' => $attended],
            'total' => $counted === 0 ? null : round(array_sum(array_filter($raw, static fn (int|float|null $x): bool => $x !== null)), 1),
            'attendance' => ['achieved' => $attended, 'expected' => $counted, 'points' => $points[0], 'max' => $w['attendance_weight']],
            'productive' => ['achieved_seconds' => $p, 'expected_seconds' => $j, 'points' => $points[1], 'max' => $w['productive_weight']],
            'punctuality' => ['achieved' => round($punctual, 2), 'expected' => $timed, 'points' => $points[2], 'max' => $w['punctuality_weight']],
            'settings' => ['margin_minutes' => $last === null ? null : max(0, (int) $last['margin_minutes']), 'limit_minutes' => $w['late_limit_minutes']]];
    }
}
```

- [ ] **Step 4: Correr y ver que pasa**

Run: el comando de iteración.
Expected: `PASS score formula (17 assertions)` y `SMOKE PASS`.

- [ ] **Step 5: Commit**

```bash
git add backend-v4/src/PersonScore.php backend-v4/tests/portal-score.php
git commit -m "Puntaje del Portal: calculo de asistencia, tiempo productivo y puntualidad" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 3: Búsqueda por número de One (`GET /portal/v1/people/by-one`)

**Files:**
- Modify: `docs/architecture/openapi-v4.yaml` (ruta y esquema)
- Modify: `backend-v4/src/Portal.php` (`SESSION` y `session()`)
- Modify: `backend-v4/src/PortalKeyGate.php` (`lookup()`)
- Regenerate: `backend-v4/config/contract.json`
- Modify: `backend-v4/tests/portal-score.php`

**Interfaces:**
- Consumes: `PortalKeys::authenticate`, `PortalKeyGate::account`, `PortalRequestLog::insert`, `ApiError::$afterRollback` (lo corre `Application::afterRollback` en su propia transacción).
- Produces: `PortalKeyGate::lookup(Request $r): array`; operación `lookupPortalPerson`; esquema `PortalPersonLookup` (`id`, `area` objeto o null, `active`).

- [ ] **Step 1: Escribir la prueba que falla**

En `backend-v4/tests/portal-score.php`, agregar `portalPersonLookupTests($db);` al final de `portalScoreTests` y esta función al final del archivo:

```php
/** Busqueda por numero de One: sin quien pide, solo id de Keeper, area y si esta activa. */
function portalPersonLookupTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Busqueda por One');
    $src = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext) VALUES (?,?,'One prueba','rest','')", [$t, $src]);
    $db->run("INSERT INTO data_domain_owners (tenant_id,domain,source_id) VALUES (?,'personas',?)", [$t, $src]);
    foreach (['juan' => 'emp-101', 'bl1' => 'emp-102', 'zafra' => 'emp-103'] as $k => $one) {
        $db->run("INSERT INTO entity_links (tenant_id,entity_type,entity_id,source_id,external_id,link_method) VALUES (?,'user',?,?,?,'manual')", [$t, $o[$k]['id'], $src, $one]);
    }
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, $o['bl1']['id']]);
    $noArea = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name,placeholder) VALUES (?,?,'area','Sin área',TRUE)", [$t, $noArea]);
    $db->run('UPDATE users SET area_id=? WHERE tenant_id=? AND id=?', [$noArea, $t, $o['zafra']['id']]);
    $find = fn (string $one, ?string $subject = null): array => portalKeyRequest($key, 'GET', '/people/by-one?one_id=' . $one, null, $subject);
    [$s, $j] = $find('emp-101');
    check($s === 200 && $j === ['id' => Util::id($o['juan']['id']), 'area' => ['id' => Util::id($o['agentes']), 'name' => 'Agentes de servicio'], 'active' => true], 'a One number gives the Keeper id, area and active ' . json_encode($j));
    check($find('emp-102')[1]['active'] === false, 'an inactive person is found and marked inactive');
    check($find('emp-103')[1]['area'] === null, 'a person in "Sin área" has no area');
    check($find('emp-999')[0] === 404, 'an unknown number is 404');
    check($find('juan')[0] === 422, 'a number that is not emp-N is 422');
    check(($find('emp-101', 'person=' . Util::id($o['juan']['id']))[1]['detail'] ?? null) === 'subject_not_allowed', 'the lookup goes without a name');
    $rows = $db->run("SELECT http_status,target_user_id,subject_kind,outcome FROM portal_requests WHERE tenant_id=? AND key_id=? AND operation='lookupPortalPerson' ORDER BY at", [$t, Util::bin($key['id'])])->fetchAll();
    check(count($rows) === 4 && $rows[0]['target_user_id'] === $o['juan']['id'] && $rows[0]['subject_kind'] === null
        && (int) $rows[3]['http_status'] === 404 && $rows[3]['outcome'] === 'denied' && $rows[3]['target_user_id'] === null, 'found and not found are logged ' . json_encode(array_column($rows, 'http_status')));
    echo 'PASS portal person lookup (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

- [ ] **Step 2: Correr y ver que falla**

Run: el comando de iteración.
Expected: FAIL en `a One number gives the Keeper id...` (la ruta da 404 porque no existe en el contrato).

- [ ] **Step 3: Contrato**

En `docs/architecture/openapi-v4.yaml`, justo antes de la línea `  /portal/v1/password:`, insertar:

```yaml
  /portal/v1/people/by-one:
    get:
      tags:
      - auth
      operationId: lookupPortalPerson
      summary: Persona por su número de One
      description: Solo con la llave del Portal (portalKey), sin Keeper-On-Behalf (pedido del Portal 2026-11-30). Id de Keeper, área y si está activa, por el número de One (emp-N) de la fuente dueña de las personas. También para el personal de AZC sin firma.
      security:
      - portalKey: []
      x-tenant-boundary: Tenant de la llave.
      x-resources:
      - PortalPersonLookup
      responses:
        '200':
          description: Persona
          content:
            application/json:
              schema:
                $ref: '#/components/schemas/PortalPersonLookup'
        '401':
          $ref: '#/components/responses/Unauthorized'
        '404':
          $ref: '#/components/responses/NotFound'
        '422':
          $ref: '#/components/responses/Unprocessable'
        '429':
          $ref: '#/components/responses/RateLimited'
        '500':
          $ref: '#/components/responses/InternalError'
      parameters:
      - name: one_id
        in: query
        required: true
        schema:
          type: string
          pattern: ^emp-[0-9]+$
      x-permission: sesion
      x-max-body-bytes: 0
```

Y justo antes de la línea `    PortalKeyMe:` (esquemas), insertar:

```yaml
    PortalPersonLookup:
      type: object
      additionalProperties: false
      description: Persona por su número de One (GET /portal/v1/people/by-one, 2026-11-30). area es null si está en "Sin área".
      required: [id, area, active]
      properties:
        id:
          type: string
          format: uuid
        area:
          oneOf:
          - type: 'null'
          - type: object
            additionalProperties: false
            required: [id, name]
            properties:
              id:
                type: string
                format: uuid
              name:
                type: string
                maxLength: 160
        active:
          type: boolean
```

Regenerar el contrato desde la raíz del repositorio: `python backend-v4/tests/export-contract.py`.

- [ ] **Step 4: Ruta en el Portal**

En `backend-v4/src/Portal.php`, reemplazar:

```php
    public const SESSION = ['POST /portal/v1/login', 'POST /portal/v1/refresh', 'POST /portal/v1/logout', 'POST /portal/v1/password', 'GET /portal/v1/firms'];
```

por:

```php
    public const SESSION = ['POST /portal/v1/login', 'POST /portal/v1/refresh', 'POST /portal/v1/logout', 'POST /portal/v1/password', 'GET /portal/v1/firms', 'GET /portal/v1/people/by-one'];
```

y en `session()`, después de la línea `            self::PREFIX . '/firms' => (new PortalKeyGate($this->db, $this->limiter))->firms($r),` agregar:

```php
            self::PREFIX . '/people/by-one' => (new PortalKeyGate($this->db, $this->limiter))->lookup($r),
```

- [ ] **Step 5: `PortalKeyGate::lookup`**

En `backend-v4/src/PortalKeyGate.php`, antes de la `}` final de la clase, agregar:

```php
    /**
     * GET /portal/v1/people/by-one (pedido del Portal 2026-11-30): id de Keeper, area y si esta activa, por el numero de One
     * (entity_links de la fuente duena de 'personas'). Sin nombre de quien pide, como /firms. Encontrada o no, queda en el
     * registro; el 404 se escribe despues del rollback de la peticion (Application::afterRollback).
     */
    public function lookup(Request $r): array
    {
        try { $key = (new PortalKeys($this->db))->authenticate($r); }
        catch (ApiError $e) { error_log('keeper portal_key_rejected reason=' . (PortalSignature::$lastReason ?? $e->errorCode)); throw $e; }
        $this->account($r);
        if ($r->header(PortalSignature::SUBJECT) !== '') { throw new ApiError(422, 'validation_failed', [], 'subject_not_allowed'); }
        $this->limiter->take([['portal-key', bin2hex($key['tenant_id'] . $key['id']), Config::number('PORTAL_KEY_RATE', 120), Config::number('PORTAL_KEY_BURST', 30)]]);
        $row = $this->db->one("SELECT u.id,u.status,a.id area_id,a.name area_name,a.placeholder FROM entity_links l
            JOIN data_domain_owners o ON o.tenant_id=l.tenant_id AND o.domain='personas' AND o.source_id=l.source_id
            JOIN users u ON u.tenant_id=l.tenant_id AND u.id=l.entity_id
            JOIN org_units a ON a.tenant_id=u.tenant_id AND a.id=u.area_id
            WHERE l.tenant_id=? AND l.entity_type='user' AND l.external_id=?", [$key['tenant_id'], $_GET['one_id']]);
        if (!$row) {
            $e = new ApiError(404, 'resource_not_found');
            $e->afterRollback = fn () => PortalRequestLog::insert($this->db, $key, null, $r, null, 404, $e);
            throw $e;
        }
        PortalRequestLog::insert($this->db, $key, null, $r, $row['id'], 200, null);
        return AdminApi::response(['id' => Util::id($row['id']), 'area' => $row['placeholder'] ? null : ['id' => Util::id($row['area_id']), 'name' => $row['area_name']],
            'active' => $row['status'] === 'active'], 200, ['Cache-Control' => 'no-store']);
    }
```

- [ ] **Step 6: Correr y ver que pasa**

Run: el comando de iteración.
Expected: `PASS portal person lookup (7 assertions)` y `SMOKE PASS`.

- [ ] **Step 7: Commit**

```bash
git add docs/architecture/openapi-v4.yaml backend-v4/config/contract.json backend-v4/src/Portal.php backend-v4/src/PortalKeyGate.php backend-v4/tests/portal-score.php
git commit -m "Llave del Portal: busqueda de la persona por su numero de One" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4: Puntaje de la persona (`GET /score`)

**Files:**
- Modify: `docs/architecture/openapi-v4.yaml` (ruta `/score`, esquemas `PersonScore`, `ScorePoints`, `ScorePeriod`, descripción de `To`)
- Modify: `backend-v4/tests/export-contract.py` (`score` en `admin_roots`)
- Regenerate: `backend-v4/config/contract.json`
- Modify: `backend-v4/src/Portal.php` (`ROUTES`)
- Modify: `backend-v4/src/PortalSubject.php` (operación de `person`)
- Modify: `backend-v4/src/AdminApi.php` (despacho)
- Modify: `backend-v4/src/Application.php` (`READ_ONLY`)
- Modify: `backend-v4/src/PersonScore.php` (`mine`, `period`, `rows`, `weightsDay`, `subject`, `dataThrough`)
- Modify: `backend-v4/tests/portal-score.php`

**Interfaces:**
- Consumes: `PersonScore::compute`, `ScoreSettings::history`, `ActivityReports::readRows(string $from, string $to, array $filters): array`, `AdminAccess::__construct(Database, array $c, string $permission, ?string $operation = null)`.
- Produces: `PersonScore::mine(): array`; `PersonScore::period(): array` (`[$from, $to]`); operación `getPersonScore`; función de prueba `scoreFixture(Database $db, array $o, string $who): void`.

- [ ] **Step 1: Escribir la prueba que falla**

En `backend-v4/tests/portal-score.php`, agregar `portalScoreRouteTests($db);` al final de `portalScoreTests` y al final del archivo:

```php
/**
 * Semana del 14 al 18 de septiembre de 2026 de una persona de accessOrg (horario 8:00-17:00 de Bogota, todos los dias):
 * 14 y 15 con datos del equipo, llegada a las 8:05 y a las 8:35, 4,5 h productivas cada dia; 16 solo con puerta a las
 * 8:00; 17 de vacaciones todo el dia; 18 sin nada.
 */
function scoreFixture(Database $db, array $o, string $who): void
{
    $t = $o['tenant']; $u = $o[$who]['id'];
    $a = $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=? ORDER BY starts_at DESC LIMIT 1', [$t, $u])['id'];
    foreach (['2026-09-14' => '13:05:00', '2026-09-15' => '13:35:00'] as $day => $first) {
        $db->run("INSERT INTO day_summary (tenant_id,day,user_id,user_assignment_id,active_seconds,idle_seconds,productive_seconds,expected_seconds,coverage_percent,productivity_percent,calculation_version,timezone,calculated_at,data_through,first_activity)
            VALUES (?,?,?,?,28800,600,16200,32400,90,50,'score-test','America/Bogota',?,?,?)", [$t, $day, $u, $a, "$day 23:00:00", "$day 23:00:00", "$day $first"]);
    }
    $door = Util::bin(Util::uuid());
    $db->run("INSERT INTO doors (tenant_id,id,site_id,name,source_ref) VALUES (?,?,?,'Puerta puntaje',?)", [$t, $door, $o[$who]['site_id'], 'score-' . bin2hex($u)]);
    $cid = Util::bin(Util::uuid());
    $db->run("INSERT INTO check_ins (tenant_id,id,event_id,source_identity,user_id,door_id,site_id,source,direction,occurred_at,body_hash) VALUES (?,?,?,'test:score',?,?,?,'door','in','2026-09-16 13:00:00',?)",
        [$t, $cid, $cid, $u, $door, $o[$who]['site_id'], random_bytes(32)]);
    $db->run("INSERT INTO absences (tenant_id,id,user_id,kind,starts_at,ends_at) VALUES (?,?,?,'vacaciones','2026-09-17 05:00:00','2026-09-18 05:00:00')", [$t, Util::bin(Util::uuid()), $u]);
}

/** GET /score con la llave a nombre de la persona. */
function portalScoreRouteTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Puntaje');
    scoreFixture($db, $o, 'juan');
    $me = 'person=' . Util::id($o['juan']['id']);
    $week = '/score?from=2026-09-14&to=2026-09-19';
    [$s, $j] = portalKeyRequest($key, 'GET', $week, null, $me);
    check($s === 200 && $j['total'] === 56.2 && $j['days'] === ['counted' => 4, 'attended' => 3], 'the person gets her score ' . json_encode($j));
    check(array_keys($j) === ['period', 'days', 'total', 'attendance', 'productive', 'punctuality', 'settings', 'data_through'], 'only the score: no windows, apps or arrival times');
    check($j['period'] === ['from' => '2026-09-14', 'to' => '2026-09-19'] && $j['settings'] === ['margin_minutes' => 15, 'limit_minutes' => 60], 'the tolerance is the company margin');
    // El margen de la empresa manda: con 40 minutos, llegar 35 tarde ya no resta.
    $db->run("INSERT INTO punctuality_margins (tenant_id,from_day,minutes) VALUES (?,'2026-09-01',40)", [$t]);
    check(portalKeyRequest($key, 'GET', $week, null, $me)[1]['punctuality']['points'] === 20.0, 'a wider company margin changes the score too');
    $db->run('DELETE FROM punctuality_margins WHERE tenant_id=?', [$t]);
    // Periodo: to excluido, hasta 62 dias; los dias futuros no cuentan.
    check((portalKeyRequest($key, 'GET', '/score?from=2026-09-14&to=2026-11-16', null, $me)[1]['detail'] ?? null) === 'invalid_period', '63 days is too long');
    check(portalKeyRequest($key, 'GET', '/score?from=2026-09-14&to=2026-11-15', null, $me)[0] === 200, '62 days is allowed');
    check((portalKeyRequest($key, 'GET', '/score?from=2026-09-14&to=2026-09-14', null, $me)[1]['detail'] ?? null) === 'invalid_period', 'an empty period is refused');
    $zone = new DateTimeZone($db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$t])['timezone']);
    $tomorrow = (new DateTimeImmutable('tomorrow', $zone))->format('Y-m-d'); $later = (new DateTimeImmutable($tomorrow))->modify('+5 days')->format('Y-m-d');
    $future = portalKeyRequest($key, 'GET', "/score?from=$tomorrow&to=$later", null, $me)[1];
    check($future['total'] === null && $future['days']['counted'] === 0, 'future days do not count');
    // Solo la persona: ni firma ni jefe; el panel no tiene esta ruta.
    check((portalKeyRequest($key, 'GET', $week, null, 'firm=' . Util::id($o['base']['firm_id']))[1]['detail'] ?? null) === 'subject_route', 'a firm does not ask for a score');
    check((portalKeyRequest($key, 'GET', $week, null, 'boss=' . Util::id($o['coord2']['id']))[1]['detail'] ?? null) === 'subject_route', 'nor a boss');
    $platform = adminFixture($db, [], [], true); $platform['tenant'] = $t;
    check(adminRequest($platform, 'GET', $week)[0] === 404, 'the panel has no score');
    $log = $db->run("SELECT subject_kind,outcome FROM portal_requests WHERE tenant_id=? AND key_id=? AND operation='getPersonScore'", [$t, Util::bin($key['id'])])->fetchAll();
    check(count(array_filter($log, static fn ($x) => $x['subject_kind'] === 'person' && $x['outcome'] === 'delivered')) === 4, 'each score request is logged');
    echo 'PASS portal score route (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

- [ ] **Step 2: Correr y ver que falla**

Run: el comando de iteración.
Expected: FAIL en `the person gets her score` (404: la ruta no existe).

- [ ] **Step 3: Contrato**

En `docs/architecture/openapi-v4.yaml`:

1. En el parámetro `To` (sección `parameters`), reemplazar `      description: Exclusivo. Máximo 31 días detalle/dashboard, 366 en productivity.` por `      description: Exclusivo. Máximo 31 días detalle/dashboard, 62 en puntaje, 366 en productivity.`
2. Justo antes de la línea `  /reports/productivity:`, insertar:

```yaml
  /score:
    get:
      tags:
      - admin
      operationId: getPersonScore
      summary: Puntaje de 0 a 100 de la persona que pide
      description: Solo con la llave del Portal a nombre de una persona (person=), pedido del Portal 2026-11-30. Asistencia, tiempo productivo y puntualidad del periodo (from incluido, to excluido, hasta 62 días). Sin ventanas, apps ni horas de llegada.
      security:
      - portalKey: []
      x-tenant-boundary: Tenant de la llave; solo la persona que pide.
      x-resources:
      - PersonScore
      responses:
        '200':
          description: Puntaje
          content:
            application/json:
              schema:
                $ref: '#/components/schemas/PersonScore'
        '401':
          $ref: '#/components/responses/Unauthorized'
        '403':
          $ref: '#/components/responses/Forbidden'
        '404':
          $ref: '#/components/responses/NotFound'
        '422':
          $ref: '#/components/responses/Unprocessable'
        '429':
          $ref: '#/components/responses/RateLimited'
        '500':
          $ref: '#/components/responses/InternalError'
      parameters:
      - $ref: '#/components/parameters/From'
      - $ref: '#/components/parameters/To'
      x-permission: reportes.ver
      x-max-body-bytes: 0
```

3. Justo antes de la línea `    PortalKeyMe:`, insertar:

```yaml
    ScorePoints:
      oneOf:
      - type: number
        minimum: 0
        maximum: 100
      - type: 'null'
    ScorePeriod:
      type: object
      additionalProperties: false
      required: [from, to]
      properties:
        from:
          type: string
          format: date
        to:
          type: string
          format: date
    PersonScore:
      type: object
      additionalProperties: false
      description: Puntaje de 0 a 100 de la persona que pide (GET /score con la llave, 2026-11-30). Sin ventanas, apps ni horas de llegada.
      required: [period, days, total, attendance, productive, punctuality, settings, data_through]
      properties:
        period:
          $ref: '#/components/schemas/ScorePeriod'
        days:
          type: object
          additionalProperties: false
          required: [counted, attended]
          properties:
            counted:
              type: integer
              minimum: 0
            attended:
              type: integer
              minimum: 0
        total:
          $ref: '#/components/schemas/ScorePoints'
        attendance:
          type: object
          additionalProperties: false
          required: [achieved, expected, points, max]
          properties:
            achieved:
              type: integer
              minimum: 0
            expected:
              type: integer
              minimum: 0
            points:
              $ref: '#/components/schemas/ScorePoints'
            max:
              type: integer
              minimum: 0
              maximum: 100
        productive:
          type: object
          additionalProperties: false
          required: [achieved_seconds, expected_seconds, points, max]
          properties:
            achieved_seconds:
              type: integer
              minimum: 0
            expected_seconds:
              type: integer
              minimum: 0
            points:
              $ref: '#/components/schemas/ScorePoints'
            max:
              type: integer
              minimum: 0
              maximum: 100
        punctuality:
          type: object
          additionalProperties: false
          required: [achieved, expected, points, max]
          properties:
            achieved:
              type: number
              minimum: 0
            expected:
              type: integer
              minimum: 0
            points:
              $ref: '#/components/schemas/ScorePoints'
            max:
              type: integer
              minimum: 0
              maximum: 100
        settings:
          type: object
          additionalProperties: false
          required: [margin_minutes, limit_minutes]
          properties:
            margin_minutes:
              oneOf:
              - type: integer
                minimum: 0
              - type: 'null'
            limit_minutes:
              type: integer
              minimum: 1
        data_through:
          oneOf:
          - type: string
            format: date-time
          - type: 'null'
```

4. En `backend-v4/tests/export-contract.py`, en la línea `admin_roots = {...}`, reemplazar `"integrations", "screenshots"}` por `"integrations", "screenshots", "score"}`.
5. Regenerar: `python backend-v4/tests/export-contract.py`.

- [ ] **Step 4: Permisos y despacho**

1. `backend-v4/src/Portal.php`: reemplazar `'GET /reports/people', 'GET /reports/presence', 'GET /reports/productivity', 'GET /reports/apps',` por `'GET /reports/people', 'GET /reports/presence', 'GET /reports/productivity', 'GET /reports/apps', 'GET /score', 'GET /score/area',`.
2. `backend-v4/src/PortalSubject.php`: reemplazar `'listTenantDevices', 'getDevice', 'getDeviceSecurity', 'listSchedules', 'getDoorDaily', 'listDoorPasses', 'getMe', 'listOrganization'],` (la lista de `person`) por `'listTenantDevices', 'getDevice', 'getDeviceSecurity', 'listSchedules', 'getDoorDaily', 'listDoorPasses', 'getMe', 'listOrganization', 'getPersonScore', 'listAreaScores'],`. Y encima del comentario de esa lista agregar la línea `        // Persona: su puntaje y la tabla de su area (pedido del Portal 2026-11-30); sin ventanas, apps ni horas.`
3. `backend-v4/src/AdminApi.php`: reemplazar `'getUserEffectivePlan'=>$this->userEffectivePlan($id), 'listUserEffectivePlans'=>$this->userEffectivePlans(),` por `'getUserEffectivePlan'=>$this->userEffectivePlan($id), 'listUserEffectivePlans'=>$this->userEffectivePlans(), 'getPersonScore'=>(new PersonScore($this->db,$this->c))->mine(), 'listAreaScores'=>(new PersonScore($this->db,$this->c))->area(),`.
4. `backend-v4/src/Application.php`: reemplazar `private const READ_ONLY = ['listUserScreenshots',` por `private const READ_ONLY = ['getPersonScore','listAreaScores','listUserScreenshots',`.

- [ ] **Step 5: `PersonScore::mine` y sus piezas**

En `backend-v4/src/PersonScore.php`, después del constructor, agregar:

```php
    /** GET /score: el puntaje de la persona que pide. */
    public function mine(): array
    {
        $s = $this->subject(); [$from, $to] = self::period();
        $rows = $this->rows($from, $to, [$s->id], $s);
        return AdminApi::response(['period' => ['from' => $from, 'to' => $to]]
            + self::compute($rows, ScoreSettings::history($this->db, $this->c['tenant_id']), $this->weightsDay($to))
            + ['data_through' => self::dataThrough($rows)]);
    }

    /** from incluido y to excluido (como todos los reportes), de 1 a 62 dias. El contrato ya valido que son fechas. */
    public static function period(): array
    {
        $from = $_GET['from']; $to = $_GET['to'];
        if ($from >= $to || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > self::MAX_DAYS) {
            throw new ApiError(422, 'validation_failed', [], 'invalid_period');
        }
        return [$from, $to];
    }

    /** Persona que pide: solo con la llave a nombre de una persona; el panel y la sesion del Portal no tienen estas rutas. */
    private function subject(): PortalSubject
    {
        $s = $this->c['portal_subject'] ?? null;
        if (!$s instanceof PortalSubject || $s->kind !== 'person') { throw new ApiError(404, 'resource_not_found'); }
        return $s;
    }

    /** Filas de los reportes de $people, leidas con el alcance de $subject. */
    private function rows(string $from, string $to, array $people, PortalSubject $subject): array
    {
        if ($people === []) { return []; }
        $c = ['portal_subject' => $subject] + $this->c;
        return (new ActivityReports($this->db, $c, new AdminAccess($this->db, $c, 'reportes.ver')))->readRows($from, $to, ['user_ids' => $people]);
    }

    /** Dia de los pesos: el ultimo del periodo, o hoy si el periodo sigue abierto. */
    private function weightsDay(string $to): string
    {
        $last = (new \DateTimeImmutable($to))->modify('-1 day')->format('Y-m-d');
        return min($last, (new \DateTimeImmutable('now', new \DateTimeZone($this->c['timezone'])))->format('Y-m-d'));
    }

    /** Hasta donde llegan los datos (el mas reciente de las filas). */
    private static function dataThrough(array $rows): ?string
    {
        $max = null;
        foreach ($rows as $r) { if ($r['data_through'] !== null && ($max === null || $r['data_through'] > $max)) { $max = $r['data_through']; } }
        return $max === null ? null : Util::time($max);
    }
```

- [ ] **Step 6: Correr y ver que pasa**

Run: el comando de iteración.
Expected: `PASS portal score route (12 assertions)`, `PASS portal key subject`, `PASS portal key leaks` y `SMOKE PASS`. Si falla `permissions of person match its routes`, revisar que `x-permission` de `/score` sea `reportes.ver` (ya está en `PortalSubject::PERMISSIONS['person']`).

- [ ] **Step 7: Commit**

```bash
git add docs/architecture/openapi-v4.yaml backend-v4/tests/export-contract.py backend-v4/config/contract.json backend-v4/src/Portal.php backend-v4/src/PortalSubject.php backend-v4/src/AdminApi.php backend-v4/src/Application.php backend-v4/src/PersonScore.php backend-v4/tests/portal-score.php
git commit -m "Llave del Portal: puntaje de 0 a 100 de la persona (GET /score)" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 4b: Total escalado sin tiempo productivo (`scaled`)

Cambio de Koichi del 30 de noviembre, después de las tareas 2 y 4: si solo el tiempo productivo va vacío, el total ya no suma asistencia y puntualidad con tope 50; se escala a 100 con los pesos vigentes y se marca.

**Files:**
- Modify: `backend-v4/src/PersonScore.php` (`compute`)
- Modify: `backend-v4/tests/portal-score.php` (`scoreFormulaTests`, `portalScoreRouteTests`)
- Modify: `docs/architecture/openapi-v4.yaml` (esquema `PersonScore`)
- Regenerate: `backend-v4/config/contract.json`

**Interfaces:**
- Produces: `PersonScore::compute` devuelve además la clave `scaled` (bool), justo después de `total`. La usa la Task 5 en cada fila del área.

- [ ] **Step 1: Escribir la prueba que falla**

En `scoreFormulaTests`, reemplazar el bloque que empieza con `$s = PersonScore::compute([$rows[2]], [], '2026-09-16');` (la comprobación `door-only days: productive time empty, total is attendance plus punctuality`) por:

```php
    $s = PersonScore::compute([$rows[2]], [], '2026-09-16');
    check($s['productive']['points'] === null && $s['productive']['expected_seconds'] === 0 && $s['attendance']['points'] === 30.0 && $s['punctuality']['points'] === 20.0
        && $s['total'] === 100.0 && $s['scaled'] === true, 'door-only days on time: total scaled to 100 without productive time');
    // Tarde la mitad de las veces (una a tiempo, otra desde el limite): (30 + 10) / 50 * 100 = 80.
    $doors = [$day('2026-09-16', 32400, false, 0), $day('2026-09-17', 32400, false, 3600)];
    $s = PersonScore::compute($doors, [], '2026-09-17');
    check($s['total'] === 80.0 && $s['scaled'] === true, 'late half the time with door only scales to 80');
    // El divisor sigue a los pesos: con 50/30/20, (50 + 10) / 70 * 100 = 85.7.
    $w = ['from_day' => '2026-01-01', 'attendance_weight' => 50, 'productive_weight' => 30, 'punctuality_weight' => 20, 'late_limit_minutes' => 60];
    check(PersonScore::compute($doors, [$w], '2026-09-17')['total'] === 85.7, 'the divisor follows the weights');
    // Sin peso de asistencia ni de puntualidad no hay con que escalar: vacio y sin marca.
    $s = PersonScore::compute([$rows[2]], [['attendance_weight' => 0, 'productive_weight' => 100, 'punctuality_weight' => 0] + $w], '2026-09-16');
    check($s['total'] === null && $s['scaled'] === false, 'nothing to scale with: empty total');
```

y en la comprobación `the total adds the three parts` reemplazar `$s['total'] === 56.2 &&` por `$s['total'] === 56.2 && $s['scaled'] === false &&`.

En `portalScoreRouteTests`, reemplazar `array_keys($j) === ['period', 'days', 'total', 'attendance', 'productive', 'punctuality', 'settings', 'data_through']` por `array_keys($j) === ['period', 'days', 'total', 'scaled', 'attendance', 'productive', 'punctuality', 'settings', 'data_through']`.

- [ ] **Step 2: Correr y ver que falla**

Run: el comando de iteración.
Expected: FAIL en `door-only days on time: total scaled to 100 without productive time` (hoy da 50.0 y no trae `scaled`).

- [ ] **Step 3: Implementación**

En `backend-v4/src/PersonScore.php`, en `compute`, reemplazar:

```php
        // Sin jornada esperada (todos los dias que cuentan fueron solo con puerta): tiempo productivo vacio, no 0; el total
        // suma asistencia y puntualidad (decision de Koichi 2026-11-30).
```

por:

```php
        // Sin jornada esperada (todos los dias que cuentan fueron solo con puerta): tiempo productivo vacio, no 0.
```

y reemplazar la línea de `'total' => ...` del arreglo que devuelve por:

```php
            'total' => $total, 'scaled' => $scaled,
```

y, justo antes del `return`, agregar:

```php
        // Total (decision de Koichi 2026-11-30): suma de las tres partes. Sin tiempo productivo se escala a 100 con los pesos de
        // asistencia y puntualidad vigentes y se marca scaled; si esos dos pesos son 0 no hay con que escalar: vacio.
        $total = null; $scaled = false;
        if ($counted > 0 && $raw[1] !== null) { $total = round($raw[0] + $raw[1] + $raw[2], 1); }
        elseif ($counted > 0 && $w['attendance_weight'] + $w['punctuality_weight'] > 0) {
            $total = round(($raw[0] + $raw[2]) / ($w['attendance_weight'] + $w['punctuality_weight']) * 100, 1); $scaled = true;
        }
```

- [ ] **Step 4: Contrato**

En `docs/architecture/openapi-v4.yaml`, en el esquema `PersonScore`: reemplazar `required: [period, days, total, attendance, productive, punctuality, settings, data_through]` por `required: [period, days, total, scaled, attendance, productive, punctuality, settings, data_through]` y, después del bloque de la propiedad `total`, agregar:

```yaml
        scaled:
          type: boolean
          description: true si el total se escaló a 100 sin tiempo productivo (solo días con puerta, sin datos del equipo).
```

Regenerar: `python backend-v4/tests/export-contract.py`.

- [ ] **Step 5: Correr y ver que pasa**

Run: el comando de iteración.
Expected: `PASS score formula (20 assertions)`, `PASS portal score route (12 assertions)` y `SMOKE PASS`.

- [ ] **Step 6: Commit**

```bash
git add backend-v4/src/PersonScore.php backend-v4/tests/portal-score.php docs/architecture/openapi-v4.yaml backend-v4/config/contract.json
git commit -m "Puntaje del Portal: total escalado a 100 sin tiempo productivo (scaled)" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 5: Tabla del área (`GET /score/area`)

**Files:**
- Modify: `docs/architecture/openapi-v4.yaml` (ruta `/score/area`, esquema `AreaScoreList`)
- Regenerate: `backend-v4/config/contract.json`
- Modify: `backend-v4/src/PortalSubject.php` (`withPeople`)
- Modify: `backend-v4/src/PersonScore.php` (`area`)
- Modify: `backend-v4/tests/portal-score.php`
- Modify: `backend-v4/tests/portal-keys.php` (`portalKeyCalls`)

**Interfaces:**
- Consumes: `scoreFixture`, `portalKeyMoveToNewFirm`, `PersonScore::compute`, `PersonScore::period`.
- Produces: `PortalSubject::withPeople(array $people): PortalSubject`; `PersonScore::area(): array`; operación `listAreaScores`; esquema `AreaScoreList`.

- [ ] **Step 1: Escribir la prueba que falla**

En `backend-v4/tests/portal-score.php`, agregar `portalAreaScoreTests($db);` al final de `portalScoreTests` y al final del archivo:

```php
/** GET /score/area: nombre y total de las personas activas del area de quien pide, de todas las firmas. */
function portalAreaScoreTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Area');
    scoreFixture($db, $o, 'juan');
    portalKeyMoveToNewFirm($db, $o, ['agTorre'], 'Firma B', '2026-09-02 12:00:00');
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$t, $o['coord2']['id']]);
    $q = '/score/area?from=2026-09-14&to=2026-09-19';
    [$s, $j] = portalKeyRequest($key, 'GET', $q, null, 'person=' . Util::id($o['juan']['id']));
    check($s === 200 && array_column($j['data'], 'name') === ['juan', 'ag808', 'agTorre', 'bl1'], 'her area, all firms, active people, best first ' . json_encode($j));
    // Util::json no conserva el ",0": un total redondo llega como entero. Se compara como numero.
    $row = fn (array $r): array => ['name' => $r['name'], 'total' => $r['total'] === null ? null : (float) $r['total'], 'scaled' => $r['scaled'], 'self' => $r['self']];
    check(array_keys($j['data'][0]) === ['name', 'total', 'scaled', 'self'] && $row($j['data'][0]) === ['name' => 'juan', 'total' => 56.2, 'scaled' => false, 'self' => true]
        && $row($j['data'][1]) === ['name' => 'ag808', 'total' => 0.0, 'scaled' => false, 'self' => false], 'only name, total, scaled and which row is hers');
    check(!str_contains(json_encode($j), Util::id($o['agTorre']['id'])) && !str_contains(json_encode($j), 'Firma B'), 'no ids and no firm');
    $other = portalKeyRequest($key, 'GET', $q, null, 'person=' . Util::id($o['bl1']['id']))[1]['data'];
    check(array_column($other, 'self', 'name')['bl1'] === true && !in_array('zafra', array_column($other, 'name'), true), 'each one sees her row marked; other areas stay out');
    $noArea = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name,placeholder) VALUES (?,?,'area','Sin área',TRUE)", [$t, $noArea]);
    $db->run('UPDATE users SET area_id=? WHERE tenant_id=? AND id=?', [$noArea, $t, $o['zafra']['id']]);
    check(portalKeyRequest($key, 'GET', $q, null, 'person=' . Util::id($o['zafra']['id']))[1]['data'] === [], 'a person without area gets no table');
    check((portalKeyRequest($key, 'GET', $q, null, 'firm=' . Util::id($o['base']['firm_id']))[1]['detail'] ?? null) === 'subject_route', 'a firm does not ask for the area table');
    // La persona sigue viendo solo lo suyo en las demas rutas: la copia con su area es solo para esta lectura.
    check((portalKeyRequest($key, 'GET', '/users/' . Util::id($o['bl1']['id']), null, 'person=' . Util::id($o['juan']['id']))[1]['detail'] ?? null) === 'subject_scope', 'the area table does not widen her scope');
    echo 'PASS portal area score (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
```

En `backend-v4/tests/portal-keys.php`, en `portalKeyCalls`, reemplazar `'listOrganization' => '/organization?limit=100',` por `'listOrganization' => '/organization?limit=100', 'getPersonScore' => "/score?$d", 'listAreaScores' => "/score/area?$d",`.

- [ ] **Step 2: Correr y ver que falla**

Run: el comando de iteración.
Expected: FAIL en `her area, all firms...` (404) y en `LEAK-CHECK person listAreaScores` (la ruta no existe).

- [ ] **Step 3: Contrato**

En `docs/architecture/openapi-v4.yaml`, justo después del bloque de `/score` (antes de `  /reports/productivity:`), insertar:

```yaml
  /score/area:
    get:
      tags:
      - admin
      operationId: listAreaScores
      summary: Puntaje total de las personas del área de quien pide
      description: Solo con la llave del Portal a nombre de una persona (person=), pedido del Portal 2026-11-30. Nombre y total de las personas activas de su área en toda la empresa, de mayor a menor; self marca su fila. Sin firma, id ni desglose. Mismo periodo que /score.
      security:
      - portalKey: []
      x-tenant-boundary: Tenant de la llave; el área de la persona que pide.
      x-resources:
      - AreaScoreList
      responses:
        '200':
          description: Tabla del área
          content:
            application/json:
              schema:
                $ref: '#/components/schemas/AreaScoreList'
        '401':
          $ref: '#/components/responses/Unauthorized'
        '403':
          $ref: '#/components/responses/Forbidden'
        '404':
          $ref: '#/components/responses/NotFound'
        '422':
          $ref: '#/components/responses/Unprocessable'
        '429':
          $ref: '#/components/responses/RateLimited'
        '500':
          $ref: '#/components/responses/InternalError'
      parameters:
      - $ref: '#/components/parameters/From'
      - $ref: '#/components/parameters/To'
      x-permission: reportes.ver
      x-max-body-bytes: 0
```

y, justo antes de `    PortalKeyMe:`:

```yaml
    AreaScoreList:
      type: object
      additionalProperties: false
      description: Tabla del área (GET /score/area con la llave, 2026-11-30). Vacía si la persona está en "Sin área".
      required: [period, data]
      properties:
        period:
          $ref: '#/components/schemas/ScorePeriod'
        data:
          type: array
          maxItems: 2000
          items:
            type: object
            additionalProperties: false
            required: [name, total, scaled, self]
            properties:
              name:
                type: string
                maxLength: 160
              total:
                $ref: '#/components/schemas/ScorePoints'
              scaled:
                type: boolean
              self:
                type: boolean
```

Regenerar: `python backend-v4/tests/export-contract.py`.

- [ ] **Step 4: `PortalSubject::withPeople`**

En `backend-v4/src/PortalSubject.php`, después de `public function scope(): AccessScope { ... }`, agregar:

```php
    /**
     * Copia con otras personas en el alcance (tabla del area del puntaje, 2026-11-30): solo para LEER esa tabla
     * (PersonScore::area). Las rutas se siguen autorizando con el alcance de quien pide; nunca se guarda en el contexto.
     */
    public function withPeople(array $people): self { return new self($this->kind, $this->id, array_values($people), $this->day, $this->tenant); }
```

- [ ] **Step 5: `PersonScore::area`**

En `backend-v4/src/PersonScore.php`, después de `mine()`, agregar:

```php
    /** GET /score/area: nombre y total de las personas activas del area de quien pide, en toda la empresa (todas las firmas). */
    public function area(): array
    {
        $s = $this->subject(); [$from, $to] = self::period(); $t = $this->c['tenant_id'];
        $period = ['from' => $from, 'to' => $to];
        $area = $this->db->one('SELECT u.area_id,o.placeholder FROM users u JOIN org_units o ON o.tenant_id=u.tenant_id AND o.id=u.area_id WHERE u.tenant_id=? AND u.id=?', [$t, $s->id]);
        if (!$area || $area['placeholder']) { return AdminApi::response(['period' => $period, 'data' => []]); }
        $people = $this->db->run("SELECT id,display_name FROM users WHERE tenant_id=? AND area_id=? AND status='active' ORDER BY id", [$t, $area['area_id']])->fetchAll();
        $ids = array_column($people, 'id');
        $byPerson = [];
        foreach ($this->rows($from, $to, $ids, $s->withPeople($ids)) as $r) { $byPerson[$r['user_id']][] = $r; }
        $history = ScoreSettings::history($this->db, $t); $day = $this->weightsDay($to);
        $data = array_map(function (array $p) use ($byPerson, $history, $day, $s): array {
            $score = self::compute($byPerson[$p['id']] ?? [], $history, $day);
            return ['name' => $p['display_name'], 'total' => $score['total'], 'scaled' => $score['scaled'], 'self' => $p['id'] === $s->id];
        }, $people);
        // Mayor total primero, los vacios al final, empate por nombre.
        usort($data, static fn (array $a, array $b): int => [$a['total'] === null, -($a['total'] ?? 0), $a['name']] <=> [$b['total'] === null, -($b['total'] ?? 0), $b['name']]);
        return AdminApi::response(['period' => $period, 'data' => $data]);
    }
```

- [ ] **Step 6: Correr y ver que pasa**

Run: el comando de iteración.
Expected: `PASS portal area score (7 assertions)`, `PASS portal key leaks` y `SMOKE PASS`.

- [ ] **Step 7: Commit**

```bash
git add docs/architecture/openapi-v4.yaml backend-v4/config/contract.json backend-v4/src/PortalSubject.php backend-v4/src/PersonScore.php backend-v4/tests/portal-score.php backend-v4/tests/portal-keys.php
git commit -m "Llave del Portal: tabla del area con el puntaje total (GET /score/area)" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 6: Suite completa y resultado

**Files:**
- Modify: `docs/superpowers/plans/2026-11-30-puntaje-portal.md` (sección Resultado)

- [ ] **Step 1: Suite completa**

Run (desde `backend-v4`): `Remove-Item Env:KEEPER_TEST_ENGINE_ONLY -ErrorAction SilentlyContinue; powershell -NoProfile -ExecutionPolicy Bypass -File tests/mysql-smoke.ps1 -MySqlPort 13390 -HttpPort 18090`
Expected: `SMOKE PASS: N assertions` con N mayor que 9875 (la última suite completa de `motor-1125`). Si una prueba que cuenta operaciones u operaciones del Portal falla por las rutas nuevas, actualizar ese conteo en la prueba y anotar el cambio en el Resultado.

- [ ] **Step 2: Resultado**

Agregar al final de este plan una sección `## Resultado` con: commits de las tareas 1 a 5, número de comprobaciones de la suite completa, y cualquier desvío del plan.

- [ ] **Step 3: Commit**

```bash
git add docs/superpowers/plans/2026-11-30-puntaje-portal.md
git commit -m "Plan del puntaje del Portal: resultado" -m "Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>"
```

---

### Task 7: Rama de devkeep (sin pantallazos)

**Files:** los de las tareas 1 a 5, en `C:\Users\FumiWork\Documents\AZCKeeper-motor-dk` (rama `motor-1125-devkeep`).

- [ ] **Step 1: Traer los commits**

```bash
cd /c/Users/FumiWork/Documents/AZCKeeper-motor-dk
git cherry-pick 00cde80 084914a ff06216 a5e982f cb5ec2e dde94b2 33c971b   # Tasks 1, 2, 3, 4, 4b, 5 y arreglos de la revision final (sin cb5ec2e, area() lee un scaled que compute no devuelve; sin 33c971b, no hay minimo de 7 dias)
```

En cada conflicto: dejar las líneas de la rama de devkeep (sin `listUserScreenshots`, `getScreenshot`, `screenshotTests`, `"screenshots"` en `admin_roots`) y sumar solo lo del puntaje. Nunca resolver `backend-v4/config/contract.json` a mano: regenerarlo con `python backend-v4/tests/export-contract.py` y agregarlo.

- [ ] **Step 2: Confirmar que no entró nada de pantallazos**

Run: `git diff b68ea77 -- backend-v4 | grep -ci screenshot`
Expected: `0`.

- [ ] **Step 3: Suite completa en la rama de devkeep**

Run: `bash scratchpad/suite-f3dk.sh` (la de la rama de devkeep, puertos 13392).
Expected: `SMOKE PASS` y `SUITE_RC=0`.

---

### Task 8: Medición en devkeep (decisión de Koichi del 30 de noviembre: EXPLAIN real antes, un pedido después)

La aplicación trabaja en READ COMMITTED (`backend-v4/src/Database.php:17`): el `CREATE TEMPORARY TABLE ... SELECT` de `readRows` no toma bloqueos compartidos como la sesión de terminal del 24 de noviembre. Lo que se mide es la duración y el plan de la consulta real. `Database` es `final` y `readRows` arma su SELECT adentro, así que el script lo arma igual, con las mismas piezas públicas, y le antepone `EXPLAIN FORMAT=JSON`. Copiar la base fuera del servidor queda descartado.

**Files:** script en el scratchpad de la sesión y en `/home/keeper/tmp`; nada en el repositorio.

- [ ] **Step 1: Script de EXPLAIN**

Escribir `puntaje-explain.php` (PHP CLI, corre como `keeper` desde `public_html` con `config/bootstrap.php`):
1. `SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED` y `SET SESSION max_statement_time=10`.
2. Tenant de Grupo AZC; área activa más grande (la misma consulta de conteo ya usada en la medición del 30 de noviembre); `$from` = hoy − 61 días, `$to` = mañana.
3. `ActivityCalendar::create($db, $tenant, $from, $to)`: crea la tabla temporal del calendario con DDL propio e `INSERT ... VALUES` (solo lee `schedules` y `schedule_days` con SELECT sueltos). Es el único DDL, y es temporal de la sesión.
4. Armar el SELECT de `activity_report_data` copiando literal, del commit publicado, el cuerpo de `ActivityReports::readRows` (las variables `$expected`, `$first`, `$scheduledLocal`, `$scheduled`, `$last`, `$base` y la lista de columnas del `CREATE TEMPORARY TABLE activity_report_data ... AS SELECT`), con `$scope` = `a.user_id IN (...)` de las personas del área. Antes de copiarlo, comprobar con `git diff` que `ActivityReports.php` no cambió entre el commit publicado y este.
5. Correr solo `EXPLAIN FORMAT=JSON <ese SELECT>` y guardar la salida; borrar la tabla temporal.

Mostrar el script a Koichi antes de correrlo.

- [ ] **Step 2: Leer el plan**

Expected: ningún `"access_type": "ALL"` sobre `day_summary`, `focus_daily`, `episode_daily`, `check_ins`, `absences` o `holidays`; la tabla derivada de `episode_daily` usa la llave `(tenant_id,user_id,day)` o sale como `LATERAL`. Si hay recorridos completos, parar y llevarle a Koichi el plan y la opción B (guardar el puntaje por persona y día).

- [ ] **Step 3 (después de publicar, en la Task 9): un pedido controlado**

El Portal pide una sola vez `/score/area` para una persona del área de 117 con 62 días y reporta el tiempo total (`curl -w %{time_total}` o el de su cliente), fuera de los minutos en que corre la tarea de productividad. Si tarda más de 5 s, se devuelven los archivos desde la copia de respaldo de la publicación (la ruta es nueva: nadie más la usa) y se le lleva a Koichi la opción B.

---

### Task 9: Publicación en devkeep (solo con la frase de Koichi)

**Files (desde la rama de devkeep):** `migrations/0081_score_settings.sql`, `src/ScoreSettings.php`, `src/PersonScore.php`, `config/score-settings.php`, `src/PortalKeyGate.php`, `src/Portal.php`, `src/PortalSubject.php`, `src/AdminApi.php`, `src/Application.php`, `config/contract.json`.

- [ ] **Step 1: Consultar la migración y esperar la frase**

Mostrarle a Koichi la migración 0081 (una tabla nueva y vacía, sin tocar otras), el resultado de la Task 8 y la lista de archivos. Sin su frase literal no se sigue.

- [ ] **Step 2: Comparar lo que hay en devkeep**

MD5 de los archivos existentes contra la última publicación (`6640afc` para `config/contract.json`, `src/AdminApi.php` y `src/PortalSubject.php`; `b68ea77` para los demás) con `scratchpad/md5-dk.sh`. Si alguno difiere, parar y avisar.

- [ ] **Step 3: Copiar, migrar y recargar**

```bash
TS=$(date -u +%Y%m%d-%H%M%S); FILES="migrations/0081_score_settings.sql src/ScoreSettings.php src/PersonScore.php config/score-settings.php src/PortalKeyGate.php src/Portal.php src/PortalSubject.php src/AdminApi.php src/Application.php config/contract.json"
git archive <commit dk> $(for f in $FILES; do echo backend-v4/$f; done) | ssh azc-root "mkdir -p /home/keeper/tmp/deploy-$TS && tar -x -C /home/keeper/tmp/deploy-$TS"
ssh azc-root "bash -s $TS $FILES" < /c/Users/FumiWork/Documents/AZCKeeper/artifacts/deploy-files.sh
ssh azc-root "cd /home/keeper/web/devkeep.azclegal.com/public_html && su -s /bin/bash keeper -c 'php config/migrate.php' && systemctl reload php8.3-fpm && systemctl is-active php8.3-fpm"
```

- [ ] **Step 4: Verificar**

- MD5 de los 10 archivos contra el commit de devkeep.
- `schema_migrations` pasa de 80 a 81 filas y `score_settings` existe vacía.
- `/portal/v1/score` y `/portal/v1/people/by-one` sin llave responden 401.
- El Portal pide `/score/area` para una persona del área de 117 personas con 62 días y reporta el tiempo de respuesta.
- Vigilancia del registro del servidor una hora (syncs 200, sin 5xx), y aviso a la sesión del Portal.

## Resultado

Construido el 30 de noviembre de 2026 en `motor-1125`, con un agente por tarea y una revision de cada tarea (requisitos y calidad), mas una revision final de toda la funcion. Nada publicado ni subido.

| Tarea | Commit | Pruebas |
|---|---|---|
| 1. Ajustes con fecha, 0081, comando | 00cde80 | score settings, 10 |
| 2. Calculo (`compute`) | 084914a | score formula, 17 (20 tras la 4b) |
| 3. Busqueda por numero de One | ff06216 | portal person lookup, 7 (9 tras los arreglos) |
| 4. `GET /score` | a5e982f | portal score route, 15 |
| 4b. Total escalado y `scaled` | cb5ec2e | score formula, 20 |
| 5. `GET /score/area` | dde94b2 | portal area score, 7 (8 tras los arreglos) |
| Arreglos de la revision final | 33c971b | minimo de 7 dias, 400/503 en el contrato, aislamiento de la busqueda |

Suite completa: `SMOKE PASS: 9937 assertions` (antes de la funcion: 9875). El contrato regenerado no cambia (`contract.json` coincide con el YAML).

Desvios del plan:
- Lo de `listAreaScores` (rutas del Portal, lista de `person`, despacho, `READ_ONLY`) paso de la Task 4 a la 5, junto con su ruta del contrato.
- Regla del tiempo productivo cambiada dos veces por Koichi durante la construccion (decision 5 de la spec); se agrego la Task 4b.
- `Util::json` no conserva el ",0" de un numero redondo: las pruebas HTTP comparan totales como numero.
- La descripcion de `/score/area` va entre comillas simples en el YAML porque contiene ": ".
- Revision final: la Task 7 omitia la 4b y la Task 8 no medía la consulta real. Koichi decidio minimo de 7 dias en la tabla del area y medicion con EXPLAIN real antes y un pedido controlado despues.
- Los commits 084914a, ff06216, a5e982f, cb5ec2e y dde94b2 llevan la firma de Claude Sonnet 5.5 (el modelo de esos agentes).

Menores que quedan (no bloquean): desempate por nombre con `<=>` sin collation; sin prueba de "vacios al final" ni de empate en el area; `lookup()` repite el preambulo de `firms()` y un 404 no deja gastado el numero de un solo uso (igual que los 422/429 de `firms()`); sin prueba de base de datos de los CHECK de la 0081; `--limit` mayor de 65535 lo rechaza la base y no la validacion.

### Publicacion (Tasks 7 a 9)

- Task 7: rama `motor-1125-devkeep` con los 7 commits (3a6cc2d..f251f7f), sin pantallazos (grep 0); suite de esa rama `SMOKE PASS: 9803`.
- Task 8: `EXPLAIN FORMAT=JSON` de la consulta real en devkeep (30-nov, 20:52 UTC): un solo recorrido completo, `episode_daily` en la derivada `ed` (unas 65.437 filas, 19,4 MB, una vez por pedido, igual que en los reportes actuales); todo lo demas por indice. Koichi eligio seguir.
- Task 9: publicado el 30-nov a las 20:56 UTC (TS 20261130-205632) con la frase de Koichi; 10 archivos iguales a f251f7f; migraciones 80 -> 81; `score_settings` vacia; respaldo en `/home/keeper/deploy-backups/20261130-205632`.
- El servidor ya estaba sobrecargado desde las 20:46 por `restic check` (verificacion del respaldo) y trafico de `mi.azclegal.com`: 157 sync con 503 y 199 con 504 entre las 20:51 y las 21:53, ninguno de las rutas del puntaje. Desde las 22:00, todo 200.
- Pedido controlado (autorizado por Koichi): `/score/area` de 62 dias para una persona del area de 117, 22:19:35 UTC: 200 con 117 filas, 2840 ms medidos por el Portal (unos 2,8 s en el servidor), por debajo del tope de 5 s. Se queda publicado.
