# Puntaje de la persona por la llave del Portal: especificación

**Fecha:** 30 de noviembre de 2026
**Estado:** diseño aprobado por el dueño el 30 de noviembre (opción A: se calcula en cada pedido). Sigue el plan técnico. No hay código. No se publica en devkeep sin su frase; la migración se le consulta antes.
**Pedido:** sesión del Portal LawyerDesk, 30 de noviembre: la persona ve su puntaje de 0 a 100 y una tabla con el de su área en AZC; no ve ventanas, apps ni horas. Keeper calcula; el Portal muestra.

## 1. Qué se construye

Tres rutas nuevas, solo para la llave del Portal:

1. `GET /portal/v1/people/by-one?one_id=emp-N`: encuentra a una persona por su número de One. Sin firma ni persona detrás.
2. `GET /portal/v1/score?from&to`: el puntaje de la persona que pide (`Keeper-On-Behalf: person=<id>`).
3. `GET /portal/v1/score/area?from&to`: nombre y total de las personas activas de su área en todo Grupo AZC (`person=`).

Y una tabla de ajustes con fecha desde la que rigen (migración 0081), que se cambia con un comando en el servidor.

**No entra:** puntaje a nombre de una firma o de un jefe, pantalla para los ajustes (la del supervisor está congelada), guardar puntajes calculados (opción B), y cualquier dato de ventanas, apps u horas sueltas de llegada o salida.

## 2. Decisiones del dueño (30 de noviembre)

1. Fórmula: asistencia 30, tiempo productivo 50, puntualidad 20; cada parte proporcional a lo cumplido.
2. **Tolerancia de la puntualidad = el margen que ya tiene la empresa** (`punctuality_margins`, el mismo del reporte de presencia; hoy 15 minutos en Grupo AZC). No hay una segunda tolerancia. El límite donde la puntualidad llega a 0 (60 minutos) sí es un ajuste del puntaje.
3. **Día asistido = actividad en su equipo o paso de entrada por puerta ese día** (la misma fuente que la hora de llegada de los reportes).
4. **Los ajustes rigen desde una fecha.** Cambiar un peso no cambia los periodos anteriores al cambio.
5. Tiempo productivo (30 de noviembre, tras el caso del Portal de 1 día de 20 que daba 71,5): un día no asistido (sin equipo ni puerta) entra en lo esperado con 0; un día solo con puerta queda fuera; vacío solo si no queda ninguna jornada esperada; si va vacío, el total se escala a 100 con los pesos de asistencia y puntualidad y se marca `scaled`.
6. Opción A: se calcula en cada pedido con lo que Keeper ya tiene; si el área grande no cabe (sección 9), se pasa a guardar el puntaje por persona y día (opción B), con una nueva consulta al dueño.

## 3. Lo medido en devkeep (30 de noviembre, solo lectura)

- 220 personas activas en Grupo AZC; **las 220 tienen número de One** con forma `emp-N` (`entity_links`, dominio `personas`; 314 unidas por documento y 8 creadas desde One; ningún número repetido). 76 de ellas son de AZC, sin firma.
- Las 47 personas "sin ficha" que cuenta el Portal no son personas de Keeper sin número: están en One y no existen en Keeper.
- 208 activas con horario real (206 de 5 días, 1 de 4, 1 de 6) y 12 con "Sin horario", que toman el horario por defecto de la empresa (existe). Margen de puntualidad de Grupo AZC: 15 minutos.
- 14 áreas con gente activa; la mayor tiene 117 personas, la siguiente 54. 23 personas activas no tienen área.
- El resumen del día estaba al día con unos 7 minutos de atraso (16:10 contra 16:17 UTC).

## 4. Buscar por número de One

`GET /portal/v1/people/by-one?one_id=emp-N`

- Igual que `GET /portal/v1/firms` (`PortalKeyGate::firms`): llave firmada, `Keeper-Portal-Account` obligatoria, `Keeper-On-Behalf` prohibido (422 `subject_not_allowed`), el mismo límite de pedidos de la llave.
- `one_id` con la forma `emp-` seguida de dígitos; otra forma da 422 `validation_failed`.
- Busca en `entity_links` (empresa de la llave, fuente dueña del dominio `personas`, tipo `user`, `external_id = one_id`).
- 200: `{"id": "<uuid de Keeper>", "area": {"id": "<uuid>", "name": "..."} | null, "active": true|false}`. `area` es `null` si la persona está en "Sin área". Sirve igual para personas de AZC sin firma.
- 404 `resource_not_found` si el número no está unido a nadie.
- Registro: una fila en `portal_requests` con operación `lookupPortalPerson`, sin quien pide, y la persona encontrada como destino (vacío si fue 404).

