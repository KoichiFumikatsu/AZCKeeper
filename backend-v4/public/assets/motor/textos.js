// Textos de los códigos cerrados que entrega la API (alcance, entrega, controles y órdenes). Un código que no esté aquí se
// muestra como «Sin detalle»: nunca rompe la pantalla ni enseña un código interno.
import { LOG_COMPONENTS } from '/assets/log-components.js';
import { codeText } from '/assets/result-codes.js';

const SIN = 'Sin detalle';
export const ALCANCE = { working: ['ok', 'Funciona'], partial: ['aviso', 'A medias'], inactive: ['espera', 'Inactivo'], failing: ['falla', 'No funciona'] };
const REGLA = { global: 'Regla de la plataforma', tenant: 'Regla de la empresa', site: 'Regla de la sede', area: 'Regla del área', user: 'Regla de la persona', device: 'Regla del equipo' };
const DECIDE = { client: 'Cliente', plan: 'Cliente y plan', person: 'Recursos Humanos', agent: 'Equipo', keeper: 'Keeper', windows: 'Windows', admin: 'Administrador', source: 'AZC One', nobody: 'Nadie' };
export const decide = f => f.decided_by === 'rule' ? `${REGLA[f.detail.rule_scope] || 'Regla'}${f.detail.rule_target ? `: ${f.detail.rule_target}` : ''}`
  : f.reason === 'pending_logoff' ? 'La persona' : DECIDE[f.decided_by] || SIN;

const regla = d => `${REGLA[d.rule_scope] || 'Regla'}${d.rule_target ? ` (${d.rule_target})` : ''}`;
const bloqueos = d => `${d.blocked} ${d.blocked === 1 ? 'bloqueo' : 'bloqueos'}${d.allowed ? ` y ${d.allowed} ${d.allowed === 1 ? 'permitido' : 'permitidos'}` : ''}`;
const MOTIVO = {
  ok: (d, t) => d.last_at ? `Último dato: ${t.cuando(d.last_at)}` : 'Activa',
  not_contracted: () => 'El cliente no la tiene contratada',
  not_in_plan: d => d.plan_name ? `El plan «${d.plan_name}» no la incluye` : 'La persona no tiene plan',
  not_monitored: () => 'La persona está excluida del monitoreo',
  no_device: () => 'Sin equipo en Keeper',
  silent: (d, t) => d.last_at ? `El equipo no envía desde ${t.cuando(d.last_at)}` : 'El equipo nunca se ha conectado',
  no_rule: () => 'Ninguna regla la enciende',
  rules_unresolved: () => 'Las reglas de esta persona chocan o les falta un dato',
  control_failed: d => `El equipo no pudo aplicarlo. ${regla(d)}`,
  control_unsupported: d => `Windows no lo acepta en este equipo. ${regla(d)}`,
  only_warns: d => `Solo avisa, no bloquea. ${regla(d)}`,
  no_report: () => 'El equipo todavía no ha dicho cómo está',
  rule_pending: () => 'El equipo todavía no recibe la última regla',
  applied: d => d.blocked ? `Aplicado en el equipo: ${bloqueos(d)}` : 'Aplicado en el equipo',
  agent_old: () => 'El agente de este equipo no la soporta',
  waiting_order: () => 'Nadie ha dado la orden',
  in_progress: d => d.last_step === undefined ? 'En curso' : `En curso, va en el paso ${d.last_step}`,
  pending_logoff: () => 'Listo; falta que la persona cierre sesión',
  recovery_required: () => 'Quedó a medias y hay que recuperarlo',
  done: d => d.last_step === undefined ? 'Completo' : `Completo, paso ${d.last_step}`,
  no_pass: () => 'La persona no ha pasado por una puerta',
  none_received: () => 'One no ha entregado ninguna',
};
export const motivo = (f, t) => MOTIVO[f.reason]?.(f.detail, t) ?? SIN;

