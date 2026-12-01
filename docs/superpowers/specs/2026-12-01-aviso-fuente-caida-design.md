# Aviso de fuente caÃ­da o frenada (diseÃ±o)

Fecha: 2026-12-01. Rama: `motor-1125`. Estado: diseÃ±o aprobado por Koichi en el chat (canal Â«Campana + correoÂ», umbral Â«SÃ­, con 2 horasÂ»). No se publica en devkeep sin su frase literal.

## Por quÃ©

Del 2026-11-26 18:00 UTC al 2026-12-01 19:57 UTC, todas las vueltas contra la fuente Â«AZC OneÂ» fallaron con `source_http_401` (603 vueltas). Nadie lo vio durante 5 dÃ­as: no llegaron altas, retiros ni entradas por puerta. Keeper solo guardaba el error en `sync_runs`; no avisaba a nadie.

## QuÃ© hace

1. **CaÃ­da:** una fuente vigilada pasa **2 horas** sin una vuelta buena â†’ aviso.
2. **Frenada:** la Ãºltima vuelta de una fuente vigilada quedÃ³ `blocked` (freno de seguridad o dominios nuevos esperando aprobaciÃ³n) â†’ aviso enseguida.
3. **Recuperada:** despuÃ©s de una caÃ­da o un freno, la primera vuelta buena â†’ aviso de recuperaciÃ³n, con cuÃ¡nto durÃ³ y cuÃ¡ntas vueltas fallaron.
4. **Una vez por episodio:** cada caÃ­da o freno es una fila; el correo de apertura sale una vez y el de cierre una vez.

## Definiciones

- **Fuente vigilada:** las mismas que corre el cron (`DataSync::due`): `data_sources.active=TRUE`, `kind='rest'`, `interval_minutes IS NOT NULL`, empresa con la funciÃ³n `one`; ademÃ¡s `mode='live'` (una fuente en simulaciÃ³n nunca tiene vueltas aplicadas y avisarÃ­a siempre).
- **Vuelta buena:** `sync_runs.status='applied' AND error_code IS NULL`. Es mÃ¡s estricta que `data_sources.last_success_at`, que tambiÃ©n se mueve cuando la vuelta se aplica con error en las entradas por puerta (`DataSync::run`, lÃ­neas 122-136). AsÃ­, si solo fallan las puertas, tambiÃ©n avisa.
- **Referencia de caÃ­da:** el `finished_at` de la Ãºltima vuelta buena; si nunca hubo una, `data_sources.created_at`.
- **Frenada:** la vuelta mÃ¡s reciente de la fuente tiene `status='blocked'`. Se cierra cuando una vuelta posterior es buena.
- Mientras una fuente tiene un freno abierto, no se abre ademÃ¡s una caÃ­da por la misma fuente (un freno de mÃ¡s de 2 horas no manda dos correos).

## Componentes

### MigraciÃ³n `0082_source_alerts.sql`

Tabla `source_alerts`, una fila por episodio:

| Columna | Uso |
|---|---|
| `tenant_id`, `id` | clave |
| `source_id` | fuente (FK a `data_sources`) |
| `kind` ENUM(`stale`,`blocked`) | caÃ­da o freno |
| `opened_at` | cuÃ¡ndo se abriÃ³ el episodio |
| `last_good_at` | Ãºltima vuelta buena al abrir (NULL si nunca hubo) |
| `last_error` | Ãºltimo `error_code` o `blocked_reason` visto (VARCHAR 80) |
| `failed_runs` | vueltas no buenas desde `last_good_at`, actualizado en cada pasada |
| `closed_at` | primera vuelta buena despuÃ©s de abrir; NULL = abierto |
| `open_mail`, `close_mail` ENUM(`pending`,`sent`,`skipped`,`failed`) | estado de cada correo |
| `mail_attempts` | intentos del correo pendiente |

Columna generada `open_key` = `IF(closed_at IS NULL, CONCAT(source_id, kind), NULL)` con Ã­ndice Ãºnico: no puede haber dos episodios abiertos del mismo tipo para la misma fuente.

### `src/SourceHealth.php`

`check(\DateTimeImmutable $now): array` recorre las fuentes vigiladas de todas las empresas y, por fuente:

1. Lee la Ãºltima vuelta buena, la Ãºltima vuelta y los episodios abiertos (consultas por `sync_runs_source`).
2. Abre, actualiza o cierra episodios segÃºn las definiciones.
3. Manda los correos pendientes con el `mailer` inyectado (ver Â«CorreoÂ»).

Devuelve un resumen sin datos de personas (`opened`, `closed`, `mailed`, `mail_failed`) que el comando imprime en su registro.

### Correo: `src/SmtpMailer.php`

- Cliente SMTP mÃ­nimo (Keeper no tiene dependencias de Composer): puerto 465 con TLS directo o 587 con `STARTTLS`; `EHLO`, `AUTH LOGIN`, `MAIL FROM`, `RCPT TO`, `DATA`, `QUIT`; verificaciÃ³n del certificado; 10 s de espera por conexiÃ³n y por respuesta.
- Mensaje `text/plain; charset=UTF-8` en base64, asunto codificado en UTF-8, `Date` y `Message-ID`.
- El protocolo trabaja sobre un transporte (leer lÃ­nea, escribir, subir a TLS); las pruebas usan un transporte falso con respuestas guionadas. Ninguna prueba manda correo real.
- ConfiguraciÃ³n en el `.env` del servidor (la pone Koichi; nunca en el repositorio ni en el chat): `KEEPER_ALERT_SMTP_HOST`, `KEEPER_ALERT_SMTP_PORT`, `KEEPER_ALERT_SMTP_USER`, `KEEPER_ALERT_SMTP_PASS`, `KEEPER_ALERT_MAIL_FROM`, `KEEPER_ALERT_MAIL_TO` (una o varias direcciones separadas por coma).
- Sin esa configuraciÃ³n: los correos quedan `skipped` y solo funciona la campana.
- El buzÃ³n remitente debe ser de supremebox: el SPF de azclegal.com autoriza solo a supremebox y mlsend, y el exim del servidor solo entrega localmente (`dc_eximconfig_configtype='local'`).

