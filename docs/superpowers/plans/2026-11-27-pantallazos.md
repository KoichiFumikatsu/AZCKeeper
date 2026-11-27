# Pantallazos — plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** que el agente tome pantallazos legibles cada 10, 15 o 30 minutos, comprimidos, primero solo midiendo su tamaño y después enviándolos, y que el servidor los guarde tantos días como minutos tiene el intervalo y se los muestre a la firma y al jefe por la llave del Portal.

**Architecture:** el proceso del agente que corre en la sesión del usuario (`Keeper.Session`) captura cada monitor, reduce y comprime en memoria, y según la regla manda solo tamaños (modo medir) o la imagen (modo enviar) al servicio del agente (`Keeper.Agent`) por el canal que ya tienen. El servicio guarda las imágenes cifradas en una cola propia y las sube de a una por la ruta nueva `POST /v1/client/screenshots`, firmada como las demás. El servidor guarda cada imagen cifrada en disco, fuera de la web, con su fila en `screenshots`, las borra al vencer y las sirve por `/users/{id}/screenshots` y `/screenshots/{id}`.

**Tech Stack:** agente C# .NET 8 (`client-v4`, WinForms y GDI+ ya disponibles, sin paquetes nuevos), servidor PHP 8.3 + MariaDB 11.4 (`backend-v4`), contrato `docs/architecture/openapi-v4.yaml` → `backend-v4/config/contract.json` y `client-v4/src/Keeper.Shared/Policy/Policy.g.cs` (generado con `client-v4/tools/generate.mjs`).

## Global Constraints

- Decisiones de Koichi (2026-11-27): comprimir primero; el cliente elige 10, 15 o 30 minutos; días guardados = minutos del intervalo (10, 15, 30 días); sin captura por cambio de pestaña; sin IA hasta medir el espacio real; el pantallazo es para **leer** la pantalla; un solo agente con los tres modos (apagado, medir, enviar); ancho, calidad y formato vienen en la regla, con límites; las personas ya firmaron el acuerdo de uso de los equipos (no se vuelve a plantear el aviso).
- Nada se construye sin el OK de Koichi a este plan; nada se publica en devkeep sin su frase literal; la migración se le consulta antes de correrla.
- La versión del agente la publica Koichi (`tools/register-release.sh`, su contraseña de superadmin).
- La persona nunca recibe sus pantallazos por el Portal (son actividad: decisión de la entrega 4 del Portal).
- Todo límite nuevo se le dice a Koichi con archivo y línea (tabla abajo).

## Lo que el plan fija y Koichi debe saber

| Punto | Valor | Por qué |
|---|---|---|
| Formato | solo JPEG | Windows no trae codificador WebP [Probable]; agregarlo es un paquete o DLL nuevo en el instalador |
| Monitores | una imagen por monitor | juntar dos monitores en una imagen de 1280 la vuelve ilegible |
| Cuándo no captura | sesión bloqueada (Windows o Keeper), escritorio seguro (UAC, Ctrl+Alt+Supr) y, si `skip_idle` (por defecto sí), sin uso desde el pantallazo anterior | ahorra espacio; una pantalla quieta no cambia |
| Límites de la regla | ancho 640–1920, calidad 30–90, escala de grises sí/no, hasta 3 variantes en modo medir | fuera de eso el agente rechaza la regla (`PolicyCoordinator.Validate`) |
| Tamaño máximo por imagen en el servidor | 600 KB | una imagen de 1920 a calidad 90 cabe; algo mayor es un error |
| Cola en el equipo | 128 MiB (la del diseño, `docs/architecture/v4-client-agent.md:150`); si se llena, borra la más vieja y lo anota | un equipo sin red varios días no llena el disco |
| Subida | una imagen por ciclo de sincronización | el límite del equipo es 2 pedidos por minuto, ráfaga 5, para todas sus rutas (`RateLimiter.php:90-96`) |
| Canal sesión → servicio | mensajes de hasta 512 KiB (hoy 128 KiB), una imagen por intercambio | una imagen de 1600 en base64 no cabe en 128 KiB; el servicio y la sesión van siempre juntos (misma versión) |
| En el servidor | cada archivo cifrado (AES-256-GCM con la llave del servidor) | los pantallazos muestran casos de las firmas |
| Quién elige la frecuencia en esta primera versión | Koichi, por firma (regla de firma, parte A de la fase 4) | que el cliente la elija desde el Portal es un paso aparte |
| Quién ve | firma y jefe por la llave; Koichi en el motor; la persona no | cada imagen abierta queda en la auditoría |
| Dos planes | Keeper decide si se captura (función `pantallazos`, por persona); el Portal decide si la firma los ve (Profesional sí, Básico no, decisión de Koichi 2026-11-27) | si no coinciden, se guardan pantallazos que nadie ve: el plan Profesional debe dar `pantallazos` en Keeper y el Básico no |