## 5. Puntaje de la persona

`GET /portal/v1/score?from=AAAA-MM-DD&to=AAAA-MM-DD`, a nombre de `person=` (operación `getPersonScore`; firma y jefe reciben 403 `subject_route`).

**Periodo.** `from` (incluido) y `to` (excluido), como en todos los reportes de Keeper (`openapi-v4.yaml`, parámetro `To`: «Exclusivo»). `from < to` y como máximo 62 días (si no, 422 `invalid_period`). Un mes es `from=2026-11-01&to=2026-12-01`. `to` puede caer en el futuro: esos días no cuentan.

**Días que cuentan.** Los días del periodo con jornada esperada mayor que cero según `ActivityCalendar::workday`: la franja del horario menos almuerzo y menos ausencias aprobadas; festivo, día sin franja o ausencia de jornada completa dan 0; **hoy cuenta solo la parte que ya pasó** y un día futuro da 0. Es la misma jornada (J) de la fórmula de productividad.

**Asistencia** = peso × (días asistidos ÷ días que cuentan). Asistido: día que cuenta con datos del equipo (la definición `REPORTED` de `ProductivityFormula`) o con un paso de entrada por puerta.

**Tiempo productivo** = peso × mín(1, P ÷ J), día por día según el día (decisión del dueño, 30 de noviembre):
- día con datos del equipo: su jornada entra en J y su tiempo productivo en P;
- día sin datos del equipo y sin paso de entrada por puerta (no asistió): su jornada entra en J y suma 0 a P;
- día solo con puerta (asistió con el equipo apagado): queda fuera de J y de P, no suma ni resta.
J es la jornada del calendario (`workday_seconds`); P, el tiempo en uso en apps y sitios productivos (`ProductivityFormula`, con la clasificación actual: base, empresa y excepciones por área o cargo). **Si J = 0** (todos los días que cuentan fueron solo con puerta), **esta parte va vacía** (`null`), no en 0; quien faltó todo el periodo tiene J > 0 y saca 0. Así, quien viene 1 día de 20, al 100 % y a tiempo, saca 24,0 y no 71,5 (caso del Portal). Costo aceptado: cuando hay días no asistidos, este número no coincide con el porcentaje de productividad del panel (que deja fuera los días sin datos, decisión del 24 de noviembre).

**Puntualidad**, día por día sobre los días asistidos que tienen hora de llegada (un día con datos del equipo pero sin hora de llegada cuenta como asistido y no entra en la puntualidad):
- llegada = la de los reportes (primera actividad del equipo; si no hay, primer paso de entrada por puerta); entrada esperada = `ActivityCalendar::scheduledStart`;
- margen = el de los reportes: un día anterior a la primera fila de `punctuality_margins` tiene margen 0 (en Grupo AZC el margen de 15 rige desde el 14 de septiembre de 2026);
- tarde = máx(0, llegada − entrada), en minutos;
- con margen M (el de la empresa ese día) y límite L (el del ajuste ese día): tarde ≤ M da 1; tarde ≥ L da 0; en medio, (L − tarde) ÷ (L − M). Si L ≤ M: 1 hasta M y 0 después;
- puntualidad = peso × promedio de esos valores. Ejemplo con M = 15 y L = 60: 35 minutos tarde dan 0,556 (11,1 de 20 si fuera el único día), no 10;
- si hubo días que cuentan pero ningún día asistido con hora de llegada, la puntualidad da 0 puntos (no hay llegada que promediar).

**Pesos** = los vigentes el día `mín(último día del periodo, hoy)`; como `to` va excluido, el último día es `to` − 1. El límite L va día por día (decisión 4).

**Total** = suma de los tres puntos, con un decimal. Si no contó ningún día, `total` y los puntos van `null` (no 0). Si solo el tiempo productivo va vacío, el total se escala a 100 con los pesos vigentes: (asistencia + puntualidad) ÷ (peso de asistencia + peso de puntualidad) × 100, y la respuesta lo marca con `scaled: true` (decisión del dueño, 30 de noviembre, reemplaza «suma con máximo 50»). Con los pesos de hoy el divisor es 50: asistir todos los días con puerta y a tiempo da 100; tarde la mitad de las veces, 80. Si esos dos pesos son 0, no hay con qué escalar: total vacío y `scaled: false`. En cualquier otro caso `scaled` es `false`.