**Contenido** (sin datos de personas): empresa, fuente, quÃ© pasÃ³ (caÃ­da / frenada / recuperada), desde cuÃ¡ndo (UTC y hora de la empresa), Ãºltimo error o motivo del freno, vueltas fallidas, duraciÃ³n al recuperarse y el enlace a ``KEEPER_ORIGIN` (del `.env`) + `/fuentes.php``.

**Reintento:** un correo `pending` que falla se reintenta en la siguiente pasada; pasadas 24 horas desde el evento queda `failed` y no se reintenta mÃ¡s.

### Comando `config/source-health.php`

CLI como `config/sync-cron.php`: carga `bootstrap.php`, crea `SourceHealth` con `SmtpMailer` (o sin correo si falta configuraciÃ³n), llama a `check(now)` e imprime el resumen en JSON. LÃ­nea de cron propia, cada 10 minutos desplazada 5 minutos respecto de la sincronizaciÃ³n (`5-59/10`), con su registro en `private/source-health.log`. Va aparte de `sync-cron.php` para que siga avisando aunque la sincronizaciÃ³n falle antes de guardar vueltas.

### Campana del panel (`src/PanelNotifications.php`)

SecciÃ³n nueva con la misma regla de las demÃ¡s: funciÃ³n `one` y `AdminAccess` con permiso `integraciones.ver` y operaciÃ³n `listDataSources`. Lee `source_alerts` de la empresa:

| Tipo | Grupo | CuÃ¡ndo | TÃ­tulo (ejemplo) |
|---|---|---|---|
| `source_down` | `alerts` | caÃ­das abiertas | Â«AZC One lleva 3 h sin sincronizarÂ» / Â«2 fuentes llevan horas sin sincronizarÂ» |
| `source_blocked` | `alerts` | frenos abiertos | Â«AZC One tiene una vuelta frenada esperando aprobaciÃ³nÂ» |
| `source_recovered` | `today` | episodios cerrados en las Ãºltimas 24 h | Â«AZC One volviÃ³ a sincronizarÂ» |

`count` = nÃºmero de fuentes. `href` = `/fuentes.php`. `source_recovered` cuenta como Â«sin verÂ» si se cerrÃ³ despuÃ©s del Ãºltimo `seen_at` de la cuenta. No cambia `notifications.js` (dibuja cualquier tipo con tÃ­tulo y enlace) ni el menÃº lateral.

### Contrato (`docs/architecture/openapi-v4.yaml`)

`PanelNotifications.available` agrega `data_sources` (mÃ¡ximo 6); `PanelNotificationItem.type` agrega `source_down`, `source_blocked`, `source_recovered`; `items` pasa a mÃ¡ximo 8. Regenerar `config/contract.json`.

## Pruebas (`tests/source-health.php`, registradas en `tests/smoke.php`)

- Sin vueltas buenas por 1 h 59 min no abre; a las 2 h abre una caÃ­da y deja el correo pendiente; la pasada siguiente no abre otra.
- Una vuelta buena cierra la caÃ­da, calcula duraciÃ³n y vueltas fallidas y deja el correo de cierre pendiente.
- La Ãºltima vuelta `blocked` abre un freno al momento; con el freno abierto no se abre caÃ­da; una vuelta buena posterior lo cierra.
- Vuelta `applied` con `error_code` de puertas no cuenta como buena.
- Fuente en `simulate`, inactiva o sin intervalo no se vigila.
- Correo: sin configuraciÃ³n queda `skipped`; un fallo deja `pending` y suma intento; a las 24 h queda `failed`; un envÃ­o correcto queda `sent` y no se repite.
- `SmtpMailer` con transporte falso: secuencia de comandos, `AUTH LOGIN`, `STARTTLS` en 587, error ante respuestas 4xx/5xx, base64 del cuerpo, asunto UTF-8.
- Campana: cuenta sin `integraciones.ver` o empresa sin `one` no ve la secciÃ³n; con caÃ­da abierta aparece `source_down` en alertas y suma al contador; la recuperaciÃ³n aparece 24 h en Â«Jornada de hoyÂ».
- El contrato valida las respuestas nuevas de `/notifications`.

## LÃ­mites que agrega (decisiÃ³n de Koichi o propuestos)

- 2 horas sin vuelta buena para avisar caÃ­da (Koichi, 2026-12-01).
- 24 horas de recuperaciÃ³n visible en la campana (propuesto).
- 24 horas de reintento de un correo fallido (propuesto).
- 10 s de espera SMTP por conexiÃ³n y por respuesta (propuesto).

## Lo que este aviso NO cubre

- Si el servidor entero o el cron se caen, este comando tampoco corre y no avisa. Cubrirlo necesita un vigilante externo (un servicio que espere un latido periÃ³dico); queda fuera y es decisiÃ³n de Koichi.
- No manda otros avisos de la campana (doble empleo, llegadas tarde) por correo.
- No expone el estado de las fuentes al Portal.

## PublicaciÃ³n (cuando Koichi dÃ© la frase)

MigraciÃ³n 0082, archivos nuevos y modificados, lÃ­nea de cron nueva del usuario `keeper`, variables SMTP en el `.env` (Koichi) y un correo de prueba controlado. Frase sugerida: Â«autorizo publicar en devkeep el aviso de fuentes con la migraciÃ³n 0082Â».
