# Aviso de fuente caída o frenada (diseño)

Fecha: 2026-12-01. Rama: `motor-1125`. Estado: diseño aprobado por Koichi en el chat (canal «Campana + correo», umbral «Sí, con 2 horas»). No se publica en devkeep sin su frase literal.

## Por qué

Del 2026-11-26 18:00 UTC al 2026-12-01 19:57 UTC, todas las vueltas contra la fuente «AZC One» fallaron con `source_http_401` (603 vueltas). Nadie lo vio durante 5 días: no llegaron altas, retiros ni entradas por puerta. Keeper solo guardaba el error en `sync_runs`; no avisaba a nadie.

## Qué hace

1. **Caída:** una fuente vigilada pasa **2 horas** sin una vuelta buena → aviso.
2. **Frenada:** la última vuelta de una fuente vigilada quedó `blocked` (freno de seguridad o dominios nuevos esperando aprobación) → aviso enseguida.
3. **Recuperada:** después de una caída o un freno, la primera vuelta buena → aviso de recuperación, con cuánto duró y cuántas vueltas fallaron.
4. **Una vez por episodio:** cada caída o freno es una fila; el correo de apertura sale una vez y el de cierre una vez.

## Definiciones

- **Fuente vigilada:** las mismas que corre el cron (`DataSync::due`): `data_sources.active=TRUE`, `kind='rest'`, `interval_minutes IS NOT NULL`, empresa con la función `one`; además `mode='live'` (una fuente en simulación nunca tiene vueltas aplicadas y avisaría siempre).
- **Vuelta que cuenta:** solo las del cron: `trigger_kind='schedule' AND simulate=FALSE AND status<>'running'` (Koichi, 2026-12-02, «Solo las del cron»). Las manuales («Sincronizar ahora», refrescar una persona, la que corre al aprobar) no traen las entradas por puerta (`DataSync::run`, línea 88) y no cuentan ni como buenas ni como fallidas; una simulación tampoco.
- **Vuelta buena:** una vuelta que cuenta con `status='applied' AND error_code IS NULL`. Es más estricta que `data_sources.last_success_at`, que también se mueve cuando la vuelta se aplica con error en las entradas por puerta (`DataSync::run`, líneas 122-136). Así, si solo fallan las puertas, también avisa.
- **Referencia de caída (`since_at`):** el `finished_at` de la última vuelta buena; si nunca hubo una, el inicio de la primera vuelta del cron; sin vueltas del cron no se abre caída (Koichi, 2026-12-02, «Desde su primera vuelta real»: una fuente recién pasada a vivo no avisa por el tiempo que estuvo en simulación).
- **Umbral de caída:** 2 horas o dos intervalos de la fuente (`interval_minutes`), lo que sea mayor (Koichi, 2026-12-02, «2 h o 2 intervalos»). Con AZC One a 10 minutos son 2 horas.
- **Frenada:** la vuelta del cron más reciente tiene `status='blocked'`. Se cierra cuando una vuelta posterior es buena.
- Mientras la última vuelta del cron siga frenada no se abre además una caída (un freno largo no manda dos correos). Si la fuente sigue con el freno abierto pero empieza a fallar por otra cosa (por ejemplo un 401), sí se abre la caída (Koichi, 2026-12-02, «Avisar caída si ya no frena»).
- **Cierre de una caída o freno:** la primera vuelta buena con `finished_at` posterior al `last_good_at` guardado al abrir (o cualquier vuelta buena si era NULL). `closed_at` es el fin de esa primera vuelta; `noticed_closed_at`, la pasada que lo vio.

## Componentes

### Migración `0082_source_alerts.sql`

Tabla `source_alerts`, una fila por episodio:

| Columna | Uso |
|---|---|
| `tenant_id`, `id` | clave |
| `source_id` | fuente (FK a `data_sources`) |
| `kind` ENUM(`stale`,`blocked`) | caída o freno |
| `opened_at` | cuándo se abrió el episodio |
| `last_good_at` | última vuelta buena al abrir (NULL si nunca hubo) |
| `since_at` | desde cuándo: caída = referencia de caída; freno = su apertura (correo y campana) |
| `last_error` | último `error_code` o `blocked_reason` visto (VARCHAR 80) |
| `failed_runs` | vueltas del cron no buenas desde `last_good_at`, actualizado en cada pasada |
| `closed_at` | fin de la primera vuelta buena después de abrir; NULL = abierto |
| `noticed_closed_at` | la pasada que vio el cierre: «Nuevo» y ventana de 24 h en la campana, reintento del correo de cierre |
| `open_mail`, `close_mail` ENUM(`pending`,`sent`,`skipped`,`failed`) | estado de cada correo |
| `mail_attempts` | intentos del correo pendiente |