export const ENTREGA = { delivered: ['ok', 'Se entrega'], no_data: ['aviso', 'Sin datos'], missing: ['falla', 'No llega'], not_delivered: ['espera', 'No se entrega'] };
const DATO = { activity: 'Actividad por día y porcentajes', day: 'Resumen del día en bloques', windows: 'Ventanas y sitios', timeline: 'Línea de tiempo', presence: 'Llegada y salida', device: 'Equipo', security: 'Protección del equipo', doors: 'Entradas por puerta', absences: 'Ausencias', plan: 'Plan y funciones', location: 'Ubicación', agent_log: 'Registro del agente y órdenes', returns: 'Devolución del equipo' };
export const dato = codigo => DATO[codigo] || SIN;
const DETALLE = { now: 'Al momento', every_10_min: 'Cada 10 minutos', hourly: 'Cada hora', no_device: 'No tiene equipo', silent: 'El equipo no envía', no_report: 'El equipo no ha enviado su reporte', no_pass: 'Sin pasos por puerta', none_received: 'One no ha entregado ninguna', no_route: 'No hay ruta en el Portal' };
export const detalleEntrega = x => DETALLE[x.reason] || SIN;

export const CLASE = { productive: ['p', 'Productiva'], neutral: ['n', 'Neutral'], unproductive: ['d', 'Poco productiva'], unclassified: ['s', 'Sin clasificar'], system: ['', 'Del sistema'] };
export const QUIEN = { position: 'Cargo', area: 'Área', company: 'Empresa', base: 'Base de Keeper', browser: 'Su navegador', nobody: 'Nadie' };