---

# Parte 0 — Prueba de lectura (sin código en el repo)

- [ ] Koichi entrega de 3 a 5 pantallas típicas de trabajo (Word, correo, un PDF, el sistema de casos), tomadas a resolución real.
- [ ] En el scratchpad, sin copiarlas al repo, generar para cada una: 1280 y 1600 de ancho; calidad 50 y 70; color y gris (8 variantes por pantalla), con el mismo reductor que usará el agente (bicúbico). Script Python con Pillow, `python -I`, imágenes en su propia carpeta.
- [ ] Mostrar a Koichi una hoja con las variantes lado a lado y el tamaño de cada una. Él elige la menor que se lee. Esa elección es el valor por defecto de la regla y la variante principal del modo medir.
- [ ] Borrar las imágenes del scratchpad al terminar.

# Parte 1 — Servidor

Migración 0080 (la 0078 y la 0079 ya existen). Todo con pruebas en `backend-v4/tests/screenshots.php`, registradas en `tests/smoke.php` en las dos corridas.

### Task 1: Migración 0080

**Files:** Create `backend-v4/migrations/0080_screenshots.sql`.

```sql
-- Pantallazos (decisiones de Koichi 2026-11-27): una fila por imagen subida (la imagen va cifrada en disco, fuera de la web)
-- y una por medicion del modo medir. Se guardan tantos dias como minutos tiene el intervalo (expires_at).
CREATE TABLE IF NOT EXISTS screenshots (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  device_id BINARY(16) NOT NULL,
  user_id BINARY(16) NULL,
  event_id BINARY(16) NOT NULL,
  taken_at DATETIME(6) NOT NULL,
  day DATE NOT NULL,
  monitor TINYINT UNSIGNED NOT NULL,
  width SMALLINT UNSIGNED NOT NULL,
  height SMALLINT UNSIGNED NOT NULL,
  quality TINYINT UNSIGNED NOT NULL,
  grayscale BOOLEAN NOT NULL,
  interval_minutes TINYINT UNSIGNED NOT NULL,
  bytes INT UNSIGNED NOT NULL,
  sha256 BINARY(32) NOT NULL,
  received_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY screenshots_event (tenant_id, device_id, event_id, monitor),
  KEY screenshots_user_day (tenant_id, user_id, day, taken_at),
  KEY screenshots_expires (expires_at),
  CONSTRAINT screenshots_device_fk FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id),
  CONSTRAINT screenshots_interval CHECK (interval_minutes IN (10, 15, 30)),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS screenshot_measures (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  device_id BINARY(16) NOT NULL,
  user_id BINARY(16) NULL,
  event_id BINARY(16) NOT NULL,
  taken_at DATETIME(6) NOT NULL,
  monitor TINYINT UNSIGNED NOT NULL,
  source_width SMALLINT UNSIGNED NOT NULL,
  source_height SMALLINT UNSIGNED NOT NULL,
  width SMALLINT UNSIGNED NOT NULL,
  quality TINYINT UNSIGNED NOT NULL,
  grayscale BOOLEAN NOT NULL,
  bytes INT UNSIGNED NOT NULL,
  encode_ms SMALLINT UNSIGNED NOT NULL,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY screenshot_measures_event (tenant_id, device_id, event_id, monitor, width, quality, grayscale),
  KEY screenshot_measures_taken (tenant_id, taken_at),
  CONSTRAINT screenshot_measures_device_fk FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
```