**Respuesta 200:**

```json
{
  "period": {"from": "2026-11-01", "to": "2026-12-01"},
  "days": {"counted": 20, "attended": 19},
  "total": 85.0,
  "scaled": false,
  "attendance": {"achieved": 19, "expected": 20, "points": 28.5, "max": 30},
  "productive": {"achieved_seconds": 498000, "expected_seconds": 576000, "points": 43.2, "max": 50},
  "punctuality": {"achieved": 12.6, "expected": 19, "points": 13.3, "max": 20},
  "settings": {"margin_minutes": 15, "limit_minutes": 60},
  "data_through": "2026-11-30T16:10:25Z"
}
```

`achieved` de puntualidad es la suma de los valores diarios y `expected`, los días asistidos con hora de llegada. `settings.margin_minutes` es el margen del último día del periodo. `data_through` es hasta dónde llegan los datos del día en curso. Nada de horas de llegada o salida por día, ventanas ni apps.

## 6. Tabla del área

`GET /portal/v1/score/area?from&to`, a nombre de `person=` (operación `listAreaScores`), mismo periodo y mismas reglas.

- Personas: activas, de la misma área actual que quien pide (`users.area_id`), en toda la empresa (todas las firmas y AZC), incluida ella.
- Cada fila: `{"name": "...", "total": 84.3 | null, "scaled": true|false, "self": true|false, "key": "<32 hex>"}`. `scaled` dice que ese total se escaló sin tiempo productivo; `self` marca la fila de quien pide. Sin firma, sin id y sin desglose.
- `key` (decisión del dueño, 30 de noviembre, a pedido del Portal para guardar una sola copia por área y periodo): HMAC del id de la persona y de su empresa con la llave de Keeper, 32 hex. Estable, no se puede revertir al id, no sirve en ninguna ruta. `GET /score` trae la `key` de quien pide para que el Portal reconozca su fila. Cambia si cambia la llave de Keeper.
- Orden: total de mayor a menor, los `null` al final, empate por nombre.
- Respuesta: `{"period": {...}, "data": [...]}`. Si quien pide está en "Sin área": `data` vacío.
- Cómo se lee: con una copia de quien pide cuyo alcance son las personas activas de su área (`PortalSubject::withPeople`), solo para esta lectura; las rutas siguen autorizadas con el alcance de la persona.
- Consecuencia aceptada por el dueño: una persona ve nombre y total de personas de otras firmas de su misma área.
- **Periodo mínimo de 7 días** (decisión del dueño, 30 de noviembre): con un día se deduciría la hora de llegada de un compañero (filas escaladas) o una ausencia como una incapacidad (total vacío). Un periodo más corto da 422 `area_period_too_short`. Los primeros días del mes en curso, el Portal pide los últimos 7 días.

## 7. Ajustes

Migración 0081, tabla `score_settings`:

| columna | tipo |
|---|---|
| `tenant_id` | BINARY(16) |
| `from_day` | DATE (rige desde ese día) |
| `attendance_weight`, `productive_weight`, `punctuality_weight` | TINYINT UNSIGNED, la suma es 100 (CHECK) |
| `late_limit_minutes` | SMALLINT UNSIGNED, mayor que 0 (CHECK) |
| `created_at` | DATETIME(6) |

Llave primaria `(tenant_id, from_day)`. Sin filas para una empresa: 30 / 50 / 20 y 60.

Comando en el servidor, como `config/portal-key.php`:

```
php config/score-settings.php show --tenant=<uuid>
php config/score-settings.php set --tenant=<uuid> --from=AAAA-MM-DD --attendance=30 --productive=50 --punctuality=20 --limit=60
```

El margen no está aquí: se sigue cambiando donde ya se cambia (`ScheduleSettings`).

**Límites que trae este diseño:** solo los pedidos (62 días, pesos que suman 100), el mínimo de 7 días de la tabla del área (decisión del 30 de noviembre, `PersonScore::AREA_MIN_DAYS`) y los de forma (`emp-N`, fechas válidas, límite mayor que 0). Ninguno más.

## 8. Registro y permisos

- Cada pedido deja una fila en `portal_requests`, como los demás: `lookupPortalPerson` (sin quien pide), `getPersonScore` y `listAreaScores` (a nombre de la persona).
- `getPersonScore` y `listAreaScores` se agregan solo a la lista de `person` en `PortalSubject::OPERATIONS`.
- Un pedido mal armado (parámetro de más o faltante) se rechaza con 422 antes de revisar la llave y no deja fila, como hoy.