Columna generada `open_key` = `IF(closed_at IS NULL, CONCAT(source_id, kind), NULL)` con índice único: no puede haber dos episodios abiertos del mismo tipo para la misma fuente.

### `src/SourceHealth.php`

`check(\DateTimeImmutable $now): array` recorre las fuentes vigiladas de todas las empresas y, por fuente:

1. Lee la última vuelta buena, la última vuelta y los episodios abiertos (consultas por `sync_runs_source`).
2. Abre, actualiza o cierra episodios según las definiciones.
3. Manda los correos pendientes con el `mailer` inyectado (ver «Correo»).

Devuelve un resumen sin datos de personas (`opened`, `closed`, `mailed`, `mail_failed`) que el comando imprime en su registro.

### Correo: `src/SmtpMailer.php`

- Cliente SMTP mínimo (Keeper no tiene dependencias de Composer): puerto 465 con TLS directo o 587 con `STARTTLS`; `EHLO`, `AUTH LOGIN`, `MAIL FROM`, `RCPT TO`, `DATA`, `QUIT`; verificación del certificado; 10 s de espera por conexión y por respuesta.
- Mensaje `text/plain; charset=UTF-8` en base64, asunto codificado en UTF-8, `Date` y `Message-ID`.
- El protocolo trabaja sobre un transporte (leer línea, escribir, subir a TLS); las pruebas usan un transporte falso con respuestas guionadas. Ninguna prueba manda correo real.
- Configuración en el `.env` del servidor (la pone Koichi; nunca en el repositorio ni en el chat): `KEEPER_ALERT_SMTP_HOST`, `KEEPER_ALERT_SMTP_PORT`, `KEEPER_ALERT_SMTP_USER`, `KEEPER_ALERT_SMTP_PASS`, `KEEPER_ALERT_MAIL_FROM`, `KEEPER_ALERT_MAIL_TO` (una o varias direcciones separadas por coma).
- Sin esa configuración: los correos quedan `skipped` y solo funciona la campana.
- El buzón remitente debe ser de supremebox: el SPF de azclegal.com autoriza solo a supremebox y mlsend, y el exim del servidor solo entrega localmente (`dc_eximconfig_configtype='local'`).

**Contenido** (sin datos de personas): empresa, fuente, qué pasó (caída / frenada / recuperada), desde cuándo (UTC y hora de la empresa), último error o motivo del freno, vueltas fallidas, duración al recuperarse y el enlace a la pantalla Fuentes (`KEEPER_ORIGIN` del `.env` + `/fuentes.php`).

**Reintento:** un correo `pending` que falla se reintenta en la siguiente pasada; pasadas 24 horas desde el evento queda `failed` y no se reintenta más.

### Comando `config/source-health.php`

CLI como `config/sync-cron.php`: carga `bootstrap.php`, crea `SourceHealth` con `SmtpMailer` (o sin correo si falta configuración), llama a `check(now)` e imprime el resumen en JSON. Línea de cron propia, cada 10 minutos desplazada 5 minutos respecto de la sincronización (`5-59/10`), con su registro en `private/source-health.log`. Va aparte de `sync-cron.php` para que siga avisando aunque la sincronización falle antes de guardar vueltas.

### Campana del panel (`src/PanelNotifications.php`)

Sección nueva con la misma regla de las demás: función `one` y `AdminAccess` con permiso `integraciones.ver` y operación `listDataSources`. Lee `source_alerts` de la empresa:

| Tipo | Grupo | Cuándo | Título (ejemplo) |
|---|---|---|---|
| `source_down` | `alerts` | caídas abiertas | «AZC One lleva 3 h sin sincronizar» / «2 fuentes llevan horas sin sincronizar» |
| `source_blocked` | `alerts` | frenos abiertos | «AZC One tiene una vuelta frenada esperando aprobación» |
| `source_recovered` | `today` | episodios cerrados en las últimas 24 h | «AZC One volvió a sincronizar» |

`count` = número de fuentes. `href` = `/fuentes.php`. `source_recovered` cuenta como «sin ver» si se cerró después del último `seen_at` de la cuenta. No cambia `notifications.js` (dibuja cualquier tipo con título y enlace) ni el menú lateral.

