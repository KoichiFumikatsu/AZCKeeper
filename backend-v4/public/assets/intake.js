import { api, errorMessage } from './api.js';
import { loadHardeningSettings } from './hardening-settings.js';
import { confirmBox } from './dialogs.js';
import { versionBelow } from './device-actions.js';

// Alta de equipos a escala (docs/architecture/v4-alta-equipos.md): cola de solicitudes, equipos esperados (manual
// y CSV) y claves de alta/configuracion. Todo lo que cruza por serie se aprueba solo; aqui llega lo que no cruzo.
export const intakeProbe = '/enrollments/expected-devices?limit=1';

const el = (tag, text, className) => { const n = document.createElement(tag); if (text !== undefined) n.textContent = text; if (className) n.className = className; return n; };
const when = value => value ? new Intl.DateTimeFormat('es-CO', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value)) : '—';
const rowErrors = {
  person_not_found: 'No se encontró la persona (revisa cédula o correo).', person_ambiguous: 'La cédula o el correo corresponde a más de una persona.',
  duplicate_asset: 'La placa ya está registrada en otro equipo pendiente.', duplicate_serial: 'La serie ya está registrada en otro equipo pendiente.',
  missing_identifier: 'Falta la placa o la serie (al menos una).', too_long: 'Algún valor es demasiado largo (persona 254, placa 40, serie 120).',
};
const statusNames = { pending: 'Pendiente', approved: 'Aprobada (esperando al equipo)', rejected: 'Rechazada', enrolled: 'Enrolado', cancelled: 'Cancelado' };
const matchNames = { none: 'Sin coincidencia', serial: 'Serie de un equipo esperado', document: 'Cédula declarada por el equipo', manual: 'Asignada por IT' };
const alertNames = {
  serial_already_enrolled: 'Esta serie ya pertenece a un equipo enrolado: puede ser una reinstalación o una suplantación.',
  serial_handed_over: 'Equipo entregado: la serie es de un equipo de otra persona y la cédula declarada es de quien lo pide. Si el anterior ya no se conecta, al aprobarlo pasa a esa persona con su historial.',
  duplicate_serial: 'Otro equipo ya tomó el equipo esperado con esta serie.',
  document_not_found: 'La cédula declarada no corresponde a ninguna persona activa.',
  document_ambiguous: 'La cédula declarada corresponde a más de una persona: elige a quién asignar el equipo.',
  person_excluded: 'La persona no se monitorea (directivo o dueño): apruébalo solo si es una excepción.',
};
const message = error => (error?.problem?.detail && rowErrors[error.problem.detail]) || errorMessage(error);
// Placa → nombre de Windows, igual que el servidor (DeviceIntake::computerName): ACT_0015 → ACT-0015.
export const computerName = asset => { const n = String(asset || '').toUpperCase().replace(/[^A-Z0-9-]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 15); return /^(?![0-9]+$)[A-Za-z0-9-]{1,15}$/.test(n) ? n : null; };
const RENAME_AGENT = '4.0.8', NOTICE_AGENT = '4.0.17';
// Con placa, Windows toma el nombre nuevo solo al reiniciar. Por defecto (como siempre) espera al próximo reinicio; la
// otra opción encola además el reinicio con aviso de 5 minutos al enrolar (restart_with_notice). Se deshabilita con el
// motivo si la cuenta no puede reiniciar, el cliente no tiene Comandos remotos o el agente no muestra el aviso.
function renameChoice(form, r, asset, access) {
  const box = el('fieldset', undefined, 'rename-apply'); box.append(el('legend', 'Nombre de Windows'));
  const preview = el('p', '', 'help rename-preview'); box.append(preview);
  const option = (value, text) => { const l = el('label', undefined, 'check'); const i = el('input'); i.type = 'radio'; i.name = `rename_${r.id}`; i.value = value; l.append(i, text); box.append(l); return i; };
  const later = option('later', 'Aplicar el nombre en el próximo reinicio'); later.checked = true;
  const now = option('now', 'Reiniciar con aviso para aplicarlo ya');
  const why = el('p', '', 'help rename-why'); box.append(why);
  const blocked = access && !access.platform && !access.permissions.some(p => p.code === 'equipos.reiniciar') ? 'Tu cuenta no tiene permiso para reiniciar equipos: el nombre se aplicará en el próximo reinicio.'
    : access && !(access.features || []).includes('comandos') ? 'El cliente no tiene contratada la función «Comandos remotos»: el nombre se aplicará en el próximo reinicio.'
    : versionBelow(r.agent_version, NOTICE_AGENT) ? `El agente de este equipo (${r.agent_version}) no muestra el aviso de reinicio: actualízalo a ${NOTICE_AGENT} o posterior.` : '';
  if (blocked) { now.disabled = true; why.textContent = blocked; }
  const sync = () => {
    const name = computerName(asset.value);
    box.hidden = !asset.value.trim() || versionBelow(r.agent_version, RENAME_AGENT);
    preview.textContent = name ? `El equipo pasará a llamarse ${name}.` : 'Esta placa no sirve como nombre de Windows (solo letras, números y guion, y no solo números): no se cambiará el nombre.';
    later.disabled = !name; if (!name) { now.checked = false; later.checked = true; }
    now.disabled = !!blocked || !name;
    why.textContent = blocked || (now.checked ? 'Al enrolarse, la persona verá «El equipo se reiniciará en 5 minutos por orden de IT. Guarda tu trabajo.» y luego Windows se reinicia con el nombre nuevo.' : '');
  };
  asset.addEventListener('input', sync); [later, now].forEach(x => x.addEventListener('change', sync)); sync();
  form.append(box);
  return { restart: () => !box.hidden && now.checked && !now.disabled, name: () => computerName(asset.value) };
}
const approvalError = (error, restart) => {
  if (!restart) return error;
  if (error?.code === 'feature_not_in_plan') return 'El plan de esta persona no incluye «Comandos remotos»: elige «Aplicar el nombre en el próximo reinicio».';
  if (error?.code === 'agent_too_old') return `El agente de este equipo es anterior a ${NOTICE_AGENT} y no puede mostrar el aviso: elige «Aplicar el nombre en el próximo reinicio».`;
  if (error?.status === 403 && !error?.problem?.detail) return 'Tu cuenta no tiene permiso para reiniciar equipos: elige «Aplicar el nombre en el próximo reinicio».';
  if (error?.status === 422) return 'La placa no sirve como nombre de Windows: corrígela o elige «Aplicar el nombre en el próximo reinicio».';
  return error;
};
// Error junto a la fila que falló, anunciado como alerta (revisión UX M11).
const alertText = text => { const n = el('p', text, 'error-message'); n.setAttribute('role', 'alert'); return n; };
const inlineError = text => { const n = el('span', text, 'error-message'); n.setAttribute('role', 'alert'); return n; };

