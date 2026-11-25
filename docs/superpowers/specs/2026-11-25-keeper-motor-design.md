# Keeper como motor: especificación

**Fecha:** 25 de noviembre de 2026
**Estado:** prototipo y especificación aprobados por el dueño el 25 de noviembre, con los 4 límites, el orden de las fases y las reglas por firma en la fase 4. Sigue el plan técnico de la fase 1. No hay código de producto escrito.
**Referencia visual:** prototipo aprobado, huella MD5 `653c9f5c1ecdfeb27ff37b30bb5e84e9`. Vive fuera del repositorio porque trae cifras reales. Si esta especificación y el prototipo se contradicen, manda el prototipo, salvo en lo que diga «cambia respecto al prototipo».

## 1. Qué se construye

Keeper trae datos de los equipos, los calcula y los entrega a LawyerDesk. El panel nuevo muestra tres cosas: cómo está una persona, qué está fallando y qué se puede cambiar. Las funciones de hoy se conservan; lo que se reemplaza son las pantallas.

**Entra en este proyecto**

- 37 de las 42 pantallas de hoy, repartidas en 7 secciones: Personas, Equipos, Controles, Módulos, Configuración, Plataforma y Tu cuenta.
- Una sola cuenta para todas las empresas, con selector de empresa y de firma.
- Estado de cada módulo: de dónde viene el dato, hasta qué paso llega y qué falla.
- Controles por persona y por grupo.
- Agente 4.0.31: llamadas, valores que se cambian desde el servidor, equipos devueltos, estado físico y dominio de la página.

**No entra**

- Los 5 reportes para el cliente (Supervisor, ficha del supervisor, Productividad, Comparar sedes y Presencia). Siguen en el panel actual y pasan a LawyerDesk uno por uno, en el proyecto del Portal.
- Devoluciones de equipos desde One y outsourcing. Están dibujados, pero no autorizados.
- Alerta por llamadas largas. El dueño la descartó.
- Tickets de One en el estado del equipo. «Problemas» es solo lo que detecta Windows.

## 2. Reglas que no se negocian

1. Una lectura nunca bloquea a los equipos: sin `FOR UPDATE` en `GET` y sin recorrer `episodes` cuando alguien abre una pantalla.
2. Cada consulta nueva se mide en devkeep antes de publicarse (`EXPLAIN`, 10 segundos como máximo, lectura sin bloqueos). Si no cabe, se calcula antes y se guarda.
3. Un dato de una empresa nunca aparece en otra. Cada empresa se lee con su propio permiso y alcance.
4. Un cero nunca reemplaza a «sin datos».
5. Toda escritura pide motivo cuando afecta a una persona y queda en la auditoría con el antes y el después.
6. Bloquear y borrar un equipo se hace persona por persona. El servidor lo exige; no basta con esconder el botón.
7. Ningún despliegue, migración ni versión del agente sale sin la frase literal del dueño.
8. Los reportes actuales no cambian de lugar, de forma ni de números por este proyecto.
9. Abrir una ficha no pasa de 10 llamadas. La cuenta tiene 120 por minuto, con ráfaga de 30; pasar de ahí la frena.

## 3. Forma técnica

**Opción elegida:** el panel nuevo vive en `/motor/`, en el mismo servidor, con la misma sesión y la misma API. Son páginas sin herramientas de construcción, como el panel actual.

| Opción | A favor | En contra |
|---|---|---|
| **A. `/motor/` junto al actual (elegida)** | Misma sesión y permisos. Los dos paneles conviven. Si algo falla, se vuelve al actual sin despliegue | Dos estilos a la vez hasta terminar |
| B. Aplicación aparte en otro dominio | Separación total | Otra sesión, otros permisos de origen y otra forma de publicar. Más superficie que cuidar |
| C. Cambiar pantalla por pantalla en el lugar | Un solo panel siempre | No deja volver atrás y obliga a mezclar dos menús |