Las mediciones se borran a los 30 días (Task 5). Prueba: las dos tablas existen; `interval_minutes=20` se rechaza; un `event_id` repetido para el mismo monitor se rechaza (1062).

### Task 2: Regla `screenshots` y función de plan

**Files:** Modify `docs/architecture/openapi-v4.yaml` (`PolicyInput`, `Policy`, `EffectivePolicy` en `:25021-25207`), `backend-v4/config/contract.json` (exportar), `backend-v4/src/Features.php:12-36`, `backend-v4/src/AdminApi.php:1071-1097` y `:1030-1037`, `backend-v4/src/PolicyCompiler.php:9-11`, `:135-193`, `backend-v4/src/PolicyComposer.php:33-40`, `:116-148`.

**Interfaces:**
- Produces: sección de contrato `ScreenshotSettings` (usada en `PolicyInput.screenshots`, `Policy.screenshots`, `EffectivePolicy.screenshots`); `PolicyCompiler::SCREENSHOTS_MIN_AGENT`; función `pantallazos`.

```yaml
    ScreenshotSettings:
      type: object
      additionalProperties: false
      required: [mode, interval_minutes, width, quality, grayscale, skip_idle, variants]
      properties:
        mode: {type: string, enum: [off, measure, send]}
        interval_minutes: {type: integer, enum: [10, 15, 30]}
        width: {type: integer, minimum: 640, maximum: 1920}
        quality: {type: integer, minimum: 30, maximum: 90}
        grayscale: {type: boolean}
        skip_idle: {type: boolean}
        variants:
          type: array
          maxItems: 3
          items:
            type: object
            additionalProperties: false
            required: [width, quality, grayscale]
            properties:
              width: {type: integer, minimum: 640, maximum: 1920}
              quality: {type: integer, minimum: 30, maximum: 90}
              grayscale: {type: boolean}
```

- `Features.php`: nueva entrada `'pantallazos' => ['name' => 'Pantallazos', 'group' => 'Actividad', 'level' => 'person', 'ops' => ['listUserScreenshots', 'getScreenshot'], 'permissions' => ['pantallazos.ver'], 'rules' => [], 'pending' => false, 'description' => 'Pantallazos comprimidos cada 10, 15 o 30 minutos.']`, y permiso `pantallazos.ver` (en la migración 0080: `INSERT INTO permissions`; ver cómo lo hizo 0040).
- `AdminApi::policies()`: acepta y guarda `screenshots` en el documento de la regla como hoy `location_tracking` (si se omite, conserva el anterior); exige la función `pantallazos` (`feature_not_contracted:pantallazos`), como `:1078` con ubicación.
- `PolicyCompiler`: `public const SCREENSHOTS_MIN_AGENT = '4.0.31';` (la versión del agente que lleve el módulo: si 4.0.31 sale antes sin él, subirla). `snapshot()` lee `screenshots` de cada asignación (incluida la de firma, `:155`).
- `PolicyComposer`: la regla más cercana gana (persona > firma > área > sede > empresa), como los escalares de `:33-40`. Se emite `screenshots` solo si el agente tiene la versión mínima **y** la persona tiene la función `pantallazos` en su plan (`PersonPlans::functions`, como `capture` en `PolicyCompiler.php:152,164`). Si no, no va el campo: el agente viejo nunca lo ve.

- [ ] Pruebas que fallan (en `tests/screenshots.php`, modelo `tests/power-schedules.php:173-205` y `tests/plans.php:222-262`): regla de firma con `mode=measure` llega a un equipo 4.0.31 de esa firma; no llega a uno 4.0.30; no llega si la persona no tiene `pantallazos`; regla de persona gana a la de firma; `interval_minutes=20` → 422; sin la función contratada → 403 `feature_not_contracted:pantallazos`.
- [ ] Implementar, exportar contrato (`python tests/export-contract.py`), correr, commit.

### Task 3: Subida `POST /v1/client/screenshots` (imagen binaria)

**Files:** Modify `backend-v4/src/Request.php:109-118`, `backend-v4/src/Application.php:161-258`, `docs/architecture/openapi-v4.yaml`; Create `backend-v4/src/Screenshots.php`, `backend-v4/src/ScreenshotStore.php`.