### Contrato (`docs/architecture/openapi-v4.yaml`)

`PanelNotifications.available` agrega `data_sources` (máximo 6); `PanelNotificationItem.type` agrega `source_down`, `source_blocked`, `source_recovered`; `items` pasa a máximo 8. Regenerar `config/contract.json`.

## Pruebas (`tests/source-health.php`, registradas en `tests/smoke.php`)

- Sin vueltas buenas por 1 h 59 min no abre; a las 2 h abre una caída y deja el correo pendiente; la pasada siguiente no abre otra.
- Una vuelta buena cierra la caída, calcula duración y vueltas fallidas y deja el correo de cierre pendiente.
- La última vuelta `blocked` abre un freno al momento; con el freno abierto no se abre caída; una vuelta buena posterior lo cierra.
- Vuelta `applied` con `error_code` de puertas no cuenta como buena.
- Fuente en `simulate`, inactiva o sin intervalo no se vigila.
- Correo: sin configuración queda `skipped`; un fallo deja `pending` y suma intento; a las 24 h queda `failed`; un envío correcto queda `sent` y no se repite.
- `SmtpMailer` con transporte falso: secuencia de comandos, `AUTH LOGIN`, `STARTTLS` en 587, error ante respuestas 4xx/5xx, base64 del cuerpo, asunto UTF-8.
- Campana: cuenta sin `integraciones.ver` o empresa sin `one` no ve la sección; con caída abierta aparece `source_down` en alertas y suma al contador; la recuperación aparece 24 h en «Jornada de hoy».
- El contrato valida las respuestas nuevas de `/notifications`.

## Límites que agrega (decisión de Koichi o propuestos)

- 2 horas sin vuelta buena para avisar caída (Koichi, 2026-12-01), o dos intervalos de la fuente si eso es más (Koichi, 2026-12-02).
- `CronRun` marca atrasado el trabajo `source_alerts` a los 30 minutos (aprobado con el plan).
- El nombre de la fuente se corta a 80 caracteres en los títulos de la campana (aprobado con el plan; el contrato limita el título a 160).
- 24 horas de recuperación visible en la campana (propuesto).
- 24 horas de reintento de un correo fallido (propuesto).
- 10 s de espera SMTP por conexión y por respuesta (propuesto).

## Consecuencias aceptadas por Koichi (2026-12-02)

- Al aprobar un freno, la campana sigue en «esperando aprobación» hasta la siguiente vuelta del cron (10-20 minutos con AZC One; hasta un intervalo en una fuente lenta): la vuelta de aprobar no cuenta.
- Una fuente con vueltas buenas antiguas que se pausa y se reactiva puede avisar «lleva N h» en la primera pasada y cerrarse con «volvió a sincronizar» unos 10 minutos después («Aceptarlo por ahora»).
- Una fuente vigilada que nunca tuvo una vuelta del cron no avisa (por ejemplo si falta la línea de `sync-cron.php`).
- Caída y freno abiertos a la vez suman 2 en la campana y, al recuperarse, mandan dos correos de «volvió a sincronizar».
- Si una fuente no se puede evaluar en una pasada, las demás siguen y el trabajo queda «failed» en Salud del servidor.

## Lo que este aviso NO cubre

- Si el servidor entero o el cron se caen, este comando tampoco corre y no avisa. Cubrirlo necesita un vigilante externo (un servicio que espere un latido periódico); queda fuera y es decisión de Koichi.
- No manda otros avisos de la campana (doble empleo, llegadas tarde) por correo.
- No expone el estado de las fuentes al Portal.

## Publicación (cuando Koichi dé la frase)

En este orden (revisión final, 2026-12-02): consulta previa de solo lectura en devkeep (cada fuente vigilada: última vuelta buena del cron y estado de la última vuelta del cron; lo que pase de 2 horas o esté frenado avisará en la primera pasada); migración 0082 ANTES de copiar los archivos (la campana consulta `source_alerts`: sin la tabla daría 500); archivos nuevos y modificados; variables SMTP en el `.env` (Koichi) y `--test-mail`; recién entonces la línea de cron nueva del usuario `keeper` (un episodio que se abre sin correo configurado queda `skipped` para siempre). Frase sugerida: «autorizo publicar en devkeep el aviso de fuentes con la migración 0082».