```
public/motor/index.php            entrada única: cabeceras de seguridad, menú y contenedor
public/assets/motor/ruta.js       lee la dirección (#/personas, #/p/empresa/persona...) y abre la pantalla
public/assets/motor/datos.js      todas las llamadas a la API; usa assets/api.js
public/assets/motor/piezas.js     tabla, estado, vacío, error, cargando, barra de guardar, confirmación
public/assets/motor/<pantalla>.js una por sección; cada una exporta abrir(ruta) y no conoce a las demás
public/assets/motor/motor.css     el estilo del prototipo
src/EngineApi.php                 lecturas de varias empresas (solo GET)
src/EngineHealth.php              estado de los módulos, ya calculado
src/EngineHealthWorker.php        lo calcula
config/health-cron.php            cada 10 minutos, en el minuto 7, fuera del cálculo de productividad
```

### Varias empresas a la vez

Hoy casi toda consulta es de una empresa (`X-Tenant-ID`). Solo Supervisor lee varias, con `AdminAuth::supervisorContexts()`, que arma un permiso por empresa y descarta las que la cuenta no puede ver.

- Las rutas nuevas de lectura, `/engine/...`, reutilizan ese mecanismo. Reciben `tenant_id` y `firm_id` como filtro opcional.
- En el contrato llevan la marca `x-multi-tenant: true`. Hoy la excepción está escrita por nombre para Supervisor; pasa a leerse de esa marca.
- **Solo lectura.** Toda escritura sigue siendo de una empresa con `X-Tenant-ID`. No hay ninguna escritura que cruce empresas.
- La dirección de una persona y de un equipo lleva la empresa: `#/p/{empresa}/{persona}`. Así la ficha se abre sin depender del selector.

### Estado de los módulos

Calcularlo al abrir la pantalla obligaría a recorrer registros y reportes de toda la flota. Se calcula cada 10 minutos y se guarda.

- `module_health`: una fila por empresa y módulo. Estado, equipos con dato, equipos esperados, último dato, estado de los 5 pasos (equipo, envío, recepción, cálculo, entrega) y lista de fallas.
- `module_health_devices`: una fila por empresa, módulo y equipo. Estado, motivo y último dato. De aquí sale el diagnóstico de una persona.
- Cada módulo es una función que recibe la empresa y devuelve su estado. Agregar un módulo es agregar una función, sin tocar las demás. Si un módulo falla al calcularse, los demás siguen y ese queda «no se pudo calcular», con su hora.
- Migración: `0077_module_health.sql`. Solo crea tablas nuevas.

## 4. Pantallas y de dónde sale cada dato

«Existe» quiere decir que la ruta ya está en la API.

| Pantalla | Lectura | Escritura |
|---|---|---|
| Entrar | Existe: `/auth/login`. **Cambia:** ya no se elige cliente | |
| Personas | Nueva: `/engine/companies`, `/engine/people` | |
| Ficha: actividad, días, bloques, ventanas | Existe: `/users/{id}/activity`, `/day-summary`, `/timeline`, `/windows` | |
| Ficha: alcance y quién lo decidió | Nueva: `/users/{id}/functions`, sobre `/effective-plan` y `/rules` | |
| Ficha: qué se entrega al Portal | Nueva: `/users/{id}/delivery` | |
| Ficha: equipo y protección | Existe: `/devices/{id}`, `/devices/{id}/security` | |
| Ficha: diagnóstico por módulo | Nueva: `/users/{id}/diagnosis`, desde `module_health_devices` | |
| Módulos y un módulo | Nueva: `/engine/modules`, `/engine/modules/{code}` | |
| Equipos y por aprobar | Nueva: `/engine/devices`, `/engine/enrollment-requests` | Existe: aprobar y rechazar |
| Ficha del equipo | Existe: `/devices/{id}`, `/audit/client-logs` | Existe: asignar, perdido, órdenes |
| Controles de una persona | Existe: `/users/{id}/rules` | Nueva: `PUT /users/{id}/controls` |
| Controles de un grupo | Nueva: `/controls/preview` (a cuántos afecta) | Nueva: `POST /controls/apply`, `POST /controls/refresh`. Existe: apagado programado |
| Configuración | Existe: 26 de 48 parámetros. Nueva: `/settings/catalog` | Existe por módulo; nueva para los fijos |
| Horarios, festivos y ausencias | Existe | Existe |
| Páginas por revisar | Existe: `/app-classification` | Existe |
| Plataforma | Existe en su mayoría. Nueva: `/engine/server` (respaldos y tareas) | Existe |
| Tu cuenta | Existe: `/auth/password` | Existe |