## 9. Riesgos

1. **Costo del área grande.** 117 personas × 62 días ≈ 7.300 días-persona por pedido, con subconsultas por fila y la agregación de `episode_daily` del periodo. La aplicación trabaja en READ COMMITTED (`Database.php:17`), así que el riesgo no son los bloqueos compartidos (el incidente del 24 de noviembre vino de una sesión de terminal) sino la duración del pedido, la concurrencia, los procesos de PHP ocupados y la memoria. Medición (decisión del dueño, 30 de noviembre): antes de publicar, `EXPLAIN FORMAT=JSON` de la consulta real en devkeep, creando solo la tabla temporal del calendario (sin leer tablas de la base para llenarla); después de publicar, un solo pedido del Portal de 117 × 62 con su tiempo. Si va lento, se devuelven los archivos desde la copia de respaldo y se le lleva al dueño la opción B. Copiar la base fuera del servidor queda descartado.
2. **Retención.** Los días más viejos que `retention_settings.aggregate_months` no tienen datos del equipo: cuentan como no asistidos si tienen jornada. Hay que revisar en el plan si el calendario también los recorta.
3. **Atraso del día en curso.** El puntaje de hoy va unos minutos detrás (7 medidos); por eso la respuesta trae `data_through`.
4. **Las 47 personas de One sin Keeper** reciben 404 en la búsqueda hasta que existan en Keeper.
5. **El ejemplo del Portal cambia:** con margen 15, 35 minutos tarde dan 11,1 y no 10.

## 10. Pruebas

En la suite de MySQL (`tests/mysql-smoke.ps1`), un archivo nuevo de pruebas del puntaje:

- Búsqueda: persona activa, inactiva, de AZC sin firma, número inexistente (404), número mal formado (422), con `Keeper-On-Behalf` (422), fila en el registro con destino.
- Puntaje: día completo a tiempo; 10 minutos tarde con margen 15 (1); 35 minutos (0,556); 60 o más (0); límite cambiado a mitad del periodo; margen de la empresa distinto (la tolerancia lo sigue); día solo con puerta (asistido, fuera del tiempo productivo; si todos son así, productivo vacío y total escalado: 100 a tiempo, 80 tarde la mitad, con otros pesos el divisor los sigue, con pesos 0/100/0 vacío); 1 día de 20 al 100 % (24,0); faltar todo el periodo (0, no vacío); festivo y ausencia de jornada completa (no cuentan); ausencia parcial (baja J); día futuro (no cuenta); ningún día (null); pesos tomados en `mín(to, hoy)`; 63 días (422); firma y jefe (403 `subject_route`).
- Área: personas de varias firmas en la misma área, solo nombre, total y `self`, orden, inactivos fuera, persona sin área (lista vacía), otra área no aparece.
- La parte ya transcurrida de hoy no lleva prueba propia: dependería de la hora a la que corre la suite. La calcula `ActivityCalendar::workday`, la misma jornada del reporte de productividad.
- Contrato: YAML, `config/contract.json` exportado y las tres rutas en la lista blanca del Portal.
- La suite completa pasa.

## 11. Publicación

1. Se construye en `motor-1125` y se pasa a `motor-1125-devkeep` sin el código de pantallazos.
2. La migración es la 0081 en las dos ramas. `migrations/run.php` aplica en orden cada archivo pendiente sin exigir que no haya huecos, así que la 0081 entra en devkeep sin la 0080 de pantallazos, y la 0080 después.
3. Antes de publicar: medición del riesgo 1, consulta de la migración al dueño y su frase.
4. Después: vigilancia del registro y aviso a la sesión del Portal.

## 12. Respuestas para el Portal

1. **¿Cuándo en devkeep?** Cuando el plan esté construido y probado, con el visto bueno a la migración y la frase del dueño. Sin fecha comprometida.
2. **¿El horario tiene hora de entrada?** Sí: todo horario tiene hora de entrada obligatoria, y puede variar por día de la semana. 12 personas activas usan el horario por defecto de la empresa. La tolerancia es el margen de la empresa (15 minutos), no 10.
3. **¿Qué falta para unir One con Keeper?** Nada del lado de Keeper: las 220 personas activas ya tienen su número de One. Las 47 no existen en Keeper; para ver por qué, se necesitan sus números `emp-N`.