function section(parent, title, help) {
  const s = el('section', undefined, 'work-surface'); s.append(el('h2', title));
  if (help) s.append(el('p', help, 'help'));
  parent.append(s); return s;
}
function field(form, text, name, { type = 'text', placeholder = '', required = false, max } = {}) {
  const label = el('label', text); const input = el('input'); input.name = name; input.type = type;
  if (placeholder) input.placeholder = placeholder; if (required) input.required = true; if (max) input.maxLength = max;
  label.append(input); form.append(label); return input;
}
function feedback(parent) {
  const ok = el('p', '', 'help'); ok.setAttribute('role', 'status');
  const bad = el('p', '', 'error-message'); bad.setAttribute('role', 'alert'); bad.hidden = true;
  parent.append(ok, bad);
  return { ok: text => { ok.textContent = text; bad.hidden = true; }, fail: error => { bad.textContent = typeof error === 'string' ? error : message(error); bad.hidden = false; ok.textContent = ''; }, clear: () => { ok.textContent = ''; bad.hidden = true; } };
}
function table(parent, caption, headers) {
  const region = el('div', undefined, 'table-region'); region.tabIndex = 0; region.setAttribute('role', 'region'); region.setAttribute('aria-label', caption);
  const t = el('table'); t.append(el('caption', caption));
  const head = el('thead'); const tr = el('tr'); headers.forEach(h => { const th = el('th', h); th.scope = 'col'; tr.append(th); }); head.append(tr);
  const body = el('tbody'); t.append(head, body); region.append(t); parent.append(region); return body;
}
function select(parent, text, options, value) {
  const label = el('label', text); const s = el('select');
  Object.entries(options).forEach(([v, name]) => { const o = el('option', name); o.value = v; s.append(o); }); s.value = value; label.append(s); parent.append(label); return s;
}

// CSV del area de IT: separador , o ;, encabezados flexibles (cedula/documento/correo/persona, placa/activo, serie/serial).
export function parseCsv(text) {
  const lines = text.replace(/^﻿/, '').split(/\r?\n/).filter(line => line.trim() !== '');
  if (!lines.length) return { rows: [], problem: 'El archivo está vacío.' };
  const separator = (lines[0].match(/;/g) || []).length > (lines[0].match(/,/g) || []).length ? ';' : ',';
  const split = line => {
    const cells = []; let cell = ''; let quoted = false;
    for (let i = 0; i < line.length; i++) {
      const c = line[i];
      if (quoted) { if (c === '"' && line[i + 1] === '"') { cell += '"'; i++; } else if (c === '"') quoted = false; else cell += c; }
      else if (c === '"') quoted = true; else if (c === separator) { cells.push(cell); cell = ''; } else cell += c;
    }
    cells.push(cell); return cells.map(x => x.trim());
  };
  const plain = value => value.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const header = split(lines[0]).map(plain);
  const find = names => header.findIndex(h => names.some(n => h === n || h.includes(n)));
  const person = find(['cedula', 'documento', 'correo', 'email', 'persona', 'usuario']);
  const asset = find(['placa', 'activo', 'asset']);
  const serial = find(['serie', 'serial']);
  if (person < 0 || (asset < 0 && serial < 0)) return { rows: [], problem: 'El encabezado debe tener una columna de persona (cédula o correo) y al menos una de placa o serie.' };
  const rows = []; const invalid = [];
  lines.slice(1).forEach((line, index) => {
    const cells = split(line);
    const row = { person: cells[person] || '', asset_code: asset >= 0 && cells[asset] ? cells[asset] : null, serial_number: serial >= 0 && cells[serial] ? cells[serial] : null };
    // Un valor fuera de limite haria fallar el lote entero en la API: se informa aqui y la fila no se envia.
    if (row.person.length > 254 || (row.asset_code?.length ?? 0) > 40 || (row.serial_number?.length ?? 0) > 120) invalid.push(index + 2);
    else rows.push({ ...row, line: index + 2 });
  });
  return { rows, invalid, problem: rows.length || invalid.length ? null : 'El archivo solo tiene el encabezado.' };
}

