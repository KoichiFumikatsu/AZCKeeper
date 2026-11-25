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