**Interfaces:**
- Produces: `ScreenshotStore::put(string $tenant, string $id, string $jpeg): void`, `::get(string $tenant, string $id): string`, `::delete(string $tenant, string $id): void`, ruta de archivos `Config::get('SCREENSHOT_DIR', dirname(__DIR__) . '/var/screenshots')`; `Screenshots::upload(array $c, Request $r): array`.

Contrato: `requestBody.content.image/jpeg.schema: {type: string, format: binary}`, `x-max-body-bytes: 614400`, parámetros de consulta obligatorios `event_id` (uuid), `taken_at` (date-time), `monitor` (0–15), `width`, `height`, `quality`, `grayscale`, `interval` (10|15|30), más `SignatureInput`, `ContentDigest`, `Idempotency`. Los datos van en la consulta porque la firma cubre `@target-uri` y no encabezados propios (`HttpMessageSigner.cs:29-58`).

`Request.php`: antes de exigir JSON, si el contenido declarado de la operación es `image/jpeg`:

```php
        } elseif (isset($this->operation['requestBody']['content']['image/jpeg'])) {
            if (!preg_match('~^image/jpeg$~iD', $headers['content-type'] ?? '')) { throw new ApiError(415, 'unsupported_media_type'); }
            if ($this->raw === '') { throw new ApiError(422, 'validation_failed'); }
            $this->body = null; // la imagen queda en $this->raw; la valida quien la recibe
        } elseif (isset($this->operation['requestBody']) && ...
```

`Screenshots::upload`: valida con `getimagesizefromstring($r->raw)` que sea JPEG y que ancho y alto coincidan con la consulta; `taken_at` no más de 30 días atrás ni 5 minutos adelante; calcula `day` en la zona de la empresa, `user_id` = dueño actual del equipo, `expires_at = taken_at + interval días`; `event_id` repetido con el mismo `sha256` → 200 con la misma respuesta (repetición), con otro → 409 `idempotency_conflict` (como `Ingest::checkIn`, `Ingest.php:319-335`). Guarda primero el archivo y después la fila; si la fila falla, borra el archivo.

`ScreenshotStore`: carpeta `0700`, archivo `0600`, escritura atómica (temporal + `rename`), contenido = `iv(12) + tag(16) + AES-256-GCM(jpeg)` con `Config::key()` y AAD `keeper.screenshot|<tenant hex>|<id hex>` (mismo patrón que `PortalKeys::seal`). Ruta `<dir>/<tenant hex>/<yyyy>/<mm>/<dd>/<id hex>.bin`.

- [ ] Pruebas que fallan: helper nuevo `requestBinary(...)` en `tests/screenshots.php` (copia de `requestHandle`, `tests/smoke.php:108-134`, con cuerpo crudo y `content-type: image/jpeg`); JPEG de prueba generado con GD (`imagecreatetruecolor` + `imagejpeg`). Casos: sube → 201 y archivo cifrado (no empieza con `FFD8`); repetido igual → 200; mismo `event_id` con otra imagen → 409; PNG → 415; ancho declarado distinto → 422; 600 KB + 1 → 413; firma sin `content-digest` → 401; el archivo descifrado es idéntico al subido.
- [ ] Implementar, correr, commit.

### Task 4: Mediciones del modo medir

**Files:** Modify `docs/architecture/openapi-v4.yaml` (`SyncRequest`, `:27192+`: arreglo opcional `screenshot_measures`, hasta 50, cada uno `{event_id, taken_at, monitor, source_width, source_height, width, quality, grayscale, bytes, encode_ms}`), `backend-v4/src/Ingest.php` (nuevo `screenshotMeasures()` con `partial()`, como las ubicaciones), `backend-v4/src/Application.php` (acks en la respuesta de sync).

- [ ] Pruebas: sync con 3 mediciones → 3 filas y sus acks; repetidas → sin filas nuevas; `width=500` → rechazada esa sola; un agente que no las manda no cambia nada.
- [ ] Implementar, correr, commit.

### Task 5: Limpieza (archivos y filas)

**Files:** Modify `backend-v4/src/RetentionWorker.php:81-89`, `:127-128`, `backend-v4/src/TenantPurge.php:23-58`.