const CONTROL = { SessionSupervisor: 'Captura de la sesión', TamperGuard: 'Integridad del agente', Inventory: 'Inventario', Location: 'Ubicación', CommandExecutor: 'Órdenes remotas', PowerScheduler: 'Apagado programado', LocalAccountHardening: 'Endurecimiento de Windows', RestorePoint: 'Punto de restauración', InstallEnforcer: 'Instalación de programas', DeviceLock: 'Bloqueo del equipo', TimeChangeLock: 'Cambio de hora' };
export const control = id => CONTROL[id] || LOG_COMPONENTS[id] || id;
const CODIGO = { audit_not_blocking: 'Solo avisa, no bloquea', waiting_panel: 'Espera la orden del panel', pending_logoff: 'Falta cerrar sesión', disabled: 'Apagado' };
export function estadoControl(c) {
  if (c.state === 'applied') return ['ok', 'Bien', 'Aplicado'];
  if (c.state === 'failed') return ['falla', 'Falla', codeText(c.error_code) || 'El equipo no pudo aplicarlo'];
  if (c.state === 'unsupported') return ['espera', 'No aplica', 'Este equipo no lo admite'];
  const texto = CODIGO[c.error_code] || codeText(c.error_code) || 'Todavía no informa';
  return c.error_code === 'audit_not_blocking' || c.error_code === 'pending_logoff' ? ['aviso', 'Atención', texto] : ['espera', 'En espera', texto];
}
const ORDEN = { lock: 'Bloquear', unlock: 'Desbloquear', restart: 'Reiniciar', shutdown: 'Apagar', wipe: 'Borrar', refresh_policy: 'Aplicar reglas', harden: 'Endurecer', unharden: 'Revertir endurecimiento', rename_computer: 'Cambiar nombre' };
const ESTADO_ORDEN = { pending: 'por entregar', delivered: 'entregada', running: 'en curso', succeeded: 'hecha', failed: 'falló', expired: 'venció', cancelled: 'cancelada' };
export const orden = c => `${ORDEN[c.type] || SIN}: ${ESTADO_ORDEN[c.status] || SIN}`;
export const CONTRATO = { contratado: 'Contratado', retirado: 'Retirado' };
export const MONITOREO = { monitored: 'Se monitorea', excluded: 'Excluida' };
export const DIAS = ['', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
export const NO_LABORABLE = { holiday: 'Festivo', absence: 'Ausencia', no_schedule: 'Sin jornada' };

// ---- Módulos --------------------------------------------------------------------------------------------------------------
const eq = n => n === null ? '' : `${n} ${n === 1 ? 'equipo' : 'equipos'}`, av = n => n === null ? '' : `${n} avisos en 24 h`;
// Título, explicación y cuenta de cada falla. Un código que no esté aquí sale como «Sin detalle».
const FALLA = {
  capture_gap: ['La medición se corta', 'El agente descarta el tramo cuando pasan más de 30 segundos entre dos mediciones o el reloj salta. Dormir el equipo lo explica en parte; la causa completa no está investigada.', eq],
  stale: ['Conectados sin dato nuevo', 'Están en línea, pero su último resumen del día tiene más de 2 horas.', eq],
  session_capture_lost: ['La captura se cae y se reinicia sola', 'Mientras se reinicia no se mide actividad ni ventanas.', eq],
  per_app_missing: ['Falta el tiempo de llamada por aplicación', 'El agente no manda ese dato con cada ventana: solo llega el total del día. Llega con la versión 4.0.31.', () => ''],
  audit_not_blocking: ['Aplicado en modo aviso', 'La regla registra pero no bloquea. No es un error: está configurado así.', eq],
  InvalidOperationException: ['El equipo no pudo aplicarlo', 'Windows rechazó el cambio. En instalación de programas, la causa más probable es Windows Home.', eq],
  release_rolled_back: ['La actualización se devolvió', 'Instalaron la versión nueva, no lograron conectarse y volvieron a la anterior. No reintentan hasta que salga una más nueva.', eq],
  creating: ['Todavía en proceso', 'Windows está creando el punto de restauración.', eq],
  restore_point_failed: ['Windows no creó el punto', 'El equipo lo intentó en las últimas 24 horas y falló.', eq],
  time_resync_failed: ['El servicio de hora respondió con error', 'El equipo no pudo sincronizar su reloj en las últimas 24 horas.', eq],
  legacy_k3_running: ['Keeper 3 sigue corriendo', 'El programa viejo está abierto en el equipo. Keeper solo lo detecta: no lo cierra ni lo desinstala.', eq],
  missing_encryption: ['El cifrado de disco no se lee', 'El agente todavía no recoge ese dato.', eq],
  missing_serial: ['Sin número de serie', 'La BIOS del equipo no lo entrega.', eq],
  no_windows: ['Con actividad y sin ventanas', 'Llevan más de 2 horas de actividad y no ha llegado ninguna ventana.', n => `${n} ${n === 1 ? 'persona' : 'personas'}`],
  unknown_pages: ['Páginas que Keeper no reconoce', 'Cuentan como su navegador mientras el agente no lea el dominio.', n => `${n} % del tiempo en sitios de hoy`],
  unclassified: ['Programas sin clasificar', 'Nadie dijo si cuentan como productivos. Suman a focus, no a productividad.', n => `${n} % del tiempo de hoy`],
  outside: ['Puntos fuera de sede', 'Si ninguna sede tiene red ni zona configurada, todos salen así.', n => `${n} puntos en 24 h`],
  no_coordinate: ['Puntos sin coordenada', 'Windows no entregó la posición.', n => `${n} puntos en 24 h`],
  pending_logoff: ['Falta que la persona cierre sesión', 'El endurecimiento quedó listo y se completa al cerrar sesión.', eq],
  in_progress: ['En curso', 'El endurecimiento va por la mitad.', eq],
  recovery_required: ['Quedó a medias', 'El endurecimiento falló y hay que recuperarlo.', eq],
  command_failed: ['Órdenes que fallaron', 'El equipo las recibió y no pudo hacerlas.', n => `${n} en 30 días`],
  command_expired: ['Órdenes que vencieron', 'El equipo no se conectó a tiempo.', n => `${n} en 30 días`],
  cron_failed: ['El último cálculo falló', 'La tarea terminó en error.', () => ''], cron_stale: ['El cálculo está atrasado', 'Lleva más de 2 horas sin terminar bien.', () => ''], cron_never: ['Nunca se ha calculado', 'La tarea no ha corrido.', () => ''],
  sync_failed: ['La última conexión con One falló', 'Los datos nuevos no han llegado.', () => ''], sync_blocked: ['La última conexión con One se detuvo', 'Espera una revisión en Fuentes de datos.', () => ''],
  no_passes: ['Sin pasos por puerta en 24 horas', 'Puede ser un día sin gente en la oficina.', () => ''], no_source: ['Sin fuente conectada', 'Ninguna fuente entrega este dato.', () => ''],
  empty_source: ['One responde, pero la lista llega vacía', 'Quien está de vacaciones queda como si no hubiera trabajado.', () => 'Ninguna ausencia'],
  unreviewed: ['Nadie revisa los avisos', 'Están guardados y abiertos. Un aviso que nadie mira no sirve, y tampoco prueba nada contra la persona.', n => `${n} avisos`],
  empty_list: ['La lista de programas sospechosos está vacía', 'Sin lista no hay nada que detectar.', () => ''],
  no_report: ['Ningún equipo reporta', 'No ha llegado ningún reporte de este módulo.', eq], no_data_today: ['Todavía no llega dato de hoy', 'Puede ser de noche, festivo o el comienzo del día.', eq], no_notice: ['Sin avisos hoy', 'Nadie ha iniciado sesión en las últimas 24 horas.', () => ''],
  agent_old: ['El agente de estos equipos no lo reporta', 'Llega cuando se actualicen.', eq], disabled: ['Apagado por regla', 'Ninguna regla lo enciende en estos equipos.', eq], waiting_order: ['Esperan la orden', 'No están fallando: nadie ha dado la orden.', eq], waiting_panel: ['Esperan la orden', 'No están fallando: nadie ha dado la orden.', eq], unsupported: ['No aplica en estos equipos', 'El equipo no lo admite.', eq], unknown: ['El equipo no informa', 'El reporte llega, pero sin el estado de este módulo.', eq],
  no_orders: ['Sin órdenes en 30 días', 'Está listo; nadie ha enviado una.', () => ''], no_runs: ['Sin ejecuciones en 30 días', 'Está listo; no hay horarios que cumplir.', () => ''], no_alerts: ['Sin avisos abiertos', 'No hay nada por revisar.', () => ''],
  not_built: ['No existe todavía', 'Está dibujado en el diseño; falta construirlo.', () => ''],
  not_calculated: ['El servidor no pudo calcularlo', 'Falló la lectura en la última vuelta. Se intenta de nuevo en 10 minutos.', () => ''],
  not_configured: ['Falta configurar el registro de accesos', 'El servidor no sabe de qué archivo leerlo.', () => ''], log_unreadable: ['No se puede leer el registro de accesos', 'El archivo no existe o no tiene permiso.', () => ''],
};
export function falla(f) {
  const http = /^http_(\d{3})$/.exec(f.code), campo = /^missing_/.test(f.code) && !FALLA[f.code];
  const x = FALLA[f.code] || (http ? [Number(http[1]) >= 500 ? 'El servidor rechazó envíos' : 'Envíos no aceptados', Number(http[1]) >= 500 ? 'Los equipos reintentan solos, pero el dato llega tarde.' : 'Equipos con sesión vencida, retirados o con un dato que no cumple. Es normal en pocas cantidades.', n => `${n} con respuesta ${http[1]} en 10 min`] : campo ? ['Falta un dato del inventario', 'Algunos equipos no lo entregan.', eq] : null);
  return x ? [x[0], x[1], x[2](f.amount)] : [SIN, '', f.amount === null ? '' : eq(f.amount)];
}
const RAZON = { applied: 'Aplicado', audit_not_blocking: 'Solo avisa, no bloquea', no_report: 'No ha enviado su primer reporte', agent_old: 'El agente no lo reporta', unknown: 'No informa', unsupported: 'No aplica en este equipo', disabled: 'Apagado por regla', waiting_panel: 'Espera la orden', waiting_order: 'Espera la orden', done: 'Completo', pending_logoff: 'Falta cerrar sesión', in_progress: 'En curso', recovery_required: 'Requiere recuperación', creating: 'En proceso',
  none: 'Sin avisos', no_notice: 'Sin aviso hoy', first_login: 'Primer ingreso', late_login: 'Ingreso tarde', today: 'Dato de hoy', no_data_today: 'Sin dato hoy', stale: 'Dato de hace más de 2 horas', capture_gap: 'Cortes de medición', session_capture_lost: 'Caídas de la captura', complete: 'Completo', missing_serial: 'Sin número de serie', missing_encryption: 'Sin cifrado' };
/** Motivo de un equipo en un módulo, con su cantidad cuando la hay. */
export function razon(codigo, n, modulo) {
  const texto = RAZON[codigo] || (FALLA[codigo] ? FALLA[codigo][0] : codeText(codigo)) || SIN;
  if (n === null || n === undefined) return texto;
  return modulo === 'llamadas' ? `${Math.round(n / 60)} min en llamada` : modulo === 'endurecimiento' ? `${texto}, paso ${n}` : `${texto}: ${n}`;
}
// ---- Equipos ---------------------------------------------------------------------------------------------------------------
const ALERTA = {
  serial_already_enrolled: s => s.recovers
    ? (s.match_kind === 'document' ? ['Es su mismo computador', 'Aprobarlo: vuelve el mismo equipo con su historial; no se crea otro']
      : ['Este computador ya estaba inscrito', 'No escribieron cédula. Si sigue siendo suyo, apruébalo; si se lo entregaron a otra persona, escribe su cédula en «Otra persona»'])
    : !s.same_device ? ['Ya hubo un equipo con ese número de serie', 'Mira de quién era antes de aprobar']
    : s.suggested_user_id && s.same_device.user.id !== s.suggested_user_id ? ['Este computador está inscrito a nombre de otra persona', 'Confirma quién lo usa ahora antes de aprobar']
    : ['Este computador ya está inscrito', 'Mira de quién es antes de aprobar'],
  serial_handed_over: s => [`Este computador era de ${s.same_device?.user.name ?? 'otra persona'} y ahora lo pide ${s.suggested_user_name}`,
    s.moves_device ? `Aprobarlo: pasa a ${s.suggested_user_name} con su historial; lo anterior sigue siendo de ${s.same_device.user.name}`
      : 'El anterior sigue conectándose: puede ser otro computador con la misma serie. Revisar antes de aprobar'],
  duplicate_serial: () => ['Otro equipo ya tomó el puesto de ese número de serie', 'Revisar cuál es el correcto'],
  document_not_found: () => ['La cédula que escribió no existe en la empresa', 'Corregir la cédula o crear la persona'],
  document_ambiguous: () => ['La cédula es de más de una persona', 'Decir de quién es'],
  person_excluded: () => ['Esa persona no se monitorea', 'Aprobarlo solo si es una excepción'],
};
/** Por qué está detenida una solicitud y qué hacer con ella. */
export const alerta = s => s.alert === null ? ['Nadie lo ha reconocido', 'Decir de quién es'] : ALERTA[s.alert]?.(s) ?? [SIN, 'Decir de quién es'];
const APROBAR = { person_not_found: 'Nadie activo tiene esa cédula o ese correo en la empresa.', person_ambiguous: 'Más de una persona tiene esa cédula o ese correo.', feature_not_in_plan: 'El plan de esa persona no incluye órdenes remotas: aprueba sin el reinicio.' };
export const errorAprobar = (e, texto) => APROBAR[e.problem?.detail] || (e.code === 'feature_not_in_plan' ? APROBAR.feature_not_in_plan : e.code === 'agent_too_old' ? 'El agente de este equipo no muestra el aviso: aprueba sin el reinicio.' : e.status === 422 ? 'Falta la persona, o la placa no sirve como nombre de Windows.' : texto);
/** «4.0.28» es de la 4.0.17 en adelante. */
export function desde(version, minima) { const a = String(version).split('.').map(Number), b = minima.split('.').map(Number); for (let i = 0; i < 3; i++) if ((a[i] || 0) !== b[i]) return (a[i] || 0) > b[i]; return true; }
// Registro del equipo: es para soporte, así que un código que no esté aquí se muestra tal cual.
const SUCESO = {
  capture_gap: 'Estuvo suspendido o sin medir unos segundos', session_capture_lost: 'La captura de la sesión se cayó y se reinició', restore_point_created: 'Punto de restauración creado', restore_point_failed: 'Windows no creó el punto de restauración',
  first_login: 'Primer ingreso del día', late_login: 'Ingreso tarde', applied: 'Regla aplicada', audit: 'Aplicado en modo aviso, no bloquea', degraded: 'Algún control no funciona del todo', failed: 'No se pudo aplicar',
  simulated_input: 'Uso sin teclado ni mouse físicos', simulated_input_end: 'Terminó el uso sin teclado ni mouse físicos', time_settings_applied: 'Hora automática activada', time_settings_restored: 'Alguien apagó la hora automática y Keeper la volvió a encender', time_settings_failed: 'No se pudo dejar la hora automática',
  time_resynced: 'Hora corregida con el servidor de hora', time_resync_failed: 'No se pudo corregir la hora', time_set_from_server: 'Hora puesta con la del servidor de Keeper', time_set_from_server_failed: 'No se pudo poner la hora del servidor de Keeper',
  time_change_locked: 'Cambio de hora bloqueado', time_change_unlocked: 'Cambio de hora desbloqueado', time_change_lock_failed: 'No se pudo bloquear el cambio de hora', release_rolled_back: 'La actualización se devolvió', package_verified: 'Versión nueva descargada y verificada', update_applying: 'Instalando una versión nueva',
  update_launch_failed: 'Windows no dejó arrancar el instalador', update_apply_stalled: 'La actualización no terminó', legacy_k3_running: 'Keeper 3 está abierto', legacy_k3_autostart: 'Keeper 3 arranca al iniciar sesión', legacy_k3_gone: 'Keeper 3 ya no corre ni arranca',
  location_restored: 'Alguien apagó la ubicación y Keeper la volvió a encender', local_unlock: 'Desbloqueado con el PIN local', relocated: 'Se mudó a este servidor', relocation_failed: 'No pudo usar el servidor nuevo', relocation_rejected: 'Ignoró una orden de mudanza que no cumple las reglas',
};
export const parte = id => LOG_COMPONENTS[id] || CONTROL[id] || id;
export function suceso(codigo) {
  const h = /^hardening_(\w+?)_step_(\d+)/.exec(codigo), paso = h && codeText(h[1]);
  return SUCESO[codigo] || (paso ? `Endurecimiento: ${paso[0].toLowerCase()}${paso.slice(1)}, paso ${h[2]}` : codeText(codigo)) || codigo;
}
const HECHO = { notices: 'Avisos en 24 horas', accepted: 'Envíos aceptados en 10 minutos', points_24h: 'Puntos en 24 horas', passes_24h: 'Pasos en 24 horas', absences: 'Ausencias guardadas', runs_30d: 'Ejecuciones en 30 días', suspicious_idle: 'Avisos por inactividad', after_hours_pattern: 'Avisos por trabajo fuera de horario', foreign_app: 'Avisos por programa externo', remote_desktop: 'Avisos por escritorio remoto', succeeded: 'Órdenes hechas', failed: 'Órdenes que fallaron', expired: 'Órdenes vencidas', pending: 'Órdenes por entregar', delivered: 'Órdenes entregadas', cancelled: 'Órdenes canceladas', running: 'Órdenes en curso' };
const CAMPO = { cpu: 'Procesador', ram: 'Memoria', disk: 'Disco', windows: 'Edición de Windows', serial: 'Número de serie', encryption: 'Cifrado de disco' };
/** Datos sueltos del módulo para su tabla; lo que no se reconoce no se muestra. */
export function hechos(f) {
  const out = [];
  for (const [k, v] of Object.entries(f)) {
    if (k === 'versions') for (const [ver, n] of Object.entries(v)) out.push([`Agente ${ver}`, eq(n)]);
    else if (k === 'fields') for (const [c, n] of Object.entries(v)) out.push([CAMPO[c] || SIN, eq(n)]);
    else if (HECHO[k]) out.push([HECHO[k], String(v)]);
  }
  return out;
}