// Pestañas de Registrar equipos (fase 4, F12): Instalar va primero; Solicitudes, Equipos esperados y Configuración
// quedan a un clic. La pestaña elegida va en ?tab= (se conserva ?pm= de Puesta en marcha) y sobrevive a «Actualizar».
const ALTA_TABS = [['instalar', 'Instalar'], ['solicitudes', 'Solicitudes'], ['esperados', 'Equipos esperados'], ['configuracion', 'Configuración']];
function altaTabs(content) {
  const bar = el('div', undefined, 'tabs alta-tabs'); bar.setAttribute('role', 'tablist'); bar.setAttribute('aria-label', 'Registrar equipos');
  content.append(bar);
  const about = el('details', undefined, 'intake-about');
  about.append(el('summary', '¿Qué es esto?'), el('p', 'Es la puerta de entrada de los computadores a Keeper. Cuando instalas Keeper en un equipo, el equipo pide permiso para empezar a reportar. Según las reglas de aprobación de la empresa se aprueba solo o queda en Solicitudes para que decidas a qué persona pertenece.'),
    el('p', 'Para no aprobar uno por uno: carga antes la lista de "equipos esperados" (persona + placa + número de serie). Si un equipo que se instala coincide con uno esperado, se asigna solo. También puedes dejar que la persona escriba su cédula al instalar.'));
  content.append(about);
  const views = new Map(); let current = null;
  for (const [key, label] of ALTA_TABS) {
    const button = el('button', label); button.type = 'button'; button.id = `alta-tab-${key}`; button.dataset.key = key;
    button.setAttribute('role', 'tab'); button.setAttribute('aria-controls', `alta-panel-${key}`); button.setAttribute('aria-selected', 'false'); button.tabIndex = -1;
    const count = el('span', '', 'tab-count'); count.hidden = true; button.append(' ', count);
    const panel = el('div', undefined, 'alta-panel'); panel.id = `alta-panel-${key}`; panel.setAttribute('role', 'tabpanel'); panel.setAttribute('aria-labelledby', button.id); panel.hidden = true;
    bar.append(button); content.append(panel); views.set(key, { button, panel, count });
    button.addEventListener('click', () => show(key));
  }
  function show(key, { focus = false } = {}) {
    if (!views.has(key)) return;
    current = key;
    for (const [k, v] of views) { const on = k === key; v.button.setAttribute('aria-selected', String(on)); v.button.tabIndex = on ? 0 : -1; v.panel.hidden = !on; }
    const url = new URL(location.href); url.searchParams.set('tab', key); history.replaceState(history.state, '', url.pathname + url.search + url.hash);
    if (focus) views.get(key).button.focus();
  }
  bar.addEventListener('keydown', event => {
    const keys = [...views.keys()]; const i = keys.indexOf(current); let next = null;
    if (event.key === 'ArrowRight') next = keys[(i + 1) % keys.length]; else if (event.key === 'ArrowLeft') next = keys[(i + keys.length - 1) % keys.length];
    else if (event.key === 'Home') next = keys[0]; else if (event.key === 'End') next = keys[keys.length - 1];
    if (next) { event.preventDefault(); show(next, { focus: true }); }
  });
  return {
    panel: key => views.get(key).panel, show, has: key => views.has(key), current: () => current,
    count(key, text) { const v = views.get(key); if (!v) return; v.count.textContent = text || ''; v.count.hidden = !text; },
    drop(key) { const v = views.get(key); if (!v) return; v.button.remove(); v.panel.remove(); views.delete(key); bar.hidden = views.size < 2; },
  };
}

export async function intake({ tenant, content, tab = null }) {
  content.replaceChildren();
  const tabs = altaTabs(content);
  const rerender = () => intake({ tenant, content, tab: tabs.current() });
  const wanted = tab || new URLSearchParams(location.search).get('tab');
  let fullScope = true; let queue = null;
  try { queue = await requests(tabs.panel('solicitudes'), tenant, { count: text => tabs.count('solicitudes', text) }); }
  catch (error) { if (error.status === 403) { fullScope = false; tabs.drop('solicitudes'); } else throw error; }
  await expected(tabs.panel('esperados'), tenant, { count: text => tabs.count('esperados', text) });
  if (fullScope) {
    const hooks = {};
    const keys = await keysAndSettings(tabs.panel('configuracion'), tenant, rerender, hooks);
    installer(tabs.panel('instalar'), tenant, keys, await protection(tenant), { tabs, queue, hooks });
  } else { tabs.drop('instalar'); tabs.drop('configuracion'); }
  // Primario según el estado: con equipos esperando decisión se abre Solicitudes; si no, Instalar.
  tabs.show(tabs.has(wanted) ? wanted : queue?.pending() ? 'solicitudes' : tabs.has('instalar') ? 'instalar' : 'esperados');
}

// Antes de instalar (fase 4, F8): modo de endurecimiento y cuenta de IT. Solo se leen (la contraseña nunca se revela).
// na = endurecimiento no contratado; denied = la cuenta no puede leerlo; error = no se pudo consultar.
async function protection(tenant) {
  let access;
  try { access = await api('GET', '/me/access', { tenant }); } catch (error) { return { kind: 'error', error }; }
  if (!(access.features || []).includes('endurecimiento')) return { kind: 'na' };
  try { const settings = await loadHardeningSettings(tenant); return settings ? { kind: 'ok', settings } : { kind: 'denied' }; }
  catch (error) { return { kind: 'error', error }; }
}
function protectionNotice(parent, state) {
  if (state.kind === 'na') return;
  const settingsLink = (text, hash = '') => { const a = el('a', text); a.href = '/ajustes.php' + hash; return a; };
  if (state.kind === 'denied') { parent.append(el('p', 'No se pudo revisar el modo de endurecimiento ni la cuenta de IT: tu cuenta no tiene permiso para verlos.', 'help')); return; }
  if (state.kind === 'error') { parent.append(alertText(`No se pudo revisar el endurecimiento antes de instalar: ${message(state.error)}`)); return; }
  const s = state.settings;
  if (s.hardening_mode === 'auto') {
    const n = el('div', undefined, 'notice install-warning'); n.setAttribute('role', 'note');
    n.append(el('strong', 'Endurecimiento automático activo'),
      el('p', `Al instalar Keeper, cada equipo se endurece solo: sus cuentas administradoras pasan a usuario estándar y solo la cuenta de IT${s.configured ? ` (${s.admin_name})` : ''} conserva la administración. Para el primer equipo se recomienda «desde el panel».`));
    if (!s.configured) n.append(el('p', 'Además la cuenta de IT no tiene contraseña: configúrala antes de instalar.'));
    const p = el('p'); p.append(settingsLink('Revisar en Ajustes del cliente › Seguridad de los equipos', '#seguridad-de-los-equipos')); n.append(p);
    parent.append(n); return;
  }
  if (!s.configured) {
    const n = el('div', undefined, 'notice install-warning'); n.setAttribute('role', 'note');
    n.append(el('strong', 'Cuenta de IT sin configurar'), el('p', 'Puedes instalar y monitorear, pero no endurecer equipos hasta definir la cuenta de IT y su contraseña.'));
    const p = el('p'); p.append(settingsLink('Configurarla en Ajustes del cliente')); n.append(p);
    parent.append(n); return;
  }
  parent.append(el('p', `Endurecimiento: desde el panel, equipo por equipo · cuenta de IT ${s.admin_name} configurada.`, 'help install-protection'));
}

// Frase que respeta las reglas de aprobación del cliente (enrollment_settings): no promete «pendiente» si se aprueba solo.
export function approvalNote(rules) {
  const auto = [rules?.auto_approve_serial_match && 'los equipos cuya serie coincide con un equipo esperado', rules?.self_identify_auto_confirm && 'los que declaran la cédula de una persona'].filter(Boolean);
  return auto.length
    ? `El registro seguirá las reglas de aprobación de este cliente: ${auto.join(' y ')} se aprueban solos; el resto queda en Solicitudes de alta hasta que lo apruebes.`
    : 'El registro seguirá las reglas de aprobación de este cliente: ningún equipo se aprueba solo, cada uno queda en Solicitudes de alta hasta que lo apruebes.';
}