- `RetentionWorker`: nuevo `purgeScreenshots()` que corre siempre (como `DeviceLocations->purge()`, `:127`): `SELECT tenant_id,id FROM screenshots WHERE expires_at<UTC_TIMESTAMP(6) LIMIT 1000`, borra cada archivo y después las filas; repite hasta el presupuesto de tiempo. Mediciones de más de 30 días: `DELETE ... LIMIT 5000`.
- `TenantPurge`: antes de borrar filas de una empresa, borrar su carpeta `<dir>/<tenant hex>`.

- [ ] Pruebas: un pantallazo vencido pierde archivo y fila; uno vigente queda; borrar una empresa borra su carpeta.
- [ ] Implementar, correr, commit.

### Task 6: Lectura para el motor y el Portal

**Files:** Modify `docs/architecture/openapi-v4.yaml`, `backend-v4/src/AdminApi.php` (dispatch), `backend-v4/src/Application.php:127-128` (`READ_ONLY`), `backend-v4/src/Portal.php:45-59` (`ROUTES`), `backend-v4/src/PortalSubject.php` (`OPERATIONS` firm y boss, `PERMISSIONS`, `target()`); Create lógica en `backend-v4/src/Screenshots.php`.

- `GET /users/{id}/screenshots?day=YYYY-MM-DD` (`listUserScreenshots`, permiso `pantallazos.ver`): lista del día (id, hora, monitor, ancho, alto, bytes), con el alcance de siempre (`AdminAccess::user`).
- `GET /screenshots/{id}?day=YYYY-MM-DD` (`getScreenshot`): la imagen descifrada, `Content-Type: image/jpeg`, `Cache-Control: private, max-age=300`; `day` obligatorio y debe ser el del pantallazo (así el corte «la firma ve desde que entró» de `PortalSubject` funciona sin cambios); cada apertura deja `Audit::record(..., 'screenshot.viewed', 'screenshot', $id)`.
- `PortalSubject::target()`: caso `/screenshots/{id}` → dueño del pantallazo. Firma y jefe: sí; persona: no.
- `tests/smoke.php` `requestResult` (`:141`): no decodificar JSON si `content-type` es `image/jpeg`.

- [ ] Pruebas: Koichi ve la lista y la imagen; una cuenta sin `pantallazos.ver` → 403; la llave a nombre de la firma ve la de su persona y no la de otra firma (403 `subject_scope`); día anterior a la entrada a la firma → 403 `before_firm_entry`; `day` distinto al del pantallazo → 404; la persona → 403 `subject_route`; cada imagen abierta deja su fila en la auditoría; la prueba de la lista blanca del Portal sigue pasando.
- [ ] Implementar, correr, commit.

### Task 7: Resumen de mediciones en el motor

**Files:** Create `backend-v4/src/ScreenshotMeasures.php`; Modify `AdminApi.php`, contrato, `backend-v4/public/assets/motor/` (página o sección «Pantallazos»).

- `GET /engine/screenshot-measures?from&to` (plataforma): por variante (ancho, calidad, gris): cuántas, promedio, p95 y máximo de bytes, tiempo de compresión; por semana y proyección de espacio para 10/15/30 minutos con días = minutos.
- Motor: tabla con esas cifras y la proyección; sin imágenes.

- [ ] Pruebas (PHP y `tests/motor-panel.cjs`), commit.

# Parte 2 — Agente

Pruebas: `dotnet test client-v4/Keeper.sln -maxcpucount:1 -nodeReuse:false` (con `$env:MSBUILDDISABLENODEREUSE='1'`, `client-v4/README.md:140-156`).

### Task 8: Regla generada y validación

**Files:** `npm run generate --prefix client-v4/tools` (regenera `Policy.g.cs` desde el YAML de la Task 2); Modify `client-v4/src/Keeper.Agent/Policy/PolicyCoordinator.cs:35-77`.