### Ficha de la persona

Es la pantalla más usada. Orden del prototipo: datos, actividad, porcentajes con su cuenta, ventanas, alcance, controles, entrega, equipo, protección, presencia, historial y diagnóstico. «Veces al frente» no se muestra. Los números de actividad son los mismos que recibe el Portal, por las mismas funciones; una prueba lo comprueba campo por campo.

Cada sección carga por separado. Si una falla, las demás se ven y esa dice qué pasó y ofrece reintentar.

### Controles

| Quién | Bloqueos | Acciones |
|---|---|---|
| Persona | Web, USB, descargas, instalar, hora, ubicación: como la empresa o su excepción | Reiniciar, apagar, bloquear, desbloquear, aplicar reglas, cambiar nombre, endurecer, borrar |
| Empresa, sede, área, firma o varias personas | Los mismos | Reiniciar, apagar y aplicar reglas. **Nunca** bloquear ni borrar |

- Antes de guardar se muestra a cuántos equipos afecta, cuántos pueden obedecer (versión del agente) y cuántas excepciones propias no cambian.
- Reglas por firma: no existen. Se agrega el alcance `firm` entre área y persona (migración `0078`, `PolicyComposer`, `EffectiveRules`).
- «Instalar programas» muestra lo que el equipo hace de verdad (bloquea, solo avisa o falla), no lo que la regla pide.

### Configuración

- Los 15 parámetros fijos se parten en dos. Los del servidor pasan a ajustes por empresa en la fase 5. Los del agente viajan en la política con 4.0.31.
- «El cliente puede cambiarlo» se guarda por parámetro y empresa. LawyerDesk lee esa lista; su pantalla la hace el proyecto del Portal.
- Cada valor dice de dónde sale: de la persona, del área, de la sede, de la empresa o de la plataforma.

## 5. Agente 4.0.31

**Decisión del 25 de noviembre:** todo sale junto en la siguiente versión.

| Parte | Qué cambia |
|---|---|
| Llamadas | Se reconocen porque un programa usa el micrófono o suena, no por la ventana al frente. Cuentan como en uso y productivas, sin límite de tiempo. No se graba ni se escucha nada |
| Valores desde el servidor | Minutos para inactivo, llamadas, entrada simulada, intervalo de ubicación y modo de instalación llegan en la política. Cada día guarda con qué valores se midió |
| Equipos devueltos | Hallar por qué no lograron conectarse en 5 minutos y corregirlo **antes** de publicar. Sin esa causa no sale la versión |
| Estado físico | Pantallas, gráfica, teclado y mouse externos, corriente, batería y su vida, actualizaciones de Windows pendientes y problemas detectados. Se envía solo si algo cambió |
| Prueba de internet | Una al día, fuera de llamadas, a una hora distinta en cada equipo |
| Dominio de la página | El navegador de la ventana al frente: solo el sitio (`app.ejemplo.com`), nunca la dirección completa ni lo que se busca. Se usa para clasificar |

**Dominios (decisión del 25 de noviembre):** un dominio que Keeper ve por primera vez entra como **productivo**. Los no productivos se marcan a mano, por empresa, y con excepción por área o cargo. WhatsApp es el ejemplo del dueño: se usa con clientes. Lo que ya estaba marcado no productivo se queda así. Mientras el agente no lea el dominio, la página sin reconocer cuenta como su navegador.

Por decidir al diseñar esta parte, antes de programarla: si se lee en ventanas privadas (propuesta: no) y si un navegador marcado no productivo a mano manda sobre el dominio (propuesta: sí; hoy solo pasa con Brave).

**Cada parte tiene su interruptor en la política, apagado al salir.** Se instala una sola versión y se enciende parte por parte, primero en el grupo piloto. Así, si una falla, se apaga sin devolver la versión.