function installer(parent, tenant, keys, guard = { kind: 'na' }, { tabs = null, queue = null, hooks = {} } = {}) {
  const s = section(parent, 'Instalar Keeper en los equipos');
  protectionNotice(s, guard);
  // Aprobación vigente (resumen de Configuración, sin cambiarla) y equipos que ya esperan una decisión.
  const approval = el('p', '', 'help install-approval'); s.append(approval);
  const drawApproval = rules => {
    approval.replaceChildren(approvalNote(rules));
    if (tabs?.has('configuracion')) { const b = el('button', 'Ver reglas de aprobación', 'link-button'); b.type = 'button'; b.addEventListener('click', () => tabs.show('configuracion', { focus: true })); approval.append(' ', b); }
  };
  drawApproval(keys.rules()); hooks.rules = drawApproval;
  const waiting = queue?.pending();
  if (waiting && tabs?.has('solicitudes')) {
    const n = el('div', undefined, 'notice install-waiting'); n.setAttribute('role', 'note');
    n.append(el('p', `${waiting === '100+' ? 'Más de 100 equipos esperan' : `${waiting} equipo${waiting === '1' ? ' espera' : 's esperan'}`} tu decisión en Solicitudes: ya instalaron Keeper y no cruzaron con un equipo esperado.`));
    const go = el('button', 'Revisar solicitudes'); go.type = 'button'; go.addEventListener('click', () => { queue.show('pending'); tabs.show('solicitudes', { focus: true }); });
    n.append(go); s.append(n);
  }
  const steps = el('ol', undefined, 'next-steps');
  [['Prepara a las personas', 'Registra los equipos esperados (persona + serie) o pide la cédula al instalar: así el alta se asigna sola.'],
    ['Descarga el instalador', 'Es el paquete de esta empresa.'],
    ['Ejecútalo en cada equipo Windows', 'Descargarlo no instala nada: falta ejecutarlo en cada equipo.'],
    ['Comprueba el registro', 'Cuando el equipo se conecta aparece en Solicitudes de alta o, si cruzó con uno esperado, en Equipos esperados como enrolado.']]
    .forEach(([title, help]) => { const li = el('li'); li.append(el('strong', title), el('small', help, 'help')); steps.append(li); });
  s.append(steps);
  const form = el('form', undefined, 'toolbar'); form.noValidate = true;
  const password = field(form, 'Tu contraseña (confirmación)', 'password', { type: 'password', required: true });
  password.autocomplete = 'current-password';
  const download = el('button', 'Descargar instalador', 'primary'); download.type = 'submit'; form.append(download); s.append(form);
  s.append(el('p', 'Cada descarga crea una clave de registro nueva dentro del paquete. Trátalo como secreto: quien lo tenga puede pedir el alta de un equipo. Para invalidarlo, revoca su clave en «Claves de alta» (pestaña Configuración).', 'help'));
  const fb = feedback(s);
  const result = el('div'); result.setAttribute('role', 'status'); s.append(result);
  // Después de descargar (F12): el primario pasa a «Comprobar registro» y una nueva descarga queda como secundaria.
  const follow = el('div', undefined, 'install-follow'); follow.hidden = true; s.append(follow);
  const check = el('button', 'Comprobar registro', 'primary'); check.type = 'button';
  const checked = el('div', undefined, 'install-checked'); checked.setAttribute('aria-live', 'polite');
  follow.append(el('h3', 'Paquete descargado. Falta ejecutarlo en Windows.'), el('p', 'Cuando el equipo ejecute el instalador y se conecte, comprueba aquí si quedó registrado o si espera tu aprobación.', 'help'), check, checked);
  const afterDownload = () => {
    follow.hidden = false; download.classList.remove('primary'); download.textContent = 'Descargar instalador otra vez';
    if (!s.querySelector('.install-again')) form.after(el('p', 'Otra descarga crea otra clave de registro nueva; la anterior sigue activa hasta que la revoques.', 'help install-again'));
  };
  check.addEventListener('click', async () => {
    check.disabled = true; checked.replaceChildren(el('p', 'Comprobando…', 'help'));
    try {
      const read = status => api('GET', `/enrollments/requests?status=${status}&limit=100`, { tenant });
      const [pending, approved, enrolled, matched] = await Promise.all([read('pending'), read('approved'), read('enrolled'), api('GET', '/enrollments/expected-devices?status=enrolled&limit=100', { tenant })]);
      const n = r => `${r.data.length}${r.next_offset !== null && r.next_offset !== undefined ? '+' : ''}`;
      const clock = new Intl.DateTimeFormat('es-CO', { timeStyle: 'short' }).format(new Date()).replace(/\.$/, '');
      const ul = el('ul', undefined, 'install-check-list');
      const line = (text, action) => { const li = el('li', text); if (action) li.append(' ', action); ul.append(li); };
      const toRequests = (text, status) => { if (!tabs?.has('solicitudes') || !queue) return null; const b = el('button', text, 'link-button'); b.type = 'button'; b.addEventListener('click', () => { queue.show(status); tabs.show('solicitudes', { focus: true }); }); return b; };
      line(`Esperan tu decisión: ${n(pending)}`, pending.data.length ? toRequests('Revisar', 'pending') : null);
      line(`Aprobadas, esperando conexión: ${n(approved)}`, approved.data.length ? toRequests('Ver seguimiento', 'approved') : null);
      line(`Registradas por solicitud: ${n(enrolled)}`, enrolled.data.length ? toRequests('Ver', 'enrolled') : null);
      const devices = el('a', 'Ver Equipos'); devices.href = '/equipos.php';
      line(`Registradas solas por coincidir con un equipo esperado: ${n(matched)}`, devices);
      checked.replaceChildren(el('p', `Comprobado a las ${clock}. Aprobada no es registrada: el equipo se registra al conectarse.`, 'help'), ul);
      if (!pending.data.length && !approved.data.length && !enrolled.data.length && !matched.data.length) checked.append(el('p', 'Aún no aparece ningún equipo: falta ejecutar el instalador o el equipo todavía no se conecta. Vuelve a comprobar en unos minutos.', 'help'));
    } catch (error) { checked.replaceChildren(alertText(message(error))); }
    finally { check.disabled = false; }
  });
  // El servidor crea una clave nueva y la mete en installation.json del paquete publicado.
  form.addEventListener('submit', async event => {
    event.preventDefault(); fb.clear(); result.replaceChildren();
    if (!password.value) { fb.fail('Escribe tu contraseña para confirmar.'); return; }
    if (guard.kind === 'ok' && guard.settings.hardening_mode === 'auto'
      && !await confirmBox({ title: 'Endurecimiento automático', message: 'El endurecimiento está en modo automático: los equipos donde se instale este paquete se endurecerán solos. ¿Descargar igualmente?', okText: 'Descargar igualmente' })) return;
    download.disabled = true;
    let keyId = null, delivered = false;
    try {
      await api('POST', '/auth/reauth', { tenant, body: { password: password.value } });
      password.value = '';
      const response = await api('POST', '/enrollments/keys/installer', { tenant, raw: true });
      keyId = response.headers.get('X-Enrollment-Key-Id');
      const name = (response.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/)?.[1] || 'AZCKeeper-instalador.zip';
      const url = URL.createObjectURL(await response.blob());
      const a = el('a'); a.href = url; a.download = name; document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 60000);
      delivered = true;
      let hint = null;
      try { hint = (await keys.refresh()).find(k => k.id === keyId)?.hint || null; } catch { /* la lista se actualiza al recargar */ }
      // Éxito persistente: queda visible hasta la próxima descarga, aunque se actualice la lista de claves.
      const done = el('div', undefined, 'notice');
      done.append(el('strong', `Instalador descargado: ${name}`),
        el('p', `Trae la clave de registro nueva${hint ? ` kek_${hint}…` : ''}, ya visible en «Claves de alta». Siguiente paso: ejecútalo en cada equipo Windows.`),
        el('p', approvalNote(keys.rules())));
      result.append(done); afterDownload();
    } catch (error) {
      password.value = '';
      // La respuesta llegó pero el archivo no: esa clave nunca se entregó, se revoca (mejor esfuerzo).
      if (keyId && !delivered) {
        try { await api('DELETE', `/enrollments/keys/${keyId}`, { tenant }); await keys.refresh(); } catch { /* queda visible en la lista para revocarla a mano */ }
      }
      fb.fail(error?.problem?.detail === 'installer_unavailable' ? 'No hay un instalador publicado en el servidor.' : error);
    } finally { download.disabled = false; }
  });
}