- Genera `EffectivePolicyScreenshots`, `EffectivePolicyScreenshotsMode { Off, Measure, Send }` y la lista de variantes.
- `Validate`: ancho 640–1920, calidad 30–90, hasta 3 variantes, intervalo 10/15/30; fuera de eso `invalid_policy`.
- [ ] Pruebas en `tests/Keeper.Agent.Tests/PolicyTests.cs`: regla con `screenshots` válida se acepta; ancho 2000 → rechazada; sin `screenshots` → igual que hoy.

### Task 9: Captura en la sesión

**Files:** Create `client-v4/src/Keeper.Session/Modules/Screenshots/IScreenSource.cs`, `WindowsScreenSource.cs`, `ScreenshotTracker.cs`, `JpegEncoder.cs`; Modify `client-v4/src/Keeper.Session/Program.cs:42-56`.

**Interfaces:**
- `interface IScreenSource { IReadOnlyList<ScreenFrame> Capture(); bool SecureDesktop(); }` donde `ScreenFrame(int Monitor, int Width, int Height, Bitmap Image)`.
- `ScreenshotTracker(IScreenSource screens, IInputIdleSource idle, Func<bool> locked) : ModuleBase`.
- Produce para el canal: `ScreenshotShot(Guid EventId, DateTimeOffset TakenAt, int Monitor, int Width, int Height, int Quality, bool Grayscale, int Interval, byte[] Jpeg)` y `ScreenshotMeasure(Guid EventId, DateTimeOffset TakenAt, int Monitor, int SourceWidth, int SourceHeight, int Width, int Quality, bool Grayscale, int Bytes, int EncodeMs)`.

Comportamiento en `TickAsync` (la sesión hace un tick por pedido del servicio):
1. `mode=off` o sin sección → nada.
2. Si no pasó el intervalo desde la última captura → nada.
3. Si `locked()`, `SecureDesktop()` (nuevo: `OpenInputDesktop` + `GetUserObjectInformation` ≠ `Default`) o (`skip_idle` y sin entrada desde la última captura, `IInputIdleSource`) → anota la hora y no captura.
4. Por cada monitor: reducir a `width` (alto proporcional, bicúbico), gris si toca, JPEG con `quality` (`System.Drawing.Imaging` con `EncoderParameter(Encoder.Quality)`). La imagen completa nunca se escribe en disco y se libera enseguida.
5. `measure`: además de la principal, cada variante; enviar solo `ScreenshotMeasure` (sin bytes de imagen).
6. `send`: enviar `ScreenshotShot` con el JPEG principal.

- [ ] Pruebas con `IScreenSource` falso y reloj falso (modelo `TrackingTests.cs:297-319` y `:415-460`): no captura antes del intervalo; no captura bloqueado ni en escritorio seguro; con `skip_idle` y sin uso no captura; `measure` produce N mediciones y ninguna imagen; `send` produce un JPEG por monitor con el ancho pedido (se lee de vuelta con `Image.FromStream`); `off` no produce nada.

### Task 10: Canal sesión → servicio

**Files:** Modify `client-v4/src/Keeper.Shared/Contracts/SessionProtocol.cs:7-9`, `:28-30`, `:37`, `:45-71`; `client-v4/src/Keeper.Session/Ipc/SessionBuffer.cs`; `client-v4/src/Keeper.Agent/Hosting/WindowsSessionSupervisorPlatform.cs:36`; `client-v4/src/Keeper.Shared/Contracts/Modules.cs:23-24` (métodos por defecto del sink).

- `MaxFrameBytes` y buffers del pipe a 512 KiB. `SessionResponse` gana `Screenshot?` (uno por intercambio) y `ScreenshotMeasures?` (hasta 20). `SessionBuffer`: hasta 3 imágenes esperando (si llega una cuarta, se descarta la más vieja y se anota `screenshot_dropped_session`), mediciones hasta 200; se quitan con el ack.
- [ ] Pruebas en `IpcTests.cs`: ida y vuelta con una imagen de 400 KB; una trama de 600 KB se rechaza; sin imagen el mensaje es igual que hoy.

### Task 11: Cola cifrada y subida