**Orden obligatorio:** primero el servidor acepta los campos nuevos; después sale el agente. Hoy el inventario rechaza campos que no conoce, y al revés se perdería el inventario completo del equipo.

**Costo de ir todo junto:** los equipos devueltos de 4.0.30 siguen en la versión anterior hasta que la versión completa esté lista. El dueño lo aceptó («puedo esperar»).

## 6. Plan por fases

Cada fase se publica sola, con su frase, y deja algo que se puede abrir. El panel actual sigue igual hasta la fase 8.

| Fase | Qué se podrá abrir | Servidor | Base de datos |
|---|---|---|---|
| 1. Personas y ficha | Todas las empresas, buscar a alguien y ver su ficha completa, sin diagnóstico ni controles | `/engine/companies`, `/engine/people`, `/users/{id}/functions`, `/users/{id}/delivery` | Sin cambios |
| 2. Módulos | Qué falla, dónde y en qué equipos. Diagnóstico en la ficha | `EngineHealthWorker`, tarea cada 10 min | `0077` |
| 3. Equipos | Lista, por aprobar, ficha, asignar, perdido y registro | `/engine/devices`, `/engine/enrollment-requests` | Sin cambios |
| 4. Controles | Bloqueos y acciones por persona y por grupo | `/controls/*`, alcance por firma | `0078` |
| 5. Configuración | Parámetros por módulo, horarios, festivos, ausencias y páginas por revisar | `/settings/catalog`, ajustes fijos del servidor | `0079` |
| 6. Plataforma y cuenta | Empresas, estructura, versiones, entradas y salidas, cuentas, auditoría y servidor | `/engine/server` | Sin cambios |
| 7. Agente 4.0.31 | Llamadas, valores, estado físico, prueba de internet y dominio de la página | Campos nuevos primero | `0080` |
| 8. Cambio de puerta | El motor es la entrada; el panel actual queda solo con los 5 reportes | Redirecciones | Sin cambios |

La fase 7 puede ir en paralelo desde la 3: no comparte archivos con las pantallas.

**Cuándo está lista una fase**

1. Las pantallas se ven como el prototipo en Firefox, en computador y a 375 px, sin desbordes y con teclado.
2. La suite completa pasa y hay pruebas nuevas de permisos: otra empresa, otro alcance y cuenta sin permiso.
3. Cada consulta nueva está medida en devkeep, con su tiempo escrito en el plan.
4. Los números coinciden con los del panel actual para 10 personas elegidas al azar.
5. Sin errores 5xx ni equipos sin sincronizar en la hora siguiente a publicar.

## 7. Errores

| Caso | Qué se ve |
|---|---|
| La API no responde | La sección lo dice y ofrece reintentar. Los equipos siguen enviando |
| Una empresa falla y las otras no | Se muestran las otras y se nombra la que falló |
| El estado de los módulos tiene más de 30 min | Aviso con la hora del último cálculo |
| Equipo sin conexión al enviar una orden | Se avisa antes: la orden vence en 24 horas |
| Otra persona cambió lo mismo | No se pisa: se muestran los dos valores (`If-Match`, ya existe) |
| La sesión vence | Entra de nuevo y vuelve a la misma pantalla |

## 8. Límites que pone este diseño

Ninguno existe hoy. El dueño los aprobó el 25 de noviembre.

| Límite | Dónde iría | Por qué |
|---|---|---|
| Fase 1: solo entra la cuenta de plataforma | `public/motor/index.php` y marca `x-platform-only` en `/engine/*` | Las demás cuentas siguen en el panel actual hasta la fase 6 |
| 10 segundos por consulta en `/engine/*` | `EngineApi.php` | Que una pantalla lenta no ocupe los procesos del servidor |
| 50 filas por página | `EngineApi.php` | Lo mismo |
| Estado de módulos con hasta 10 min de atraso | `config/health-cron.php` | Es la frecuencia del cálculo |

## 9. Decisiones del dueño (25 de noviembre)

1. **Quién entra mientras se construye:** solo la cuenta de plataforma.
2. **Reglas por firma:** en la fase 4.
3. **Orden de las fases:** el de la tabla.
4. **Dominios:** entran productivos y los no productivos se marcan a mano (sección 5).