// «Cargar 100 más» (fase 4, F9): las listas de alta pasan de 100 filas sin perder las ya mostradas.
function morePager(parent) {
  const box = el('div', undefined, 'toolbar list-more'); box.hidden = true;
  const info = el('p', '', 'help'); info.setAttribute('role', 'status');
  const more = el('button', 'Cargar 100 más'); more.type = 'button';
  const error = el('p', '', 'error-message'); error.hidden = true; error.setAttribute('role', 'alert');
  box.append(info, more); parent.append(box, error);
  let shown = 0; let handler = null;
  const pager = {
    next: null,
    reset() { shown = 0; pager.next = null; box.hidden = true; error.hidden = true; },
    update(result, noun) {
      shown += result.data.length; pager.next = result.next_offset ?? null;
      box.hidden = shown === 0; more.hidden = pager.next === null;
      info.textContent = pager.next === null ? `${shown} ${noun} en total.` : `Se muestran ${shown} ${noun}; hay más.`;
    },
    onMore(fn) { handler = fn; },
  };
  more.addEventListener('click', async () => {
    more.disabled = true; error.hidden = true;
    try { await handler?.(); } catch (e) { error.textContent = message(e); error.hidden = false; } finally { more.disabled = false; }
  });
  return pager;
}

async function requests(content, tenant, { count = () => {} } = {}) {
  const box = el('div'); content.append(box);
  const s = section(box, 'Solicitudes de alta', 'Equipos que se instalaron y no cruzaron con un equipo esperado. Aprueba escribiendo la cédula o el correo de la persona; la placa es opcional.');
  const filter = el('div', undefined, 'toolbar'); s.append(filter);
  const status = select(filter, 'Mostrar', { pending: 'Pendientes', approved: 'Aprobadas sin enrolar', enrolled: 'Enroladas', rejected: 'Rechazadas' }, 'pending');
  // Resultado de la última decisión fuera de la tabla: recargarla o cambiar el filtro ya no lo borra. Tras aprobar,
  // «Ver seguimiento» muestra las aprobadas que esperan la conexión del equipo (aprobada no es registrada).
  const decision = feedback(s);
  const follow = el('button', 'Ver seguimiento', 'link-button decision-follow'); follow.type = 'button'; follow.hidden = true; s.append(follow);
  follow.addEventListener('click', () => { status.value = 'approved'; load().catch(error => { holder.replaceChildren(alertText(message(error))); }); });
  const holder = el('div'); s.append(holder);
  const pager = morePager(s);
  let body = null; let pending = '';
  const access = await api('GET', '/me/access', { tenant }).catch(() => null);
  async function load(append = false) {
    const result = await api('GET', `/enrollments/requests?status=${status.value}&limit=100${append ? `&offset=${pager.next}` : ''}`, { tenant });
    if (!append) { holder.replaceChildren(); body = null; pager.reset(); }
    if (!append && status.value === 'pending') { pending = result.data.length ? `${result.data.length}${result.next_offset !== null && result.next_offset !== undefined ? '+' : ''}` : ''; count(pending); }
    if (!append && !result.data.length) {
      const empty = el('p', status.value === 'pending' ? 'No hay equipos esperando aprobación.' : 'No hay solicitudes en este estado.', 'empty-state');
      // Sin solicitudes no significa sin instalaciones: pudieron aprobarse solas.
      if (status.value === 'pending') empty.append(' ', el('small', 'Los equipos que coinciden con un equipo esperado o que se aprueban solos no pasan por aquí: revísalos en Equipos.'));
      holder.append(empty); return;
    }
    body ??= table(holder, 'Solicitudes de alta', ['Equipo', 'Serie', 'Coincidencia', 'Persona', 'Última vez', status.value === 'pending' ? 'Decisión' : 'Estado']);
    result.data.forEach(r => {
      const tr = el('tr');
      const hostCell = el('td'); hostCell.append(el('strong', r.hostname), el('br'), el('small', `Agente ${r.agent_version}`)); tr.append(hostCell);
      tr.append(el('td', r.serial_number || 'Sin serie'));
      const match = el('td', matchNames[r.match_kind] || r.match_kind);
      if (r.alert) { match.append(el('br'), el('small', alertNames[r.alert] || r.alert, 'metric-error')); }
      if (r.claimed_document) { match.append(el('br'), el('small', `Cédula declarada: ${r.claimed_document}`)); }
      tr.append(match);
      tr.append(el('td', r.user_name || (r.suggested_user_name ? `Sugerida: ${r.suggested_user_name}` : '—')));
      tr.append(el('td', when(r.last_seen_at)));
      const action = el('td');
      if (r.status === 'pending') {
        const form = el('form', undefined, 'toolbar'); form.noValidate = true;
        const person = field(form, 'Cédula o correo', 'person', { placeholder: r.suggested_user_name ? 'Vacío = la sugerida' : '1020304050', max: 254 });
        const asset = field(form, 'Placa (opcional)', 'asset', { placeholder: 'ACT_0015', max: 40 });
        if (r.asset_code) asset.value = r.asset_code;
        const approve = el('button', 'Aprobar', 'primary'); approve.type = 'submit';
        const reject = el('button', 'Rechazar'); reject.type = 'button';
        const choice = renameChoice(form, r, asset, access);
        form.append(approve, reject); action.append(form);
        const fb = feedback(action);
        form.addEventListener('submit', async event => {
          event.preventDefault(); fb.clear();
          if (!person.value.trim() && !r.suggested_user_id) { fb.fail('Escribe la cédula o el correo de la persona a la que pertenece el equipo.'); return; }
          approve.disabled = true;
          // restart_with_notice solo cuando se elige: sin el campo la API se comporta como siempre.
          const restart = choice.restart(); const name = choice.name();
          try {
            await api('POST', `/enrollments/requests/${r.id}/approve`, { tenant, body: { person: person.value.trim() || null, asset_code: asset.value.trim() || null, ...(restart ? { restart_with_notice: true } : {}) } });
            const renamed = name && asset.value.trim() && !versionBelow(r.agent_version, RENAME_AGENT)
              ? (restart ? ` Al enrolarse pasa a llamarse ${name}: se reinicia con aviso de 5 minutos.` : ` Pasará a llamarse ${name} en su próximo reinicio.`) : '';
            decision.ok(`${r.hostname}: aprobada, esperando conexión. El equipo se enrola en su próximo reintento (unos minutos); mientras tanto aparece en «Aprobadas sin enrolar».${renamed}`); follow.hidden = false; await load();
          } catch (error) { fb.fail(approvalError(error, restart)); } finally { approve.disabled = false; }
        });
        reject.addEventListener('click', async () => {
          if (!await confirmBox({ title: 'Rechazar alta', message: `¿Rechazar el alta de ${r.hostname}? El equipo no quedará gestionado por Keeper.`, okText: 'Rechazar alta', danger: true })) return;
          reject.disabled = true;
          try { await api('POST', `/enrollments/requests/${r.id}/reject`, { tenant }); decision.ok(`${r.hostname}: alta rechazada. Aparece en «Rechazadas».`); follow.hidden = true; await load(); }
          catch (error) { fb.fail(error); reject.disabled = false; }
        });
      } else {
        action.append(el('span', statusNames[r.status] || r.status));
        if (r.asset_code) action.append(el('br'), el('small', `Placa ${r.asset_code}`));
        if (r.restart_with_notice && r.status === 'approved') action.append(el('br'), el('small', 'Al enrolarse se reinicia con aviso de 5 minutos para aplicar el nombre.', 'rename-note'));
        if (r.device_id) { const a = el('a', 'Ver equipo'); a.href = `/equipo.php?id=${encodeURIComponent(r.device_id)}`; action.append(el('br'), a); }
      }
      tr.append(action); body.append(tr);
    });
    pager.update(result, 'solicitudes');
  }
  pager.onMore(() => load(true));
  const reload = () => load().catch(error => { holder.replaceChildren(alertText(message(error))); });
  status.addEventListener('change', reload);
  await load();
  return { pending: () => pending, show: value => { status.value = value; reload(); } };
}