**Files:** Create `client-v4/src/Keeper.Agent/Storage/ScreenshotSpool.cs`, `client-v4/src/Keeper.Agent/Modules/Screenshots/ScreenshotUploader.cs`; Modify `client-v4/src/Keeper.Agent/Hosting/SessionSupervisor.cs:131-176`, `client-v4/src/Keeper.Agent/Transport/SyncClient.cs:80-85`, `:157-161`, `:209-221`, `client-v4/src/Keeper.Agent/Storage/DurableOutbox.cs` (evento `ScreenshotMeasure`).

- `ScreenshotSpool(string dir, long maxBytes = 128 MiB)`: carpeta con ACL solo SYSTEM y administradores (`WindowsHardeningPasswordFileSystem.cs:10-14`), cada imagen cifrada con DPAPI de máquina y escrita con `AtomicFile`; nombre = `event_id-monitor`; al pasar el tope borra la más vieja y anota `screenshot_dropped_quota`.
- `SessionSupervisor`: las imágenes recibidas van a la cola y se confirma a la sesión; las mediciones van al outbox de siempre.
- `SyncClient`: en cada ciclo, si hay imagen en la cola, `PostScreenshotAsync` (como `GetHardeningAsync`, `:234-275`): `POST /v1/client/screenshots?event_id=..&taken_at=..&monitor=..&width=..&height=..&quality=..&grayscale=..&interval=..` con `ByteArrayContent` `image/jpeg`, `Idempotency-Key` = `event_id` del monitor, firmado con `HttpMessageSigner`. 201 o 200 → borrar de la cola; 409, 413, 415 o 422 → borrar y anotar; 429 y errores de red → queda para el siguiente ciclo con la espera de `NetworkBackoffPolicy`.
- `DurableOutbox`: `ScreenshotMeasure` como tipo nuevo (cada uno muy por debajo de 32 KiB) y en la sync como `screenshot_measures`.
- [ ] Pruebas: cola cifrada (el archivo no es JPEG, se lee de vuelta igual), tope (la más vieja se va), subida con servidor falso (201 borra, 429 deja, 422 borra y anota), mediciones en la sync y sus acks (modelo `OutboxTests`, `SyncClientTests`).

### Task 12: Versión y prueba en un equipo

- [ ] Compilar el instalador con `client-v4/build-installer.ps1 -Version 4.0.31` (o la que toque; igual a `SCREENSHOTS_MIN_AGENT`). `Keeper.ReleaseTool trust` debe incluir los archivos nuevos (`tools/Keeper.ReleaseTool/Program.cs:224-229`; sin DLL nueva en este plan).
- [ ] En un equipo de prueba con dos monitores: regla `measure` → llegan mediciones; `send` → llegan imágenes legibles; bloquear Windows → no hay captura; UAC abierto → no hay captura; sin red una hora → se suben después, de a una por ciclo.

# Parte 3 — Activación (con la frase de Koichi en cada paso)

1. Publicar el servidor en devkeep (migración 0080 consultada antes).
2. Koichi registra la versión del agente (`tools/register-release.sh`) y los equipos se actualizan.
3. Regla de firma `mode=measure` para una firma piloto, con la variante que eligió en la Parte 0 y dos más; una semana.
4. Revisar el resumen del motor (Task 7) y la proyección de espacio contra el disco libre de devkeep; Koichi fija ancho y calidad.
5. `mode=send` para las firmas cuyo plan tenga `pantallazos`.
6. Paso aparte (otro plan): que el cliente elija la frecuencia desde el Portal.

## Resultado de la Parte 1, servidor (2026-11-27)

