import { api, ApiError, errorMessage, isUuid } from './api.js';
import { infoTip } from './info-tip.js';

const el = (tag, text, cls) => {
  const n = document.createElement(tag);
  if (text !== undefined) n.textContent = text;
  if (cls) n.className = cls;
  return n;
};
const fmt = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 1 });
const numeric = v => typeof v === 'number' && Number.isFinite(v);
const percent = v => numeric(v) ? `${fmt.format(v)} %` : 'Sin dato';
const hours = v => numeric(v) ? `${fmt.format(v / 3600)} h` : 'Sin dato';
// Productividad, focus y distracción: el servidor responde null cuando no hubo jornada esperada (festivos, fines de semana,
// ausencias de día completo o días que aún no empiezan) o cuando la hubo y no llegó nada del equipo (2026-11-24: esos días no
// entran). counts es la fila con person_days_expected, que distingue los dos casos.
const ratio = (v, period = true, counts = null) => numeric(v) ? percent(v) : counts?.person_days_expected > 0 ? 'Sin datos' : (period ? 'Sin jornada en el período' : 'Sin jornada');
/** Cuántos entraron en los porcentajes de un grupo: en un solo día son personas; en varios, días-persona. Sin los campos, vacío. */
export function coverageText(c, days) {
  if (!(c?.person_days_expected > 0)) return '';
  const counted = `${fmt.format(c.person_days_reported)} de ${fmt.format(c.person_days_expected)}`;
  return `${days === 1 ? `Solo quienes se conectaron: ${counted}` : `Solo los días en que se conectaron: ${counted} días-persona`}. Sin datos: ${percent(c.no_data_percent)}`;
}
export const daysBetween = (from, to) => Math.round((Date.parse(to) - Date.parse(from)) / 86400000);
// Número de un grupo con ese texto debajo.
function withCoverage(value, text) {
  if (!text) return value;
  const box = document.createDocumentFragment(); box.append(value, el('p', text, 'metric-note')); return box;
}
// Columna «Con datos» de las tablas de grupos, solo si el servidor manda los conteos.
const countsColumn = list => list.some(r => r.person_days_expected !== undefined) ? [['Con datos', r => r.person_days_expected > 0 ? `${fmt.format(r.person_days_reported)} de ${fmt.format(r.person_days_expected)}` : '—']] : [];
const FORMULA_HELP = 'Productividad = tiempo en apps productivas ÷ jornada esperada. Focus = (tiempo productivo + tiempo en apps neutras o sin clasificar) ÷ jornada esperada. Distracción = lo que falta para 100 %: apps poco productivas, equipo sin uso o lejos del equipo en horario. Jornada esperada = horario de los días laborables menos almuerzo, festivos y ausencias registradas; hoy cuenta solo hasta ahora. Un día laborable en que no llegó nada del equipo no entra.';
// Varias filas (personas, días o semanas) se combinan sumando tiempos y jornadas, nunca promediando porcentajes.
function jornada(list) {
  const s = list.reduce((a, r) => ({ j: a.j + (r.workday_expected_seconds || 0), p: a.p + (r.workday_productive_seconds || 0), n: a.n + (r.workday_neutral_seconds || 0) }), { j: 0, p: 0, n: 0 });
  const counts = {};
  if (list.some(r => r.person_days_expected !== undefined)) {
    const [expected, reported] = ['person_days_expected', 'person_days_reported'].map(k => list.reduce((a, r) => a + (r[k] || 0), 0));
    Object.assign(counts, { person_days_expected: expected, person_days_reported: reported, no_data_percent: expected ? 100 * (expected - reported) / expected : null });
  }
  if (!s.j) return { productivity_percent: null, focus_score: null, distraction_percent: null, workday_expected_seconds: 0, workday_productive_seconds: s.p, workday_neutral_seconds: s.n, ...counts };
  const focus = Math.min(100, 100 * (s.p + s.n) / s.j);
  return { productivity_percent: Math.min(100, 100 * s.p / s.j), focus_score: focus, distraction_percent: 100 - focus, workday_expected_seconds: s.j, workday_productive_seconds: s.p, workday_neutral_seconds: s.n, ...counts };
}
const names = { tenant: 'Empresa', global: 'Global', site: 'Sede', area: 'Área', user: 'Persona', device: 'Equipo', active: 'Activo', inactive: 'Inactivo', revoked: 'Revocado', decommissioned: 'Retirado', a_tiempo: 'A tiempo', tarde: 'Tarde', temprano: 'Temprano', actividad_sin_hora: 'Actividad sin hora registrada', sin_actividad: 'Sin actividad', sin_conectarse: 'Sin conectarse hoy', no_laborable: 'No laborable', allow: 'Permitir', deny: 'Denegar', require: 'Exigir', instalado: 'Instalado', enrolado: 'Enrolado', escrow_ok: 'Respaldo verificado', degradado: 'Degradado', pendiente_reinicio: 'Pendiente de reinicio', completo: 'Completo', excepcion: 'Excepción' };
const label = v => names[v] || v || 'Sin dato';
const link = (text, href) => { const a = el('a', text); a.href = href; return a; };
const memberLink = u => link(u.display_name, `/miembro.php?id=${encodeURIComponent(u.id || u.user_id)}`);
const empty = (parent, text = 'No hay datos para este período en tu alcance.') => parent.append(el('p', text, 'empty-state'));
const invalid = () => new ApiError(200, { code: 'invalid_response' });
function rows(data, field = 'data') { if (!Array.isArray(data?.[field])) throw invalid(); return data[field]; }
function error(parent, e) { const p = el('p', errorMessage(e), 'error-message'); p.setAttribute('role', 'alert'); parent.append(p); }
function panel(parent, title) { const p = el('section', undefined, 'work-surface'); p.append(el('h2', title)); parent.append(p); return p; }
function details(parent, fields) {
  const d = el('dl', undefined, 'details');
  fields.forEach(([name, value]) => { const r = el('div'); r.append(el('dt', name), el('dd', value ?? 'Sin dato')); d.append(r); }); parent.append(d);
}
/** Por qué no hay datos de una persona en el período: sin equipo, equipo que nunca se conectó o desde cuándo no se conecta. */
function noDataText(contact, time) {
  if (!contact) return 'Sin datos en este período.';
  if (!contact.devices) return 'Sin datos en este período: esta persona no tiene ningún equipo en Keeper.';
  if (!contact.last_seen_at) return 'Sin datos en este período: su equipo aún no se conecta a Keeper.';
  return `Sin datos en este período. Última conexión de su equipo: ${time(contact.last_seen_at)}`;
}
function metrics(parent, fields) {
  const d = el('dl', undefined, 'kpi-grid coordinator-kpis');
  // La explicación de cada indicador va detrás de un icono «i» junto a su título (no como párrafo en la tarjeta).
  fields.forEach(([name, value, note]) => { const r = el('div', undefined, 'metric'); const t = el('dt', name); if (note) t.append(infoTip(note, name)); const v = el('dd'); v.append(value); r.append(t, v); d.append(r); }); parent.append(d);
}
function cellValue(row, field) { return typeof field === 'function' ? field(row) : row[field]; }
function pagedTable(parent, title, columns, records, size = Infinity) {
  if (!records.length) { empty(parent); return; }
  const region = el('div', undefined, 'table-region'); region.tabIndex = 0; region.setAttribute('role', 'region'); region.setAttribute('aria-label', title);
  const table = el('table'); table.append(el('caption', title));
  const head = el('thead'); const tr = el('tr'); columns.forEach(([name]) => { const th = el('th', name); th.scope = 'col'; tr.append(th); }); head.append(tr);
  const body = el('tbody'); table.append(head, body); region.append(table); parent.append(region);
  const bar = el('div', undefined, 'pager'); const prev = el('button', 'Anterior'), next = el('button', 'Siguiente'), status = el('p', undefined, 'help');
  prev.type = next.type = 'button'; status.setAttribute('role', 'status'); bar.append(prev, status, next); if (records.length > size) parent.append(bar);
  let offset = 0;
  function render() {
    body.replaceChildren();
    records.slice(offset, offset + size).forEach(record => {
      const row = el('tr'); columns.forEach(([, field], i) => { const cell = el(i ? 'td' : 'th'); if (!i) cell.scope = 'row'; const v = cellValue(record, field); if (v instanceof Node) cell.append(v); else cell.textContent = v ?? 'Sin dato'; row.append(cell); }); body.append(row);
    });
    status.textContent = `${offset + 1}–${Math.min(offset + size, records.length)} de ${fmt.format(records.length)}`;
    prev.disabled = offset === 0; next.disabled = offset + size >= records.length;
  }
  prev.onclick = () => { offset -= size; render(); }; next.onclick = () => { offset += size; render(); }; render();
}
function csvButton(parent, name, columns, records) {
  const button = el('button', 'Exportar CSV'); button.type = 'button'; button.disabled = !records.length;
  button.onclick = () => {
    const quote = v => { let s = String(v ?? ''); if (/^[\s]*[=+@-]/.test(s)) s = `'${s}`; return `"${s.replaceAll('"', '""')}"`; };
    const content = [columns.map(c => c[0]), ...records.map(r => columns.map(([, f]) => { const v = cellValue(r, f); return v instanceof Node ? v.textContent : v; }))].map(r => r.map(quote).join(';')).join('\r\n');
    const url = URL.createObjectURL(new Blob(['\ufeff', content], { type: 'text/csv;charset=utf-8' })); const a = link('', url); a.download = `${name}.csv`; a.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
  }; parent.append(button);
}
function chart(parent, series, unit = 'día', compact = false) {
  if (!series.some(r => numeric(r.productivity_percent) || numeric(r.focus_score))) { empty(parent, 'Sin jornada con datos en el período: no hay días para dibujar la tendencia.'); return; }
  const svgEl = (tag, attrs = {}, text) => { const n = document.createElementNS('http://www.w3.org/2000/svg', tag); Object.entries(attrs).forEach(([k, v]) => n.setAttribute(k, v)); if (text !== undefined) n.textContent = text; return n; };
  // Modo compacto (ficha de persona, Koichi 2026-11-13): más bajo y dibujado al ancho real del marco, para que no haya
  // desplazamiento horizontal ni se encoja el texto; se redibuja si el marco cambia de ancho. El modo normal no cambia.
  const H = compact ? 150 : 250, base = compact ? 122 : 210, k = compact ? 1.1 : 1.8;
  const frame = el('div', undefined, compact ? 'chart-frame chart-compact' : 'chart-frame');
  if (!compact) { frame.tabIndex = 0; frame.setAttribute('role', 'region'); frame.setAttribute('aria-label', 'Gráfico de tendencia; desplazable en pantallas pequeñas'); }
  const draw = W => {
    const right = W - 22, span = right - 42;
    const svg = svgEl('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': `Productividad y focus por ${unit}. Escala de 0 a 100. Los huecos indican datos ausentes.`, class: 'trend-chart' });
    svg.append(svgEl('title', {}, `Productividad y focus por ${unit}`));
    [0, 25, 50, 75, 100].forEach(v => { const y = base - v * k; svg.append(svgEl('line', { x1: 42, x2: right, y1: y, y2: y, class: 'chart-grid' }), svgEl('text', { x: 4, y: y + 5 }, String(v))); });
    for (const [field, cls, title] of [['productivity_percent', 'productivity-line', 'Productividad'], ['focus_score', 'focus-line', 'Focus']]) {
      let path = '', gap = true;
      series.forEach((r, i) => { if (!numeric(r[field])) { gap = true; return; } const x = 42 + i * span / Math.max(1, series.length - 1), y = base - r[field] * k; path += `${gap ? 'M' : 'L'}${x},${y} `; gap = false; const dot = svgEl('circle', { cx: x, cy: y, r: 3, class: cls }); dot.append(svgEl('title', {}, `${r.day}: ${title} ${fmt.format(r[field])}`)); svg.append(dot); });
      svg.append(svgEl('path', { d: path, class: cls, fill: 'none', 'stroke-width': 3 }));
    }
    svg.append(svgEl('text', { x: 42, y: H - 10 }, series[0].day));
    if (!compact || series.length > 1) svg.append(svgEl('text', { x: right, y: H - 10, 'text-anchor': 'end' }, series.at(-1).day));
    frame.replaceChildren(svg);
  };
  if (!compact) {
    draw(760);
    parent.append(frame, el('p', `Línea continua índigo oscuro: productividad (%) · Línea discontinua índigo claro: focus (%). Cada punto representa ${unit === 'día' ? 'un día' : 'una semana'}; los huecos son días sin jornada (festivos, fines de semana, ausencias) o sin datos.`, 'help'));
    return;
  }
  const legend = el('p', undefined, 'chart-legend');
  for (const [cls, text] of [['productivity', 'Productividad (%)'], ['focus', 'Focus (%)']]) { const item = el('span', undefined, 'legend-item'), key = el('span', undefined, `legend-key ${cls}`); key.setAttribute('aria-hidden', 'true'); item.append(key, text); legend.append(item); }
  legend.append(el('span', `Cada punto es ${unit === 'día' ? 'un día' : 'una semana'}; los huecos son días sin jornada o sin datos.`));
  parent.append(frame, legend);
  const width = () => frame.clientWidth > 0 ? Math.max(280, Math.round(frame.clientWidth)) : 760;
  let last = width(); draw(last);
  if (typeof ResizeObserver === 'function') new ResizeObserver(() => { const w = width(); if (w !== last) { last = w; draw(w); } }).observe(frame);
}
const COUNTRY_NAMES = { CO: 'Colombia', US: 'Estados Unidos', HN: 'Honduras', MX: 'México', PE: 'Perú', EC: 'Ecuador', PA: 'Panamá', CR: 'Costa Rica', GT: 'Guatemala', SV: 'El Salvador', ES: 'España', DO: 'República Dominicana', NI: 'Nicaragua', VE: 'Venezuela', BO: 'Bolivia', CL: 'Chile', AR: 'Argentina', UY: 'Uruguay', PY: 'Paraguay', BR: 'Brasil', PR: 'Puerto Rico', CA: 'Canadá' };
// Día ISO (AAAA-MM-DD) en texto: «1 oct 2026». Es un día calendario, no un instante: se formatea en UTC.
const dayText = day => new Intl.DateTimeFormat('es-CO', { dateStyle: 'medium', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`));
const dayBefore = day => { const d = new Date(`${day}T00:00:00Z`); d.setUTCDate(d.getUTCDate() - 1); return d.toISOString().slice(0, 10); };
// Pestañas accesibles (flechas, Inicio/Fin). add() devuelve el panel; remove() quita la pestaña y su panel;
// onActivate(clave) avisa cada vez que se muestra una.
function tabSet(parent, name, prefix, onActivate = null) {
  const list = el('div', undefined, 'tabs'); list.setAttribute('role', 'tablist'); list.setAttribute('aria-label', name);
  const panels = el('div'); parent.append(list, panels);
  const activate = key => { [...list.children].forEach(b => { const on = b.dataset.key === key; b.setAttribute('aria-selected', String(on)); b.tabIndex = on ? 0 : -1; document.getElementById(b.getAttribute('aria-controls')).hidden = !on; }); onActivate?.(key); };
  list.onkeydown = e => { const buttons = [...list.children]; const i = buttons.indexOf(document.activeElement); let next; if (e.key === 'ArrowRight') next = (i + 1) % buttons.length; if (e.key === 'ArrowLeft') next = (i + buttons.length - 1) % buttons.length; if (e.key === 'Home') next = 0; if (e.key === 'End') next = buttons.length - 1; if (next !== undefined) { e.preventDefault(); buttons[next].click(); buttons[next].focus(); } };
  return {
    list,
    add(key, title) {
      const button = el('button', title); button.type = 'button'; button.id = `${prefix}-tab-${key}`; button.dataset.key = key; button.setAttribute('role', 'tab'); button.setAttribute('aria-controls', `${prefix}-panel-${key}`);
      const p = el('div', undefined, 'tab-panel'); p.id = `${prefix}-panel-${key}`; p.setAttribute('role', 'tabpanel'); p.setAttribute('aria-labelledby', button.id); p.tabIndex = 0;
      button.onclick = () => activate(key); list.append(button); panels.append(p); return p;
    },
    remove(key) { list.querySelector(`[data-key="${key}"]`)?.remove(); document.getElementById(`${prefix}-panel-${key}`)?.remove(); },
    keys: () => [...list.children].map(b => b.dataset.key),
    current: () => list.querySelector('[aria-selected="true"]')?.dataset.key,
    activate,
  };
}
async function pool(items, task, alive = () => true) {
  let index = 0;
  await Promise.all(Array.from({ length: Math.min(4, items.length) }, async () => { while (index < items.length && alive()) { const i = index++; await task(items[i], i); } }));
}

export const connectionLabel = state => ({ online: 'En línea', away: 'Ausente', offline: 'Desconectado' }[state] || 'Sin dato');
export function connectionState(devices) {
  const seen = devices.filter(d => d.status === 'active' && d.last_seen_at).map(d => Date.parse(d.last_seen_at));
  const age = seen.length ? Date.now() - Math.max(...seen) : Infinity;
  return age <= 300000 ? 'online' : age <= 900000 ? 'away' : 'offline';
}
export function periodControls(parent, today, shiftDay, initial = null, compact = false) {
  const preset = el('select'); preset.setAttribute('aria-label', 'Período');
  for (const [value, text] of [['today', 'Hoy'], ['week', '7 días'], ['month', 'Mes'], ['custom', 'Rango']]) { const o = el('option', text); o.value = value; preset.append(o); }
  const from = el('input'), to = el('input'); from.type = to.type = 'date'; from.required = to.required = true;
  // compact (ficha de la persona): todo en una fila. «Desde» y «Hasta (incluida)» siguen siendo el nombre de cada campo
  // para lectores de pantalla y como ayuda al pasar el cursor; a la vista solo queda una «a» entre las dos fechas.
  const start = el('label', compact ? undefined : 'Desde'), end = el('label', compact ? undefined : 'Hasta (incluida)');
  if (compact) { const word = el('span', 'a', 'period-word'); word.setAttribute('aria-hidden', 'true'); start.append(el('span', 'Desde', 'sr-only')); end.append(word, el('span', 'Hasta (incluida)', 'sr-only')); from.title = 'Desde'; to.title = 'Hasta (día incluido)'; }
  start.append(from); end.append(to); parent.append(preset, start, end);
  const apply = () => { to.value = today(); from.value = preset.value === 'month' ? today().slice(0, 8) + '01' : preset.value === 'week' ? shiftDay(today(), -6) : today(); };
  preset.onchange = () => { to.setCustomValidity(''); if (preset.value !== 'custom') apply(); };
  from.oninput = to.oninput = () => to.setCustomValidity(''); from.onchange = to.onchange = () => { to.setCustomValidity(''); preset.value = 'custom'; }; apply();
  // Período ya elegido en otra pestaña de la misma ficha: se retoma en vez de volver a «Hoy».
  if (initial?.from && initial?.to) { preset.value = initial.preset || 'custom'; from.value = initial.from; to.value = initial.to; }
  return { state: () => ({ preset: preset.value, from: from.value, to: to.value }), range: () => {
    to.setCustomValidity('');
    if (!from.value || !to.value || from.value > to.value || (Date.parse(to.value) - Date.parse(from.value)) / 86400000 >= 31) { to.setCustomValidity('Elige un período de 1 a 31 días.'); to.reportValidity(); return null; }
    return { from: from.value, to: shiftDay(to.value, 1) };
  } };
}

export async function coordinator(ctx) {
  const { page, tenant, get, allPages, today, shiftDay, query } = ctx;
  const root = ctx.root || document.getElementById('content');
  const host = el('div', undefined, 'coordinator'); root.append(host);
  const alive = () => host.isConnected;
  const time = v => v ? new Intl.DateTimeFormat('es-CO', { timeZone: ctx.timezone, dateStyle: 'medium', timeStyle: 'short' }).format(new Date(v)) : 'Sin registro';
  const week = { from: shiftDay(today(), -6), to: shiftDay(today(), 1) };
  const devicesPath = `/tenants/${tenant}/devices`;
  const reportsDenied = [401, 403].includes(ctx.permissions.get('reports')?.status);
  const report = (kind, range, filters = {}) => get(query(`/reports/${kind}`, { ...range, ...filters }));
  const activity = (id, range) => get(query(`/users/${id}/activity`, range));
  // Totales de todas las personas en UNA consulta: antes era una por persona (~240) y agotaba el limite de la API.
  const people = async (range, filters = {}) => new Map(rows(await report('people', range, filters)).map(r => [r.user_id, r]));
  async function optional(path, paginated = true) {
    try { return { data: await (paginated ? allPages(path) : get(path)) }; }
    catch (e) { return { error: e }; }
  }
  async function section(parent, title, work) {
    const p = panel(parent, title); p.hidden = true;
    try { await work(p); p.hidden = false; }
    catch (e) { if (e.status === 403 || e.status === 401) { p.remove(); return; } p.replaceChildren(el('h2', title)); error(p, e); p.hidden = false; }
    return p;
  }
  function dependency(parent, result, title) { if (result.error && ![401, 403].includes(result.error.status)) { const p = el('div'); p.append(el('p', title)); error(p, result.error); parent.append(p); } }
  function orgName(org, id) { return org.data?.find(o => o.id === id)?.name || (org.error ? 'No disponible' : 'Sin nombre disponible'); }
  function selector(parent, title, key, records, textField = 'name') {
    const box = el('div'); const id = `filter-${key}`; const lbl = el('label', title); lbl.htmlFor = id; const select = el('select'); select.id = id; select.name = key; const any = el('option', 'Todos'); any.value = ''; select.append(any);
    records.forEach(r => { const o = el('option', r[textField]); o.value = r.id; select.append(o); }); box.append(lbl, select); parent.append(box); return select;
  }
  // Filtros del grupo: empresa interna y pais (si existen), luego sede y area. Sin filtro = todo el grupo.
  function orgFilters(parent, org, kinds = ['area', 'site']) {
    if (!org.data) return {};
    const out = {};
    const companies = org.data.filter(o => o.kind === 'company' && o.active);
    if (companies.length) out.company_id = selector(parent, 'Empresa', 'company', companies);
    const countries = [...new Set(org.data.filter(o => o.kind === 'site' && o.country_code).map(o => o.country_code))].sort();
    if (countries.length) out.country = selector(parent, 'País', 'country', countries.map(c => ({ id: c, name: COUNTRY_NAMES[c] || c })));
    const cities = [...new Set(org.data.filter(o => o.kind === 'site' && o.city).map(o => o.city))].sort((a, b) => a.localeCompare(b, 'es'));
    if (cities.length) out.city = selector(parent, 'Ciudad', 'city', cities.map(c => ({ id: c, name: c })));
    for (const kind of kinds) out[`${kind}_id`] = selector(parent, label(kind), kind, org.data.filter(o => o.kind === kind));
    return out;
  }
  // Filtro único de los reportes (Koichi 2026-11-13): un buscador en lugar de seis selectores. Lo que se escribe sugiere
  // personas, áreas, sedes, ciudades, países y empresas internas; lo elegido queda como etiqueta, una por tipo (la API
  // recibe un solo valor de cada uno). Por defecto los reportes cuentan solo a las personas activas: la etiqueta «Incluir
  // inactivos» o elegir por su nombre a una persona inactiva las trae. Solo cambia lo que se pide a la API; el alcance de
  // seguridad lo sigue aplicando ella.
  function searchFilter(parent, chipsParent, org, users, saved = {}) {
    const fold = v => String(v ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLocaleLowerCase('es').trim();
    const KINDS = { include_inactive: 'Estado', company_id: 'Empresa interna', country: 'País', city: 'Ciudad', site_id: 'Sede', area_id: 'Área', user_id: 'Persona' };
    const units = org.data || [], sites = units.filter(o => o.kind === 'site');
    const byName = (a, b) => a.name.localeCompare(b.name, 'es');
    const entries = [{ key: 'include_inactive', id: 'true', name: 'Incluir inactivos', words: 'inactivos inactivas inactivo retirados retirado' }];
    units.filter(o => o.kind === 'company' && o.active).sort(byName).forEach(o => entries.push({ key: 'company_id', id: o.id, name: o.name }));
    [...new Set(sites.filter(o => o.country_code).map(o => o.country_code))].sort().forEach(c => entries.push({ key: 'country', id: c, name: COUNTRY_NAMES[c] || c }));
    [...new Set(sites.filter(o => o.city).map(o => o.city))].sort((a, b) => a.localeCompare(b, 'es')).forEach(c => entries.push({ key: 'city', id: c, name: c }));
    [...sites].sort(byName).forEach(o => entries.push({ key: 'site_id', id: o.id, name: o.name }));
    units.filter(o => o.kind === 'area').sort(byName).forEach(o => entries.push({ key: 'area_id', id: o.id, name: o.name }));
    [...(users.data || [])].sort((a, b) => a.display_name.localeCompare(b.display_name, 'es')).forEach(u => entries.push({ key: 'user_id', id: u.id, name: u.display_name, note: u.status === 'active' ? '' : ' (inactiva)', words: u.status === 'active' ? '' : 'inactiva inactivo' }));
    for (const e of entries) { e.text = `${KINDS[e.key]} · ${e.name}${e.note || ''}`; e.find = fold(`${KINDS[e.key]} ${e.name} ${e.words || ''}`); }

    const box = el('div', undefined, 'filter-search');
    const input = el('input'); input.type = 'search'; input.id = 'filter-search'; input.autocomplete = 'off'; input.placeholder = 'Persona, área, sede, ciudad, país o «inactivos»';
    const lbl = el('label', 'Buscar', 'sr-only'); lbl.htmlFor = input.id; input.setAttribute('aria-label', 'Buscar persona, área, sede, ciudad, país o inactivos');
    const list = el('ul', undefined, 'filter-suggestions'); list.id = 'filter-suggestions'; list.setAttribute('role', 'listbox'); list.setAttribute('aria-label', 'Sugerencias de filtro'); list.hidden = true;
    input.setAttribute('role', 'combobox'); input.setAttribute('aria-autocomplete', 'list'); input.setAttribute('aria-expanded', 'false'); input.setAttribute('aria-controls', list.id);
    const field = el('div', undefined, 'filter-field'); field.append(input, list);
    const chips = el('div', undefined, 'filter-chips report-chips'); chips.setAttribute('aria-live', 'polite');
    box.append(lbl, field); parent.append(box); chipsParent.append(chips);

    const picked = new Map();
    let matches = [], active = -1;
    const changed = () => parent.dispatchEvent(new Event('change', { bubbles: true }));
    function drawChips() {
      chips.replaceChildren();
      for (const [key, e] of picked) {
        const chip = el('button', `${KINDS[key]}: ${e.name} ✕`, 'filter-chip'); chip.type = 'button'; chip.setAttribute('aria-label', `Quitar filtro ${KINDS[key]}: ${e.name}`);
        chip.onclick = () => { picked.delete(key); drawChips(); changed(); input.focus(); }; chips.append(chip);
      }
      if (picked.size && !picked.has('include_inactive') && !picked.has('user_id')) chips.append(el('span', 'Solo personas activas.', 'help'));
      chips.hidden = !picked.size;
    }
    function close() { list.hidden = true; list.replaceChildren(); matches = []; active = -1; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); }
    function choose(e) { picked.set(e.key, e); input.value = ''; close(); drawChips(); changed(); }
    function mark(i) {
      active = i; [...list.children].forEach((li, n) => li.setAttribute('aria-selected', String(n === i)));
      if (i >= 0) input.setAttribute('aria-activedescendant', list.children[i].id); else input.removeAttribute('aria-activedescendant');
    }
    function suggest() {
      const words = fold(input.value).split(/\s+/).filter(Boolean);
      if (!words.length) { close(); return; }
      list.replaceChildren();
      // Hasta 8 sugerencias a la vez: escribir más letras acota la lista.
      matches = entries.filter(e => words.every(w => e.find.includes(w))).slice(0, 8);
      if (!matches.length) { const none = el('li', 'Sin coincidencias', 'filter-none'); none.setAttribute('role', 'option'); none.setAttribute('aria-disabled', 'true'); list.append(none); }
      matches.forEach((e, i) => { const li = el('li', e.text); li.id = `filter-option-${i}`; li.setAttribute('role', 'option'); li.onmousedown = ev => { ev.preventDefault(); choose(e); }; list.append(li); });
      list.hidden = false; input.setAttribute('aria-expanded', 'true'); mark(matches.length ? 0 : -1);
    }
    input.oninput = suggest;
    input.onkeydown = ev => {
      if (ev.key === 'ArrowDown' && matches.length) { ev.preventDefault(); mark((active + 1) % matches.length); }
      else if (ev.key === 'ArrowUp' && matches.length) { ev.preventDefault(); mark((active + matches.length - 1) % matches.length); }
      else if (ev.key === 'Enter' && !list.hidden) { ev.preventDefault(); if (matches[active]) choose(matches[active]); }
      else if (ev.key === 'Escape' && !list.hidden) { ev.preventDefault(); close(); }
    };
    input.onblur = () => setTimeout(close, 150);
    for (const [key, id] of Object.entries(saved)) { const e = entries.find(x => x.key === key && x.id === id); if (e) picked.set(key, e); }
    drawChips();
    return {
      values: () => Object.fromEntries([...picked].map(([key, e]) => [key, e.id])),
      describe: () => [...picked].map(([key, e]) => `${KINDS[key]}: ${e.name}`),
    };
  }
  function selected(controls) { return Object.fromEntries(Object.entries(controls).filter(([, v]) => v.value).map(([k, v]) => [k, v.value])); }
  const productColumns = [['Día', 'day'], ['En uso', r => hours(r.active_seconds)], ['Encendido sin uso', r => hours(r.idle_seconds)], ['Bloqueado (h)', r => numeric(r.locked_seconds) ? fmt.format(r.locked_seconds / 3600) : 'Sin dato'], ['Jornada esperada', r => hours(r.workday_expected_seconds)], ['Productividad', r => ratio(r.productivity_percent, false, r)], ['Focus', r => ratio(r.focus_score, false, r)], ['Distracción', r => ratio(r.distraction_percent, false, r)], ['Entrada simulada (h)', r => numeric(r.simulated_seconds) ? fmt.format(r.simulated_seconds / 3600) : 'Sin dato']];
  // Agente 4.0.22+: entrada que Windows registra sin teclado ni ratón físicos (jiggler, DWService); ya va en "sin uso".
  function simulatedNotice(p, seconds) {
    if (numeric(seconds) && seconds > 1800) p.append(el('p', `Entrada simulada en el período: ${hours(seconds)}. Windows registró actividad sin teclado ni ratón físicos (un "mouse jiggler" o control remoto como DWService); ese tiempo se cuenta como encendido sin uso, no como uso real.`, 'notice'));
  }
  const appColumns = [['Aplicación', r => r.app || r.process_name], ['En uso', r => hours(r.active_seconds)], ['Abierta sin uso', r => hours(r.idle_seconds)], ['Veces al frente', 'sessions'], ['Personas', 'users_count'], ['Del tiempo total', r => percent(r.percent_total)]];
  const presenceColumns = [['Persona', r => memberLink(r)], ['Día', 'day'], ['Primera actividad', r => time(r.first_activity)], ['Última actividad', r => time(r.last_activity)], ['Activo', r => hours(r.active_seconds)], ['Retraso (min)', r => numeric(r.late_seconds) ? fmt.format(r.late_seconds / 60) : 'Sin dato'], ['Estado', r => label(r.status)]];
  async function apps(parent, range, filters = {}, exportable = false, fetch = report) {
    return section(parent, 'Aplicaciones más usadas', async p => { const data = await fetch('apps', range, { ...filters, limit: exportable ? 100 : 10 }); const list = rows(data); p.append(el('p', `"En uso": la ventana estaba al frente y había teclado o ratón. "Abierta sin uso": al frente pero sin tocar el equipo. "Veces al frente": cuántas veces se pasó a esa aplicación. Ordenado por tiempo en uso.`, 'help')); pagedTable(p, exportable ? 'Top 100 aplicaciones' : 'Top 10 aplicaciones', appColumns, list); if (exportable) csvButton(p, `apps-${range.from}-${dayBefore(range.to)}`, appColumns, list); });
  }
  function productivity(p, data) {
    const series = rows(data, 'series');
    // Del período: el servidor suma tiempos y jornadas de todos los días antes de dividir (no promedia días).
    const period = numeric(data.workday_expected_seconds) ? data : jornada(series);
    const productiveH = hours(period.workday_productive_seconds), focusH = hours((period.workday_productive_seconds || 0) + (period.workday_neutral_seconds || 0)), expectedH = hours(period.workday_expected_seconds);
    const counted = coverageText(data, daysBetween(data.from, data.to));
    // Etiquetas con su formula: "horas activas" se leia como "equipo encendido" y la cobertura no se entendia.
    metrics(p, [['Uso real', series.length ? hours(series.reduce((a, r) => a + r.active_seconds, 0)) : 'Sin datos', `Suma del período: tiempo con teclado o ratón en uso. Equipo encendido y registrando: ${series.length ? hours(series.reduce((a, r) => a + r.active_seconds + r.idle_seconds, 0)) : 'sin datos'}.`],
      ['Productividad del período', withCoverage(ratio(period.productivity_percent, true, data), counted), `Tiempo en apps y sitios productivos (${productiveH}) ÷ jornada esperada (${expectedH}). Suma de todo el período, no promedio de días. Jornada esperada = horario de los días laborables menos almuerzo, festivos y ausencias registradas; un día laborable en que no llegó nada del equipo no entra.`],
      ['Focus del período', withCoverage(ratio(period.focus_score, true, data), counted), `Tiempo productivo más tiempo en apps neutras o sin clasificar (${focusH}) ÷ jornada esperada (${expectedH}). Estar lejos del equipo en horario baja el focus, salvo ausencia registrada.`],
      ['Distracción del período', ratio(period.distraction_percent, true, data), 'Lo que falta para 100 % de focus: tiempo en apps poco productivas, con el equipo sin uso o lejos del equipo durante la jornada.'],
      ['Registro vs. jornada', series.length ? percent(data.coverage_percent) : 'Sin datos', 'Tiempo con el equipo encendido y Keeper registrando ÷ horas de jornada esperadas (horario menos festivos y ausencias). Bajo = equipos apagados o sin reportar.']]);
    simulatedNotice(p, series.reduce((a, r) => a + (numeric(r.simulated_seconds) ? r.simulated_seconds : 0), 0));
    const measured = series.filter(r => numeric(r.unclassified_percent)); const unclassified = measured.length ? measured.reduce((a, r) => a + r.unclassified_percent, 0) / measured.length : null;
    if (numeric(unclassified) && unclassified > 20) { const n = el('p', undefined, 'notice'); n.append(`El ${percent(unclassified)} del uso está en apps sin clasificar: cuentan como neutras (suman al focus, no a la productividad), así que la productividad puede estar subestimada. `, link('Clasificar aplicaciones', '/clasificacion.php')); p.append(n); }
    // La API responde con el fin excluido; se muestra el último día incluido.
    p.append(el('p', `Del ${dayText(data.from)} al ${dayText(dayBefore(data.to))} (ambos incluidos) · Zona horaria: ${data.timezone || ctx.timezone} · Datos hasta: ${time(data.data_through)}`, 'help')); chart(p, series);
    return series;
  }
  // Cronología de ventanas de una persona en un día (capa 1): la usan la ficha de la persona y el Registro de Productividad.
  async function timeline(view, id, day) {
    let offset = 0; const data = [];
    do { const page = await get(query(`/users/${id}/timeline`, { day, offset, limit: 500 })); data.push(...rows(page)); offset = page.next_offset; } while (offset !== null);
    pagedTable(view, 'Cronología de apps y sitios', [['Inicio', r => time(r.started_at)], ['Fin', r => time(r.ended_at)], ['App', 'process_name'], ['Sitio', r => r.site || '—']], data, 50);
  }
  async function migration(parent, devices) {
    if (!devices.length) return;
    const first = await optional(`/devices/${devices[0].id}/migration`, false);
    if ([401, 403].includes(first.error?.status)) return;
    const p = panel(parent, 'Migraciones pendientes');
    const status = el('p', '', 'help'); status.setAttribute('role', 'status'); const list = el('div'); const more = el('button', 'Revisar siguientes 20 equipos'); more.type = 'button';
    p.append(el('p', 'Revisión por lotes de 20 equipos. Solo se cuentan los estados consultados.', 'help'), status, list, more);
    let offset = 0; const pending = []; let failed = 0;
    async function batch() {
      more.disabled = true; const slice = devices.slice(offset, offset + 20);
      await pool(slice, async d => {
        const result = d.id === devices[0].id ? first : await optional(`/devices/${d.id}/migration`, false);
        if (result.error) { failed++; if (![401, 403].includes(result.error.status)) error(p, result.error); }
        else if (result.data.phase !== 'completo') pending.push({ ...d, phase: result.data.phase });
      }, alive);
      offset += slice.length; status.textContent = `${offset} de ${devices.length} consultados · ${pending.length} pendientes · ${failed} sin resultado. No representa el total hasta terminar la revisión.`;
      list.replaceChildren(); pagedTable(list, 'Pendientes entre los equipos revisados', [['Equipo', 'hostname'], ['Fase', r => r.phase ? label(r.phase) : 'Sin iniciar'], ['Revisar', r => link('Ver ficha', `/miembro.php?id=${encodeURIComponent(r.user_id)}#equipos`)]], pending);
      more.disabled = false; more.hidden = offset >= devices.length;
    }
    more.onclick = batch; await batch();
  }
  if (page === 'home') {
    const homeOrg = await optional('/organization');
    const bar = el('form', undefined, 'toolbar'); const controls = orgFilters(bar, homeOrg);
    const period = periodControls(bar, today, shiftDay); const submit = el('button', 'Consultar', 'primary'); submit.type = 'submit'; bar.append(submit);
    const body = el('div'); host.append(bar, body);
    let cycle = 0;
    const draw = async () => {
      const run = ++cycle; const range = period.range(); if (!range) return;
      submit.disabled = true; body.replaceChildren(); const f = selected(controls);
      try {
        const dayRange = { from: today(), to: shiftDay(today(), 1) };
        const dashboard = r => api('GET', query('/dashboard', { ...r, ...f }));
        const main = dashboard(range);
        const [data, current, presence] = await Promise.all([
          main, range.from === dayRange.from && range.to === dayRange.to ? main : dashboard(dayRange), api('GET', query('/reports/presence', { ...dayRange, ...f })).catch(e => { if ([401, 403].includes(e.status)) return null; throw e; }),
        ]);
        if (run !== cycle || !alive()) return;
        const arrivals = el('ul', undefined, 'arrival-counts');
        for (const [state, name] of [['a_tiempo', 'A tiempo'], ['tarde', 'Tarde'], ['temprano', 'Temprano'], ['sin_actividad', 'Sin actividad']]) arrivals.append(el('li', `${name}: ${presence ? rows(presence).filter(r => r.status === state).length : 'No disponible'}`));
        metrics(body, [['Activos / total', `${current.online_members} / ${current.total_members}`], ['Sedes activas', `${current.active_sites ?? '—'} / ${current.total_sites ?? '—'}`, 'Activas / total'], ['Productividad en tiempo real', withCoverage(ratio(current.productivity_percent, true, current), coverageText(current, 1)), 'Hoy, sobre la jornada transcurrida hasta ahora · consulta cada 60 segundos'], ['Focus en tiempo real', withCoverage(ratio(current.focus_score, true, current), coverageText(current, 1)), 'Hoy, sobre la jornada transcurrida hasta ahora · sujeto al cálculo de productividad'], ['Llegadas', arrivals], ['Horas de hoy', hours(current.active_seconds)], ['Primer ingreso', presence ? time(rows(presence).map(r => r.first_activity).filter(Boolean).sort()[0]) : 'No disponible']]);
        await section(body, 'Problemas reportados', async p => {
          const problems = await api('GET', '/dashboard/problems');
          pagedTable(p, 'Problemas en tu alcance', [['Problema', r => link(r.label, r.device_id ? `/equipo.php?id=${r.device_id}` : r.user_id ? `/miembro.php?id=${r.user_id}` : '/admin/salud.php')], ['Persona', r => r.display_name || 'Empresa'], ['Equipo', r => r.hostname || '—']], rows(problems), 20);
        });
        const live = panel(body, 'Personal activo ahora');
        live.append(el('p', 'En línea: señal hasta hace 5 minutos · Ausente: entre 5 y 15 minutos · Desconectado: más de 15 minutos. Es conexión del equipo, no prueba de presencia humana.', 'help'));
        pagedTable(live, 'Personal y equipos', [['Persona', memberLink], ['Equipo', r => r.devices || 'Sin equipo activo'], ['Conexión', r => connectionLabel(r.connection_status)], ['Última señal', r => time(r.last_seen_at)]], data.roster, 20);
        if (data.total_members > data.roster.length) live.append(link(`Ver las ${data.total_members} personas`, '/usuarios.php'));
        const pulse = panel(body, 'Productividad y focus del período'); chart(pulse, data.weekly_output); pulse.append(el('p', FORMULA_HELP, 'help'));
        const counted = coverageText(data, daysBetween(range.from, range.to)); if (counted) pulse.append(el('p', counted, 'help'));
        pulse.append(link('Ver detalle de productividad', '/reportes.php'));
        const ranked = rows(await report('people', range, f)).sort((a, b) => b.totals.active_seconds - a.totals.active_seconds).slice(0, 5);
        const top = panel(body, 'Top personas del período');
        pagedTable(top, 'Personas por tiempo en uso', [['Persona', memberLink], ['Tiempo en uso', r => hours(r.totals.active_seconds)], ['Productividad', r => ratio(r.totals.productivity_percent, true, r.totals)], ['Focus', r => ratio(r.totals.focus_score, true, r.totals)]], ranked);
        await apps(body, range, f);
      } catch (e) { if (run === cycle) error(body, e); }
      finally { if (run === cycle) submit.disabled = false; }
    };
    bar.onsubmit = e => { e.preventDefault(); draw(); }; await draw();
    const refresh = setInterval(() => { if (!alive()) { clearInterval(refresh); return; } if (!submit.disabled && !document.hidden) draw(); }, 60000);
    window.addEventListener('pagehide', () => clearInterval(refresh), { once: true });
  } else if (page === 'users') {
    const [users, org, devices] = await Promise.all([allPages('/users'), optional('/organization'), optional(devicesPath)]);
    const p = panel(host, 'Personas de la empresa'); dependency(p, org, 'Organización no disponible'); dependency(p, devices, 'Equipos no disponibles');
    const bar = el('form', undefined, 'toolbar'); const controls = orgFilters(bar, org);
    const searchBox = el('div'); const lbl = el('label', 'Buscar nombre o correo'); lbl.htmlFor = 'user-search'; const search = el('input'); search.id = 'user-search'; search.type = 'search'; searchBox.append(lbl, search); bar.append(searchBox); bar.onsubmit = e => e.preventDefault(); p.append(bar);
    p.append(el('p', 'Métricas de los últimos 7 días. La última actividad registrada no equivale a un acceso al portal.', 'help'));
    const view = el('div'); p.append(view); let offset = 0, version = 0;
    async function render() {
      const current = ++version; const f = selected(controls), term = search.value.trim().toLocaleLowerCase('es');
      const siteOf = u => org.data?.find(o => o.id === u.site_id);
      const fold = v => String(v ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
      const matches = users.filter(u => Object.entries(f).every(([k, v]) => k === 'country' ? siteOf(u)?.country_code === v : k === 'city' ? fold(siteOf(u)?.city) === fold(v) : u[k] === v) && `${u.display_name} ${u.email || ''}`.toLocaleLowerCase('es').includes(term));
      view.replaceChildren(); const data = matches.slice(offset, offset + 25); if (!data.length) { empty(view, 'No hay personas que coincidan con los filtros.'); return; }
      const grid = el('div'); view.append(grid); const prev = el('button', 'Anterior'), next = el('button', 'Siguiente'); prev.type = next.type = 'button'; prev.disabled = !offset; next.disabled = offset + 25 >= matches.length;
      const pager = el('div', undefined, 'pager'); const state = el('p', `${offset + 1}–${Math.min(offset + 25, matches.length)} de ${matches.length}`, 'help'); state.setAttribute('role', 'status'); pager.append(prev, state, next); view.append(pager);
      prev.onclick = () => { offset -= 25; render(); }; next.onclick = () => { offset += 25; render(); };
      const enriched = data.map(u => ({ ...u, metric: null, pending: !reportsDenied }));
      const draw = () => {
        grid.replaceChildren(); const visible = enriched.some(u => u.metric || (u.failure && u.failure.status !== 403) || u.pending);
        const failed = enriched.filter(u => u.failure && ![401, 403].includes(u.failure.status));
        if (failed.length) { grid.append(el('p', `${failed.length} personas con métricas no disponibles.`, 'help')); error(grid, failed[0].failure); }
        const cols = [['Persona', memberLink]];
        if (![401, 403].includes(org.error?.status)) cols.push(['Área', u => orgName(org, u.area_id)], ['Sede', u => orgName(org, u.site_id)]);
        if (devices.data) cols.push(['Equipos', u => devices.data.filter(d => d.user_id === u.id && d.status === 'active').map(d => d.hostname).join(', ') || 'Sin equipo activo']);
        if (visible) cols.push(['Productividad', u => u.pending ? 'Consultando…' : u.failure ? (u.failure.status === 403 ? 'No disponible' : `Error: ${errorMessage(u.failure)}`) : (u.metric ? ratio(u.metric.totals.productivity_percent, true, u.metric.totals) : 'Sin dato')], ['Focus', u => u.pending ? 'Consultando…' : u.metric ? ratio(u.metric.totals.focus_score, true, u.metric.totals) : 'Sin dato'], ['Última actividad (7 días)', u => u.metric ? time(u.metric.last_activity) : 'No disponible']);
        pagedTable(grid, 'Directorio de personas', cols, enriched);
      }; draw();
      if (reportsDenied) return;
      let totals = null, failure = null;
      try { totals = await people(week); } catch (e) { failure = e; }
      for (const u of enriched) { u.pending = false; if (failure) u.failure = failure; else u.metric = totals.get(u.id) || { totals: {}, last_activity: null }; }
      if (current === version && alive()) draw();
    }
    Object.values(controls).forEach(c => c.onchange = () => { offset = 0; render(); }); let timer; search.oninput = () => { clearTimeout(timer); timer = setTimeout(() => { offset = 0; render(); }, 250); }; await render();
  } else if (page === 'reports' || page === 'presence') {
    // Módulos por capas (Koichi 2026-11-13, docs/architecture/v4-fichas-modulos.md). Productividad: Indicadores · Por día ·
    // Registro · Configuración. Presencia y puntualidad (antes una pestaña de Productividad): Indicadores · Por día ·
    // Configuración. Las dos pantallas comparten período, filtros en cadena y el estado «sin consultar».
    // Revisión UX M10: fechas inclusivas (la API recibe `to` = día siguiente), filtros dependientes armados con los datos
    // ya cargados y un estado «sin consultar» hasta que se pulsa Consultar.
    const presenceModule = page === 'presence';
    const form = document.getElementById('date-form');
    const fromInput = document.getElementById('from'), toInput = document.getElementById('to');
    const submit = form.querySelector('button[type=submit]');
    // La ayuda de fechas vive en el formulario del servidor: se devuelve a él antes de rehacer los atajos que la muestran.
    const dateHelp = document.getElementById('date-help'); if (dateHelp) form.append(dateHelp);
    form.querySelectorAll('.report-filters, .report-presets, .report-chips').forEach(n => n.remove());
    document.getElementById('page-status')?.classList.add('sr-only');
    if (form.dataset.tenant !== tenant) { delete form.dataset.filters; delete form.dataset.queried; }
    form.dataset.tenant = tenant;
    // Enlaces con consulta lista (?desde=…&hasta=…&pestana=dia&estado=tarde, p. ej. el icono de notificaciones). Los
    // enlaces viejos siguen sirviendo: resumen y aplicaciones abren Indicadores; presencia abre la pantalla de Presencia.
    const params = new URLSearchParams(location.search), isDay = v => /^\d{4}-\d{2}-\d{2}$/.test(v || '');
    if (!presenceModule && params.get('pestana') === 'presencia') { location.replace(`/presencia.php${location.search}`); return; }
    const TAB_KEYS = presenceModule ? ['indicadores', 'dia', 'config'] : ['indicadores', 'dia', 'registro', 'config'];
    const TAB_ALIAS = { resumen: 'indicadores', aplicaciones: 'indicadores', presencia: 'dia' };
    let preset = !form.dataset.queried && isDay(params.get('desde')) && isDay(params.get('hasta')) ? { tab: TAB_ALIAS[params.get('pestana')] || params.get('pestana'), status: params.get('estado') } : null;
    if (preset) { fromInput.value = params.get('desde'); toInput.value = params.get('hasta'); }
    const [org, users] = await Promise.all([optional('/organization'), optional('/users')]);
    const presets = el('div', undefined, 'report-presets'); presets.setAttribute('role', 'group'); presets.setAttribute('aria-label', 'Períodos rápidos');
    const end = today();
    for (const [text, start] of [['Hoy', end], ['Últimos 7 días', shiftDay(end, -6)], ['Últimos 30 días', shiftDay(end, -29)], ['Este mes', `${end.slice(0, 8)}01`]]) {
      const b = el('button', text); b.type = 'button'; b.onclick = () => { fromInput.value = start; toInput.value = end; sync(); }; presets.append(b);
    }
    const filters = el('div', undefined, 'toolbar report-filters');
    form.insertBefore(filters, submit);
    const chain = searchFilter(filters, form, org, users, JSON.parse(form.dataset.filters || '{}'));
    if (dateHelp) presets.append(dateHelp);
    form.append(presets);
    dependency(host, org, 'Filtros de organización no disponibles'); dependency(host, users, 'Filtro de personas no disponible');
    const state = el('p', undefined, 'notice report-state'); state.setAttribute('role', 'status');
    const results = el('div', undefined, 'report-results');
    host.append(state, results);
    const snapshot = () => JSON.stringify({ from: fromInput.value, to: toInput.value, filters: chain.values() });
    let executed = null, runs = 0, tabs = null, stamp = null;
    function showState(text, kind) { state.textContent = text; state.className = `notice report-state${kind ? ` ${kind}` : ''}`; state.hidden = !text; }
    function sync() {
      form.dataset.filters = JSON.stringify(chain.values());
      if (!executed) showState('Sin consultar: elige el período y los filtros y pulsa «Consultar».', 'pending');
      else if (snapshot() !== executed.key) showState('Filtros modificados: pulsa «Consultar» para actualizar. Los resultados de abajo siguen siendo los de la consulta anterior.', 'stale');
      else { showState('', ''); if (stamp) stamp.textContent = executed.at ? ` · Consultado a las ${executed.at}.` : ''; }
    }
    form.oninput = sync; form.onchange = sync;
    const areaOf = id => org.data?.find(o => o.id === users.data?.find(u => u.id === id)?.area_id)?.name || 'Sin área disponible';
    // Configuración del módulo: aquí no se edita nada; cada enlace lleva a la pantalla donde se cambia lo que mueve estos números.
    function configLinks(parent, intro, items) {
      const p = panel(parent, 'Configuración'); p.append(el('p', intro, 'help'));
      const list = el('ul', undefined, 'module-config');
      for (const [text, href, note] of items) { const li = el('li'); li.append(link(text, href), el('p', note, 'help')); list.append(li); }
      p.append(list);
    }
    async function run() {
      const from = fromInput.value, last = toInput.value;
      const days = (Date.parse(last) - Date.parse(from)) / 86400000 + 1;
      if (!from || !last || !(days >= 1 && days <= 31)) { showState('Elige un período de 1 a 31 días: «Desde» no puede ser posterior a «Hasta» y las dos fechas se incluyen.', 'invalid'); return; }
      const version = ++runs;
      const range = { from, to: shiftDay(last, 1) }, values = chain.values();
      executed = { key: snapshot(), at: null }; form.dataset.queried = '1';
      const keep = tabs?.current() || (preset && TAB_KEYS.includes(preset.tab) ? preset.tab : null);
      const presenceStatus = preset?.status || ''; preset = null;
      submit.disabled = true; showState('Consultando…', '');
      results.replaceChildren();
      const described = chain.describe();
      // Una sola línea resume la consulta: período, zona horaria, filtros y la hora en que se hizo.
      const queryLine = el('p', `Del ${dayText(from)} al ${dayText(last)} (${days} ${days === 1 ? 'día' : 'días'}) · ${ctx.timezone} · ${described.length ? described.join(' · ') : 'Personas activas de todo tu alcance'}`, 'report-query');
      stamp = el('span'); queryLine.append(stamp); results.append(queryLine);
      // Cada pestaña consulta solo la primera vez que se abre (antes todas a la vez: seis consultas pesadas juntas).
      const loaders = {}, started = new Map();
      const open = key => {
        if (!started.has(key)) started.set(key, Promise.resolve((loaders[key] || (() => {}))()).then(() => {
          const shown = document.getElementById(`report-panel-${key}`);
          // Sin permiso para un reporte su sección desaparece: la pestaña lo dice en vez de quedar en blanco.
          if (shown && ['indicadores', 'dia'].includes(key) && !shown.querySelector('section')) empty(shown, 'Tu cuenta no tiene acceso a este reporte.');
        }));
        return started.get(key);
      };
      tabs = tabSet(results, presenceModule ? 'Presencia y puntualidad' : 'Productividad', 'report', key => { open(key); });
      const fresh = (kind, r, f) => api('GET', query(`/reports/${kind}`, { ...r, ...f }), { tenant });
      const indicators = tabs.add('indicadores', 'Indicadores'), dayTab = tabs.add('dia', 'Por día');
      const recordTab = presenceModule ? null : tabs.add('registro', 'Registro');
      const configTab = tabs.add('config', 'Configuración');
      // Días del período consultado, para elegir uno en «Por día» y en «Registro» (el último por defecto).
      const dayList = []; for (let d = from; d <= last; d = shiftDay(d, 1)) dayList.push({ id: d, name: dayText(d) });
      const dayPicker = (bar, key) => { const pick = selector(bar, 'Día', key, dayList); pick.querySelector('option').remove(); pick.value = last; return pick; };
      if (presenceModule) {
        // Una sola consulta de presencia alimenta Indicadores y Por día.
        let presenceRows = null; const presence = () => presenceRows ??= fresh('presence', range, values).then(rows);
        // «Sin conectarse hoy»: sin actividad y ya pasó su hora límite de llegada (entrada + margen; la calcula la API).
        const matches = (r, v) => v === 'sin_conectarse' ? r.status === 'sin_actividad' && !!r.arrival_deadline_at && Date.parse(r.arrival_deadline_at) <= Date.now() : r.status === v;
        loaders.indicadores = () => section(indicators, 'Puntualidad del período', async p => {
          const list = await presence(); const count = v => list.filter(r => matches(r, v)).length;
          metrics(p, [['A tiempo', count('a_tiempo')], ['Temprano', count('temprano')], ['Tarde', count('tarde')], ['Sin actividad', count('sin_actividad'), `De ellas, sin conectarse y con la hora límite ya pasada: ${count('sin_conectarse')}`],
            ['Actividad sin hora', count('actividad_sin_hora')], ['No laborable', count('no_laborable'), 'Festivos, fines de semana y ausencias aprobadas']]);
          p.append(el('p', `Cada número cuenta días por persona del período (${list.length} en total). Los estados salen del horario de cada persona, su margen de puntualidad y su calendario de festivos.`, 'help'));
          const from_door = list.filter(r => r.arrival_source === 'door').length;
          if (from_door) p.append(el('p', `Llegadas tomadas de un paso por puerta (sin actividad en el computador): ${from_door}.`, 'help'));
        });
        loaders.dia = () => section(dayTab, 'Presencia por día y persona', async p => {
          const list = await presence();
          p.append(el('p', `Los estados salen del horario de cada persona y de su calendario de festivos: un festivo o una ausencia aprobada cuentan como «No laborable». Horas en la zona horaria de la empresa (${ctx.timezone}).`, 'help'));
          // Filtro por estado (p. ej. solo «Tarde» al llegar desde el icono de notificaciones).
          const bar = el('div', undefined, 'toolbar'); const status = selector(bar, 'Estado', 'presence-status', ['tarde', 'sin_conectarse', 'a_tiempo', 'temprano', 'sin_actividad', 'actividad_sin_hora', 'no_laborable'].map(id => ({ id, name: label(id) })));
          if ([...status.options].some(o => o.value === presenceStatus)) status.value = presenceStatus;
          const view = el('div'); p.append(bar, view);
          const columns = [...presenceColumns.slice(0, 3), ['Origen de la llegada', r => r.arrival_source === 'door' ? 'Puerta' : r.arrival_source === 'computer' ? 'Computador' : '—'], ...presenceColumns.slice(3)];
          const draw = () => { const shown = status.value ? list.filter(r => matches(r, status.value)) : list; view.replaceChildren(); pagedTable(view, status.value ? `Presencia diaria · ${label(status.value)}` : 'Presencia diaria', columns, shown, 50); csvButton(view, `presencia-${from}-${last}`, columns, shown); };
          status.onchange = draw; draw();
        });
        configLinks(configTab, 'La puntualidad depende de estas pantallas. Se cambian allá y los días se recalculan solos.', [
          ['Horarios', '/horarios.php', 'Hora de entrada y de salida, almuerzo y días laborables de cada horario.'],
          ['Festivos', '/festivos.php', 'Calendarios de festivos por país: un festivo cuenta como «No laborable».'],
          ['Ausencias', '/ausencias.php', 'Vacaciones, incapacidades y permisos aprobados: tampoco cuentan como falta.'],
          ['Entradas por puerta', '/puertas.php?tab=config', 'Qué puertas cuentan como entrada al edificio cuando no hay actividad en el computador.'],
          ['Ajustes del cliente', '/ajustes.php', 'Margen de puntualidad: cuántos minutos después de la entrada se considera «Tarde».']]);
      } else {
        const overview = el('div'), trendBox = el('div'), rankBox = el('div'), appsBox = el('div'); indicators.append(overview, trendBox, rankBox, appsBox);
        const overviewSection = () => section(overview, 'Productividad', async p => { const data = await fresh('productivity', range, values); const list = productivity(p, data), columns = [...productColumns, ...countsColumn(list)]; const daily = el('details'); daily.append(el('summary', 'Ver serie diaria y exportar')); p.append(daily); pagedTable(daily, 'Serie diaria', columns, list); csvButton(daily, `productividad-${from}-${last}`, columns, list); });
        const rankSection = () => section(rankBox, 'Ranking individual', async p => {
            const data = rows(await fresh('people', range, values)).map(r => ({ ...r, ...r.totals, area: areaOf(r.user_id) }));
            const average = field => { const measured = data.map(r => r[field]).filter(numeric); return measured.length ? measured.reduce((a, b) => a + b, 0) / measured.length : null; };
            metrics(p, [['Personas con actividad', data.filter(r => r.active_seconds > 0).length], ['Constancia promedio', percent(average('constancy_pct'))], ['Trabajo profundo promedio', hours(average('deep_work_seconds'))], ['Cambios de aplicación promedio', numeric(average('context_switches')) ? fmt.format(average('context_switches')) : 'Sin dato']]);
            const bar = el('div', undefined, 'toolbar'); const order = selector(bar, 'Ordenar por', 'ranking', [
              { id: 'productivity_percent', name: 'Productividad' }, { id: 'focus_score', name: 'Focus' }, { id: 'constancy_pct', name: 'Constancia' },
              { id: 'deep_work_seconds', name: 'Trabajo profundo' }, { id: 'context_switches', name: 'Cambios' }, { id: 'days_with_activity', name: 'Días' }, { id: 'area', name: 'Área' }, { id: 'display_name', name: 'Persona' },
            ]); order.querySelector('option').remove(); order.value = 'productivity_percent';
            const direction = selector(bar, 'Orden', 'ranking-direction', [{ id: 'desc', name: 'Mayor a menor' }, { id: 'asc', name: 'Menor a mayor' }]); direction.querySelector('option').remove(); direction.value = 'desc';
            const view = el('div'); p.append(bar, view);
            const columns = [['Persona', memberLink], ['Área actual', 'area'], ['Productividad', r => ratio(r.productivity_percent, true, r)], ['Focus', r => ratio(r.focus_score, true, r)], ['Constancia', r => percent(r.constancy_pct)], ['Trabajo profundo', r => hours(r.deep_work_seconds)], ['Cambios', 'context_switches'], ['Días con actividad', 'days_with_activity']];
            const draw = () => {
              const key = order.value, sign = direction.value === 'asc' ? 1 : -1;
              const sorted = [...data].sort((a, b) => a[key] == null ? (b[key] == null ? 0 : 1) : b[key] == null ? -1 : sign * (typeof a[key] === 'string' ? a[key].localeCompare(b[key], 'es') : a[key] - b[key]));
              view.replaceChildren(); pagedTable(view, 'Personas por productividad', columns, sorted, 25); csvButton(view, `ranking-${from}-${last}`, columns, sorted);
            }; order.onchange = direction.onchange = draw; draw();
            const areas = new Map();
            for (const r of data) { if (!areas.has(r.area)) areas.set(r.area, { area: r.area, people: 0, active: 0, rows: [] }); const a = areas.get(r.area); a.people++; a.active += r.active_seconds; a.rows.push(r); }
            // Por área: suma de tiempos ÷ suma de jornadas de sus personas (no promedio de porcentajes).
            const ranked = [...areas.values()].map(a => { const j = jornada(a.rows); return { ...a, ...j, productivity: j.productivity_percent, score: j.focus_score }; }).sort((a, b) => (b.productivity ?? -1) - (a.productivity ?? -1));
            pagedTable(p, 'Ranking por área actual', [['Área', 'area'], ['Personas', 'people'], ['Tiempo en uso', a => hours(a.active)], ['Productividad', a => ratio(a.productivity, true, a)], ['Focus', a => ratio(a.score, true, a)], ...countsColumn(ranked)], ranked, 25);
            p.append(el('p', `${FORMULA_HELP} «Trabajo profundo» es el tiempo productivo en bloques de 25 minutos o más. El área corresponde a la asignación actual. Constancia solo se muestra cuando existe una medición; no se sustituye por cero.`, 'help'));
          });
        const trendSection = () => section(trendBox, 'Tendencia de 8 semanas', async p => {
            const start = shiftDay(range.to, -56), middle = shiftDay(range.to, -28);
            const chunks = await Promise.all([fresh('productivity', { from: start, to: middle }, values), fresh('productivity', { from: middle, to: range.to }, values)]);
            const daily = chunks.flatMap(c => c.series), weekly = [];
            for (let i = 0; i < 8; i++) {
              const day = shiftDay(start, i * 7), end = shiftDay(day, 7), days = daily.filter(d => d.day >= day && d.day < end);
              weekly.push({ day, ...jornada(days) });
            }
            p.append(el('p', `Ocho períodos de siete días hasta ${dayText(last)}. Cada punto suma los tiempos y la jornada esperada de esa semana (no promedia sus días); los huecos son semanas sin jornada o sin datos.`, 'help'));
            chart(p, weekly, 'semana');
            pagedTable(p, 'Por semana', [['Semana desde', 'day'], ['Jornada esperada', r => hours(r.workday_expected_seconds)], ['Productividad', r => ratio(r.productivity_percent, true, r)], ['Focus', r => ratio(r.focus_score, true, r)], ...countsColumn(weekly)], weekly);
          });
        // Indicadores pide de a dos consultas como máximo: productividad y ranking, después la tendencia y al final las aplicaciones.
        loaders.indicadores = async () => { await Promise.all([overviewSection(), rankSection()]); await trendSection(); await apps(appsBox, range, values, true, fresh); };
        // Capa 2: lo que hizo cada persona en UN día (la misma consulta del ranking, pedida para ese día).
        loaders.dia = () => section(dayTab, 'Productividad por día y persona', async p => {
            const columns = [['Persona', memberLink], ['Área actual', 'area'], ['En uso', r => hours(r.active_seconds)], ['Encendido sin uso', r => hours(r.idle_seconds)], ['Jornada esperada', r => hours(r.workday_expected_seconds)],
              ['Productividad', r => ratio(r.productivity_percent, false, r)], ['Focus', r => ratio(r.focus_score, false, r)], ['Trabajo profundo', r => hours(r.deep_work_seconds)], ['Cambios', 'context_switches'], ['Último evento', r => time(r.last_activity)]];
            const load = async day => rows(await fresh('people', { from: day, to: shiftDay(day, 1) }, values)).map(r => ({ ...r, ...r.totals, area: areaOf(r.user_id) })).sort((a, b) => a.display_name.localeCompare(b.display_name, 'es'));
            const first = await load(last);
            const bar = el('div', undefined, 'toolbar'); const pick = dayPicker(bar, 'report-day');
            const view = el('div'); p.append(el('p', 'Una fila por persona con lo que hizo ese día. Cambia el día para ver otro del período consultado; los filtros de arriba siguen aplicando.', 'help'), bar, view);
            const show = (day, data) => { view.replaceChildren(); pagedTable(view, `Personas · ${dayText(day)}`, columns, data, 25); csvButton(view, `productividad-dia-${day}`, columns, data); };
            show(last, first);
            pick.onchange = async () => { const day = pick.value; pick.disabled = true; try { const data = await load(day); if (pick.value === day) show(day, data); } catch (e) { view.replaceChildren(); error(view, e); } finally { pick.disabled = false; } };
          });
        // Capa 1: cada ventana de una persona en un día. No se carga sola: son miles de filas por persona.
        const record = panel(recordTab, 'Cronología de ventanas');
        if (!users.data) record.append(el('p', 'Tu cuenta no puede listar personas: abre la ficha de la persona y usa su pestaña «Línea de tiempo».', 'notice'));
        else {
          record.append(el('p', 'Cada ventana que estuvo al frente, en orden, para una persona y un día. Elige los dos y pulsa «Consultar».', 'help'));
          const bar = el('div', undefined, 'toolbar');
          // Mismas personas que cuentan los reportes: activas, salvo «Incluir inactivos» o la persona elegida en el buscador.
          const listed = users.data.filter(u => u.status === 'active' || values.include_inactive || u.id === values.user_id).map(u => ({ id: u.id, display_name: u.status === 'active' ? u.display_name : `${u.display_name} (inactiva)` }));
          const who = selector(bar, 'Persona', 'record-user', listed.sort((a, b) => a.display_name.localeCompare(b.display_name, 'es')), 'display_name');
          who.querySelector('option').textContent = 'Elige una persona'; who.value = values.user_id || '';
          const pick = dayPicker(bar, 'record-day');
          const consult = el('button', 'Consultar', 'primary'); consult.type = 'button'; bar.append(consult);
          const view = el('div'); record.append(bar, view);
          const draw = async () => {
            view.replaceChildren();
            if (!who.value) { empty(view, 'Elige una persona para ver su cronología.'); return; }
            consult.disabled = true;
            try { await timeline(view, who.value, pick.value); view.append(link('Abrir la ficha de la persona', `/miembro.php?id=${encodeURIComponent(who.value)}&tab=registro`)); }
            catch (e) { error(view, e); } finally { consult.disabled = false; }
          };
          consult.onclick = draw; loaders.registro = async () => { if (who.value) await draw(); };
        }
        configLinks(configTab, 'La productividad depende de estas pantallas. Se cambian allá y los días se recalculan solos.', [
          ['Clasificación de apps', '/clasificacion.php', 'Qué aplicaciones y sitios cuentan como productivos, neutros o poco productivos.'],
          ['Horarios', '/horarios.php', 'La jornada esperada de cada persona: contra ella se miden la productividad y el focus.'],
          ['Festivos', '/festivos.php', 'Un festivo no tiene jornada esperada.'],
          ['Ausencias', '/ausencias.php', 'Una ausencia aprobada descuenta la jornada esperada de ese día.'],
          ['Personas', '/usuarios.php', 'Cargos que no se monitorean y el interruptor de monitoreo de cada persona.']]);
      }
      // Se muestra (y consulta) solo la pestaña elegida; las demás consultan cuando se abren.
      try { tabs.activate(keep || 'indicadores'); await open(tabs.current()); }
      finally { if (version === runs) submit.disabled = false; }
      if (version !== runs || !alive()) return;
      executed.at = new Intl.DateTimeFormat('es-CO', { timeStyle: 'short' }).format(new Date()).replace(/\.$/, '');
      sync();
    }
    form.onsubmit = event => { event.preventDefault(); if (alive()) run(); };
    await run();
  } else if (page === 'member') {
    // Ficha de la persona por capas (Koichi 2026-11-13). Indicadores y Por día comparten un solo período (ctx.period lo
    // guarda entre pestañas); Registro es la cronología de un día; Equipo resume sus equipos y enlaza a la ficha de cada
    // uno: las acciones remotas, actualizaciones, controles y órdenes viven solo en la ficha del equipo.
    const id = ctx.user?.id || new URLSearchParams(location.search).get('id'); if (!isUuid(id)) throw new Error('Selecciona una persona desde Personas.');
    const u = ctx.user || await get(`/users/${id}`);
    const activeTab = ctx.subtab || 'indicadores';
    const usesPeriod = ['indicadores', 'dia'].includes(activeTab);
    const rangeBar = el('form', undefined, 'toolbar person-period'); const period = periodControls(rangeBar, today, shiftDay, ctx.period?.value, true);
    const submit = el('button', 'Consultar', 'primary'); submit.type = 'submit'; rangeBar.append(submit); if (usesPeriod) host.append(rangeBar);
    const kpis = el('div'); host.append(kpis);
    const panels = el('div'); host.append(panels); let cycle = 0;
    const tip = (section, text, about) => section.querySelector('h2')?.append(infoTip(text, about));
    async function renderMember() {
      const range = period.range(); if (!range) return; const version = ++cycle;
      submit.disabled = true; kpis.replaceChildren(); panels.replaceChildren();
      const [act, devices, schedules] = await Promise.all([
        usesPeriod ? optional(query(`/users/${id}/activity`, range), false) : {},
        activeTab === 'equipo' ? optional(query(devicesPath, { user_id: id })) : {},
        activeTab === 'indicadores' ? optional('/schedules') : {},
      ]);
      if (!alive() || cycle !== version) return;
      const canActivity = ![401, 403].includes(act.error?.status);
      if (usesPeriod && !canActivity) kpis.append(el('p', 'Tu cuenta no puede consultar la actividad de esta persona (requiere el permiso de ver reportes).', 'notice'));
      else if (usesPeriod && !act.data) error(kpis, act.error);
      const tab = (key, title) => { const p = panel(panels, title); p.id = `panel-${key}`; return p; };
      if (activeTab === 'indicadores' && act.data) {
        rows(act.data); const days = act.data.data, t = act.data.totals; if (!t) throw invalid(); const punctual = days.filter(d => ['a_tiempo', 'temprano', 'tarde'].includes(d.status));
        // Las cinco tarjetas caben en una fila (Koichi 2026-11-14), así que los valores van cortos. Primera actividad: con el
        // período de un solo día basta la hora («8:44 a. m.»); con varios días lleva delante la fecha en pequeño («13/11»).
        // La fecha completa queda al pasar el cursor. Sin días laborables dice «Sin jornada» (antes «…en el período»).
        const firstSeen = days.map(d => d.first_activity).filter(Boolean).sort()[0];
        let firstShort = time(firstSeen);
        if (firstSeen) {
          const part = options => new Intl.DateTimeFormat('es-CO', { timeZone: ctx.timezone, ...options }).format(new Date(firstSeen));
          firstShort = el('span'); firstShort.title = time(firstSeen);
          if (shiftDay(range.from, 1) !== range.to) firstShort.append(el('span', part({ day: 'numeric', month: 'numeric' }), 'metric-date'));
          firstShort.append(part({ hour: 'numeric', minute: '2-digit' }));
        }
        // Nada llegó de su equipo en el período (2026-11-24): «Sin datos» y desde cuándo, en vez de ceros que parecen no trabajo.
        const blank = t.days_reported === 0;
        if (blank) kpis.append(el('p', noDataText(act.data.contact, time), 'notice'));
        metrics(kpis, [['Primera actividad', firstShort],['Horas activas', days.length && !blank ? hours(t.active_seconds) : 'Sin datos'], ['Productividad', blank ? 'Sin datos' : ratio(t.productivity_percent, false, t), FORMULA_HELP], ['Focus', blank ? 'Sin datos' : ratio(t.focus_score, false, t), 'Tiempo productivo más tiempo en apps neutras o sin clasificar ÷ jornada esperada.'], ['Puntualidad', punctual.length ? percent(punctual.filter(d => d.status !== 'tarde').length * 100 / punctual.length) : 'Sin dato', 'Sobre días laborables con actividad']]);
        const summary = tab('indicadores', 'Tiempo del período');
        tip(summary, 'Las llamadas ya forman parte del tiempo en uso. La entrada simulada está incluida en inactivo. «Sin dato» indica que el agente no midió la franja completa.', 'el tiempo del período');
        if (schedules.data) { const s = schedules.data.find(s => s.id === (u.effective_schedule_id || u.schedule_id)); details(summary, [['Horario', s ? `${s.name} · ${s.start_local}–${s.end_local} · ${s.timezone}` : 'Sin horario disponible'], ['Días', s ? s.days.map(d => ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'][d - 1]).join(', ') : 'Sin dato']]); } else dependency(summary, schedules, 'Horario');
        if (blank) summary.append(el('p', 'Sin datos del equipo en este período.', 'help'));
        else {
          simulatedNotice(summary, t.simulated_seconds); chart(summary, days, 'día', true);
          metrics(summary, [['En uso', hours(t.active_seconds)], ['Inactivo', hours(t.idle_seconds)], ['Bloqueado', hours(t.locked_seconds)], ['Entrada simulada', hours(t.simulated_seconds)], ['Constancia', percent(t.constancy_pct)]]);
          details(summary, [['Trabajo profundo (bloques de 25 min o más)', hours(t.deep_work_seconds)], ['En apps poco productivas', hours(t.distraction_seconds)], ['Cambios de contexto', t.context_switches],
            ['Horario laboral (en uso)', hours(t.work_hours_active_seconds)], ['Almuerzo (en uso)', hours(t.lunch_active_seconds)], ['Fuera de horario (en uso)', hours(t.after_hours_active_seconds)], ['En llamadas', hours(t.call_seconds)]]);
          await apps(summary, range, { user_id: id });
        }
        const windows = tab('ventanas', 'Ventanas visitadas');
        await section(windows, 'Aplicaciones y sitios', async p => {
          const data = rows(await get(query(`/users/${id}/windows`, range)));
          const select = el('select'); select.setAttribute('aria-label', 'Ordenar ventanas');
          const columns = [['App', 'process_name'], ['Sitio', 'site'], ['En uso', 'active_seconds'], ['Abierta sin uso', 'idle_seconds'], ['Veces al frente', 'sessions']];
          columns.forEach(([title, key]) => select.append(new Option(title, key)));
          select.value = 'active_seconds'; const direction = el('button', 'Descendente'); direction.type = 'button'; let asc = false;
          const view = el('div'); p.append(select, direction, view);
          const draw = () => { view.replaceChildren(); const key = select.value; const sorted = [...data].sort((a, b) => (typeof a[key] === 'number' ? a[key] - b[key] : String(a[key] || '').localeCompare(String(b[key] || ''), 'es')) * (asc ? 1 : -1)); pagedTable(view, 'Ventanas · solo app y sitio', columns.map(([title, key]) => [title, r => key.endsWith('seconds') ? hours(r[key]) : r[key] || '—']), sorted, 25); };
          select.onchange = draw; direction.onclick = () => { asc = !asc; direction.textContent = asc ? 'Ascendente' : 'Descendente'; draw(); }; draw();
        });
      }
      if (activeTab === 'dia' && act.data) {
        rows(act.data);
        const daily = tab('dia', 'Actividad diaria');
        tip(daily, 'Una fila por día del período. Las llamadas son parte del tiempo activo; no se suman de nuevo.', 'la actividad diaria');
        const columns = [...productColumns, ['Horario laboral', r => hours(r.work_hours_active_seconds)], ['Almuerzo', r => hours(r.lunch_active_seconds)], ['Fuera de horario', r => hours(r.after_hours_active_seconds)], ['Llamadas', r => hours(r.call_seconds)], ['Primer ingreso', r => time(r.first_activity)], ['Último evento', r => time(r.last_activity)]]
          .map(([name, value]) => ['Día', 'Primer ingreso', 'Último evento'].includes(name) ? [name, value] : [name, r => r.reported === false ? 'Sin datos' : cellValue(r, value)]);
        pagedTable(daily, 'Actividad diaria', columns, act.data.data);
        csvButton(daily, `actividad-${id}-${range.from}`, columns, act.data.data);
        const presence = tab('presencia', 'Llegada y salida');
        tip(presence, 'Primera y última actividad observadas en el computador; no son registros de login ni marcaciones manuales.', 'la llegada y la salida');
        details(presence, [['Días sin actividad', act.data.data.filter(d => d.status === 'sin_actividad').length]]);
        pagedTable(presence, 'Llegada y salida por día', presenceColumns.slice(1), act.data.data);
      }
      if (activeTab === 'registro') {
        const box = tab('linea', 'Línea de tiempo');
        const day = el('input'); day.type = 'date'; day.value = today(); const dayLabel = el('label', 'Día'); dayLabel.append(day); const consult = el('button', 'Consultar día'); consult.type = 'button'; const view = el('div'); box.append(dayLabel, consult, view);
        const drawTimeline = async () => { if (!day.value) return; consult.disabled = true; view.replaceChildren(); try { await timeline(view, id, day.value); } catch (e) { error(view, e); } finally { consult.disabled = false; } };
        consult.onclick = drawTimeline; await drawTimeline();
      }
      if (activeTab === 'equipo') {
        const equipment = tab('equipo', 'Equipos de la persona');
        if (devices.error) error(equipment, devices.error);
        else if (!devices.data.length) {
          empty(equipment, 'Esta persona no tiene equipos asignados.');
          if (ctx.canIntake) equipment.append(link('Registrar equipos', '/alta.php'));
        } else {
          tip(equipment, 'Las acciones remotas, las actualizaciones, los controles y el historial de órdenes están en la ficha de cada equipo: ábrela desde su nombre.', 'los equipos de la persona');
          details(equipment, [['Conexión', connectionLabel(connectionState(devices.data))]]);
          pagedTable(equipment, 'Equipos asignados', [['Equipo', r => link(r.hostname, `/equipo.php?id=${encodeURIComponent(r.id)}`)], ['Estado', r => label(r.status)], ['Conexión', r => connectionLabel(connectionState([r]))],
            ['Versión', r => r.agent_version ? `v${r.agent_version}` : 'Sin versión'], ['Última conexión', r => time(r.last_seen_at)], ['Sistema', r => r.os_edition || 'Sin dato']], devices.data);
        }
      }
      submit.disabled = false;
    }
    rangeBar.onsubmit = e => {
      e.preventDefault();
      // El período elegido vale para toda la ficha: la otra pestaña que lo usa se vuelve a consultar al abrirla.
      if (ctx.period && period.range()) { ctx.period.value = period.state(); ctx.period.changed?.(activeTab); }
      renderMember().catch(e => { error(kpis, e); submit.disabled = false; });
    };
    await renderMember();
  } else if (page === 'policies') {
    const [policies, org, users, devices] = await Promise.all([allPages('/policies'), optional('/organization'), optional('/users'), optional(devicesPath)]);
    const p = panel(host, 'Políticas y alcance'); dependency(p, org, 'Organización'); dependency(p, users, 'Personas'); dependency(p, devices, 'Equipos');
    function target(r) { if (r.target_type === 'tenant') return document.getElementById('tenant-name').textContent || 'Empresa'; const list = ['area', 'site'].includes(r.target_type) ? org.data : r.target_type === 'user' ? users.data : devices.data; const found = list?.find(x => x.id === r.target_id); return found?.name || found?.display_name || found?.hostname || r.target_id; }
    function ruleList(r) { const d = el('details'); d.append(el('summary', `${r.rules.length} reglas`)); const list = el('ul'); r.rules.forEach(rule => list.append(el('li', `${label(rule.effect)} · ${rule.kind} · ${rule.targets.join(', ') || 'Sin destinos'} · Prioridad ${rule.priority}`))); d.append(list); return d; }
    pagedTable(p, 'Asignaciones de políticas', [['Política', 'name'], ['Scope', r => label(r.target_type)], ['Aplica a', target], ['Estado', r => r.enabled ? 'Habilitada' : 'Inactiva'], ['Reglas', ruleList], ['Versión', 'version']], policies);
    p.append(el('p', 'Las asignaciones se combinan según su scope. Consulta la ficha de una persona para ver las reglas efectivas y su origen.', 'help'));
  }
}