async function expected(content, tenant, { count = () => {} } = {}) {
  const s = section(content, 'Equipos esperados', 'Registra a quién pertenece cada equipo antes de instalarlo. La serie es la del fabricante (etiqueta del equipo o BIOS); con ella el alta es automática si la regla de aprobación por serie está activa. La placa sola se guarda, pero no basta para asignar el equipo solo.');
  const form = el('form', undefined, 'toolbar'); form.noValidate = true;
  const person = field(form, 'Cédula o correo de la persona', 'person', { required: true, max: 254 });
  const asset = field(form, 'Placa', 'asset', { placeholder: 'ACT_0015', max: 40 });
  const serial = field(form, 'Serie del fabricante', 'serial', { placeholder: 'PF3ABC12', max: 120 });
  const add = el('button', 'Registrar equipo', 'primary'); add.type = 'submit'; form.append(add); s.append(form);
  const missing = el('p', '¿La persona aún no existe? ', 'help'); const newPerson = el('a', 'Créala en Personas'); newPerson.href = '/miembro.php?nueva=1';
  missing.append(newPerson, ' y vuelve aquí para registrar su equipo.'); s.append(missing);
  const fb = feedback(s);
  form.addEventListener('submit', async event => {
    event.preventDefault(); fb.clear();
    if (!person.value.trim()) { fb.fail('Escribe la cédula o el correo de la persona.'); return; }
    if (!asset.value.trim() && !serial.value.trim()) { fb.fail(rowErrors.missing_identifier); return; }
    add.disabled = true;
    try {
      await api('POST', '/enrollments/expected-devices', { tenant, body: { person: person.value.trim(), asset_code: asset.value.trim() || null, serial_number: serial.value.trim() || null } });
      form.reset(); fb.ok('Equipo registrado.'); await load();
    } catch (error) { fb.fail(error); } finally { add.disabled = false; }
  });

  // CSV de equipos (F12): separado del CSV de Personas; no crea personas y tiene sus propias columnas y errores.
  const csv = el('details', undefined, 'devices-csv'); csv.append(el('summary', 'Importar CSV de equipos esperados'));
  const scopeNote = el('p', 'Este CSV es solo de equipos: no crea personas. Cada fila apunta a una persona que ya existe en Keeper (por cédula o correo). Para cargar personas usa ', 'help');
  const peopleCsv = el('a', 'Personas › Importar desde CSV'); peopleCsv.href = '/usuarios.php'; scopeNote.append(peopleCsv, '.'); csv.append(scopeNote);
  csv.append(el('p', 'Columnas: cédula (o correo), placa, serie. Separador coma o punto y coma. Primera fila = encabezados. Las filas con error se informan y el resto se carga.', 'help'));
  const sample = 'cedula;placa;serie\n1020304050;ACT_0015;PF3ABC12\n1098765432;ACT_0016;';
  const example = el('pre', sample); csv.append(example);
  const template = el('button', 'Descargar plantilla de equipos'); template.type = 'button'; csv.append(template);
  template.addEventListener('click', () => {
    const a = el('a'); a.href = URL.createObjectURL(new Blob(['﻿' + sample.replace(/\n/g, '\r\n') + '\r\n'], { type: 'text/csv;charset=utf-8' })); a.download = 'plantilla-equipos-esperados.csv';
    document.body.append(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 60000);
  });
  const fileLabel = el('label', 'Archivo CSV'); const file = el('input'); file.type = 'file'; file.accept = '.csv,text/csv'; fileLabel.append(file); csv.append(fileLabel);
  const upload = el('button', 'Cargar archivo', 'primary'); upload.type = 'button'; upload.disabled = true; csv.append(upload);
  const csvFb = feedback(csv); const errorsList = el('ul'); csv.append(errorsList); s.append(csv);
  let parsed = null;
  file.addEventListener('change', async () => {
    csvFb.clear(); errorsList.replaceChildren(); parsed = null; upload.disabled = true;
    const f = file.files?.[0]; if (!f) return;
    if (f.size > 2 * 1024 * 1024) { csvFb.fail('El archivo supera 2 MB.'); return; }
    parsed = parseCsv(await f.text());
    if (parsed.problem) { csvFb.fail(parsed.problem); parsed = null; return; }
    csvFb.ok(`${parsed.rows.length} filas listas para cargar${parsed.invalid.length ? `; ${parsed.invalid.length} filas con valores demasiado largos no se enviarán (${parsed.invalid.slice(0, 20).join(', ')})` : ''}.`);
    upload.disabled = !parsed.rows.length;
  });
  upload.addEventListener('click', async () => {
    if (!parsed) return; upload.disabled = true; errorsList.replaceChildren();
    let created = 0; const errors = [];
    try {
      for (let start = 0; start < parsed.rows.length; start += 2000) {
        const slice = parsed.rows.slice(start, start + 2000);
        const chunk = slice.map(r => ({ person: r.person || '-', asset_code: r.asset_code, serial_number: r.serial_number }));
        const result = await api('POST', '/enrollments/expected-devices:import', { tenant, body: { rows: chunk } });
        created += result.created; result.errors.forEach(e => errors.push({ row: slice[e.row - 1].line, code: e.code }));
      }
      parsed.invalid.forEach(line => errors.push({ row: line, code: 'too_long' }));
      csvFb.ok(`${created} equipos cargados${errors.length ? `, ${errors.length} filas con error (la fila 1 es el encabezado):` : '.'}`);
      errors.slice(0, 200).forEach(e => errorsList.append(el('li', `Fila ${e.row}: ${rowErrors[e.code] || e.code}`)));
      await load();
    } catch (error) { csvFb.fail(error); }
    finally { parsed = null; file.value = ''; }
  });

  const filter = el('div', undefined, 'toolbar'); s.append(filter);
  const status = select(filter, 'Mostrar', { pending: 'Pendientes de instalar', enrolled: 'Ya enrolados', cancelled: 'Cancelados' }, 'pending');
  const holder = el('div'); s.append(holder);
  const pager = morePager(s);
  let body = null;
  async function load(append = false) {
    const result = await api('GET', `/enrollments/expected-devices?status=${status.value}&limit=100${append ? `&offset=${pager.next}` : ''}`, { tenant });
    if (!append) { holder.replaceChildren(); body = null; pager.reset(); }
    if (!append && status.value === 'pending') count(result.data.length ? `${result.data.length}${result.next_offset !== null && result.next_offset !== undefined ? '+' : ''}` : '');
    if (!append && !result.data.length) { holder.append(el('p', 'No hay equipos en este estado.', 'empty-state')); return; }
    body ??= table(holder, 'Equipos esperados', ['Persona', 'Placa', 'Serie', 'Origen', 'Registrado', '']);
    result.data.forEach(e => {
      const tr = el('tr');
      [e.user_name, e.asset_code || '—', e.serial_number || '—', { manual: 'Manual', csv: 'CSV', api: 'API', connector: 'Conector' }[e.source] || e.source, when(e.created_at)].forEach(v => tr.append(el('td', v)));
      const cell = el('td');
      if (e.status === 'pending') {
        const cancel = el('button', 'Cancelar'); cancel.type = 'button';
        cancel.addEventListener('click', async () => {
          if (!await confirmBox({ title: 'Cancelar equipo esperado', message: `¿Cancelar el equipo esperado ${e.asset_code || e.serial_number} de ${e.user_name}?`, details: ['Si ese equipo se instala después, llegará como solicitud sin coincidencia.'], okText: 'Cancelar equipo esperado', cancelText: 'Volver', danger: true })) return;
          cancel.disabled = true;
          try { await api('DELETE', `/enrollments/expected-devices/${e.id}`, { tenant }); await load(); } catch (error) { cell.append(inlineError(message(error))); cancel.disabled = false; }
        });
        cell.append(cancel);
      } else if (e.device_id) { const a = el('a', 'Ver equipo'); a.href = `/equipo.php?id=${encodeURIComponent(e.device_id)}`; cell.append(a); }
      tr.append(cell); body.append(tr);
    });
    pager.update(result, 'equipos');
  }
  pager.onMore(() => load(true));
  status.addEventListener('change', () => load().catch(error => { holder.replaceChildren(alertText(message(error))); }));
  await load();
}