- Commits en `motor-1125`: `06a2370` (0080, permiso y función apagada), `b1920b9` (regla), `b3fd0c5` (subida cifrada), `69a6657` (mediciones), `2e83fab` (limpieza), `12b205c` (lectura motor y llave), `1d9cb6d` (resumen de mediciones).
- Pruebas (`tests/screenshots.php`): esquema 7, regla 30, subida 18, mediciones 18, limpieza 12, lectura 22, resumen 19. Suite del motor 1.105; navegador 259 + 259.
- Cambios sobre el plan:
  - Archivos en `<dir>/<empresa>/<2 hex del id>/<id>.bin` (no por fecha): así se encuentran solo con empresa e id.
  - `screenshot_measures` lleva `interval_minutes`: con días = minutos, lo guardado por persona = promedio × imágenes por persona y día × intervalo medido, igual para 10, 15 o 30 (`stored_per_person_bytes`).
  - La subida también exige la función `pantallazos` de la persona (403): un agente con una regla vieja no guarda nada.
  - Una medición de una persona sin la función se confirma y se descarta (el agente deja de reenviarla).
  - `tests/export-contract.py`: `screenshots` agregado a las rutas que se exportan (sin eso `/screenshots/{id}` no llegaba al contrato).
  - YAML: `off` va entre comillas; sin ellas el lector lo convierte en «falso».
  - La pantalla del motor de la Task 7 queda para antes de prender la medición: la ruta `GET /engine/screenshot-measures` ya existe y está probada; sin agente 4.0.31 no hay datos que mostrar.
  - La función `pantallazos` está en el plan «Completo» (una prueba exige que tenga todas las funciones de persona, `tests/plans.php:16`), pero no está encendida para ningún cliente: sin `tenant_features` nadie se captura. La enciende Koichi.
  - Catálogo: grupo «Monitoreo y productividad», después de «Clasificación»; 24 funciones. Auditoría del panel (`k3.js`): «El equipo subió un pantallazo» y «Abrió un pantallazo».
  - Suite completa: 9.726 → 9.862 comprobaciones, en verde (commits hasta `f9a3094`).
## Resultado de la Parte 2, agente (2026-11-27, Tasks 8 a 11)

- Commits en `motor-1125`: `406ee63` (regla generada y límites), `58c51d3` (captura en la sesión), `bfa86e5` (canal sesión-servicio), `d9f5f5d` (cola cifrada, mediciones en la sync, subida).
- Pruebas: 14 nuevas en `tests/Keeper.Agent.Tests/ScreenshotTests.cs`; todo el agente 775 + instalador 161 en verde. Rompiendo a propósito la regla de bloqueado/escritorio seguro, la prueba falla.
- Cambios sobre el plan:
  - `client-v4/tools/generate.mjs`: `ScreenshotSettings` va a `Policy.g.cs` (lo usa la política).
  - Canal: tramas de 1 MiB (no 512 KiB): un JPEG de 600 KB en base64 no cabía en 512. Cada imagen lleva `ShotId` para el acuse.
  - La subida que falla por red, 429 o 5xx no tumba la sync: la imagen queda para la siguiente vuelta. 403, 409, 413, 415 y 422 la borran y se anota.
  - Las mediciones se descartan primero si el outbox se llena (como los logs).
  - Al prender (o al iniciar la sesión) se espera un intervalo entero antes de la primera captura.
- Task 12 sin hacer (no la puede hacer Claude): instalador con la versión de `SCREENSHOTS_MIN_AGENT`, registro de la versión por Koichi y prueba en un equipo con dos monitores. Riesgo a revisar en esa prueba: la sesión no declara su manejo de escala de pantalla (DPI); con escala de 125-150 % la captura podría salir reducida por Windows y leerse peor. Cambiarlo puede mover las ventanas de bloqueo y de aviso: se decide con el equipo real.

## Self-review

- Decisiones 2026-11-27: comprimir (Tasks 9, Parte 0), frecuencia 10/15/30 (Task 2), días = minutos (Tasks 3 y 5), sin cambio de pestaña (Task 9 solo por intervalo), sin IA (no aparece), leer la pantalla (Parte 0 decide ancho; límites hasta 1920), tres modos (Tasks 2, 9, 11), ancho/calidad/formato en la regla (Task 2; formato solo JPEG, explicado arriba).
- Límites nuevos: todos en la tabla «Lo que el plan fija».
- Nombres usados entre tareas: `ScreenshotSettings`, `SCREENSHOTS_MIN_AGENT`, `ScreenshotStore::put/get/delete`, `Screenshots::upload`, `listUserScreenshots`, `getScreenshot`, `ScreenshotShot`, `ScreenshotMeasure`, `ScreenshotSpool`, `ScreenshotTracker`, `IScreenSource`.
- Lo que este plan no detalla línea por línea: la Parte 2 modifica archivos del agente que se leen al ejecutar (rutas y líneas tomadas del mapa del código del 2026-11-27); las clases nuevas y las pruebas sí quedan definidas.