async function keysAndSettings(content, tenant, rerender, hooks = {}) {
  const s = section(content, 'Reglas de aprobación y claves de alta', 'La clave de alta va dentro del paquete de instalación de la empresa. Si se filtra, revócala y crea otra: los equipos ya enrolados no se afectan.');
  let settings = await api('GET', '/enrollments/settings', { tenant });
  const form = el('form'); form.noValidate = true;
  const check = (name, text, help) => {
    const label = el('label'); const input = el('input'); input.type = 'checkbox'; input.name = name; input.checked = settings[name];
    label.append(input, ` ${text}`); form.append(label, el('p', help, 'help')); return input;
  };
  const auto = check('auto_approve_serial_match', 'Aprobar solo cuando la serie coincide con un equipo esperado', 'Recomendado. Si lo desactivas, cada coincidencia queda como sugerencia y la apruebas tú.');
  const self = check('self_identify', 'Pedir la cédula a la persona al instalar', 'El equipo pregunta la cédula del primer usuario que inicia sesión y la usa como sugerencia.');
  const confirmSelf = check('self_identify_auto_confirm', 'Aprobar sola la cédula declarada por el equipo', 'La escrita por la persona o la que trae el instalador (migración desde Keeper 3). Funciona aunque no se pida la cédula. Riesgo: quien tenga la clave de alta y la cédula de otra persona podría reclamar un equipo a su nombre.');
  const save = el('button', 'Guardar reglas', 'primary'); save.type = 'submit'; form.append(save); s.append(form);
  const fb = feedback(s);
  form.addEventListener('submit', async event => {
    event.preventDefault(); save.disabled = true; fb.clear();
    const body = { auto_approve_serial_match: auto.checked, self_identify: self.checked, self_identify_auto_confirm: confirmSelf.checked };
    try { await api('PUT', '/enrollments/settings', { tenant, body }); settings = { ...settings, ...body }; fb.ok('Reglas guardadas.'); hooks.rules?.(settings); }
    catch (error) { fb.fail(error); } finally { save.disabled = false; }
  });

  s.append(el('h3', 'Claves de alta'));
  const list = el('div'); s.append(list);
  // Clave manual: secundaria, para IT que arma su propio paquete. Lo habitual es «Descargar instalador», arriba.
  const manual = el('div'); s.append(manual);
  manual.append(el('p', 'Crear una clave manual solo hace falta si IT arma su propio paquete de instalación: la clave se pega en installation.json. Para instalar Keeper basta «Descargar instalador».', 'help'));
  const create = el('form', undefined, 'toolbar'); create.noValidate = true;
  const password = field(create, 'Tu contraseña (confirmación)', 'password', { type: 'password', required: true });
  password.autocomplete = 'current-password';
  const go = el('button', 'Crear clave manual'); go.type = 'submit';
  create.append(go); manual.append(create);
  const keyFb = feedback(manual); const reveal = el('div'); manual.append(reveal);
  // Se vuelve a dibujar tras descargar el instalador o crear una clave, sin tocar los avisos ni la clave revelada.
  const refresh = async () => {
    const keys = await api('GET', '/enrollments/keys', { tenant });
    list.replaceChildren();
    if (!keys.data.length) list.append(el('p', 'Aún no hay clave de alta: al descargar el instalador se crea una dentro del paquete.', 'empty-state'));
    else {
      const body = table(list, 'Claves de alta', ['Clave', 'Creada', 'Estado', '']);
      keys.data.forEach(k => {
        const tr = el('tr'); tr.append(el('td', `kek_${k.hint}…`), el('td', when(k.created_at)), el('td', k.revoked_at ? `Revocada ${when(k.revoked_at)}` : 'Activa'));
        const cell = el('td');
        if (!k.revoked_at) {
          const revoke = el('button', 'Revocar'); revoke.type = 'button';
          revoke.addEventListener('click', async () => {
            if (!await confirmBox({ title: 'Revocar clave de alta', message: `Los paquetes con la clave kek_${k.hint}… dejarán de poder dar de alta equipos nuevos. Escribe REVOCAR para confirmar.`, details: ['Los equipos ya enrolados no se afectan.'], typed: 'REVOCAR', typedLabel: 'Escribe REVOCAR para confirmar', okText: 'Revocar clave', danger: true })) return;
            revoke.disabled = true;
            try { await api('DELETE', `/enrollments/keys/${k.id}`, { tenant }); await rerender(); } catch (error) { cell.append(inlineError(message(error))); revoke.disabled = false; }
          });
          cell.append(revoke);
        }
        tr.append(cell); body.append(tr);
      });
    }
    go.textContent = keys.data.some(k => !k.revoked_at) ? 'Crear otra clave manual' : 'Crear clave manual';
    return keys.data;
  };
  await refresh();
  create.addEventListener('submit', async event => {
    event.preventDefault(); keyFb.clear(); reveal.replaceChildren();
    if (!password.value) { keyFb.fail('Escribe tu contraseña para confirmar.'); return; }
    go.disabled = true;
    try {
      await api('POST', '/auth/reauth', { tenant, body: { password: password.value } });
      password.value = '';
      const key = await api('POST', '/enrollments/keys', { tenant });
      reveal.append(el('p', 'Copia la clave ahora: no se volverá a mostrar. Va en installation.json del paquete genérico:', 'notice'));
      reveal.append(el('pre', JSON.stringify({ api_base: `${location.origin}/v1/`, enrollment_key: key.key }, null, 2)));
      const copy = el('button', 'Copiar clave'); copy.type = 'button';
      copy.addEventListener('click', async () => { try { await navigator.clipboard.writeText(key.key); copy.textContent = 'Copiada'; } catch { copy.textContent = 'Selecciónala y cópiala a mano'; } });
      reveal.append(copy);
      keyFb.ok(`Clave kek_${key.hint}… creada y añadida a la lista. ${approvalNote(settings)}`);
      try { await refresh(); } catch { reveal.append(el('p', 'La lista de claves no se pudo actualizar: recarga la página para verla.', 'help')); }
    } catch (error) { password.value = ''; keyFb.fail(error); } finally { go.disabled = false; }
  });
  return { refresh, rules: () => settings };
}
