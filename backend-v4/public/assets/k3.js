import { api, isUuid, setTenant, readSession, saveSession, refreshCsrf, goToLogin, errorMessage, chosenClient, rememberClient, PLATFORM_TENANT } from './api.js';
import { asChoices, mountAccount, followClientChange } from './account.js';
import { infoTip } from './info-tip.js';
import './menu.js';
import { mountLocation, mountLocationRule, mountSiteLocation } from './location.js';
import { enhance } from './tablekit.js';
import { applyNavAccess, loadAccess, allowed, canSeeOnboarding } from './nav-access.js';
import { scopeSummary, sameAccess, scopeConditions, scopeChips, SCOPE_RULE, TEAM_LABEL } from './access-scope.js';
import { wireDialog, confirmBox, noticeBox, feedback } from './dialogs.js';
import { coordinator, coverageText } from './coordinator.js';
import { canConfigureHardening, loadHardeningAccess, loadHardeningSettings, hardeningSummary, openHardeningSettings, withReauth, canceled } from './hardening-settings.js';
import { LOG_COMPONENTS } from './log-components.js';
import { codeNode } from './result-codes.js';
import { onboardingPage, returnBand, AUDIT_LABELS as ONBOARDING_AUDIT } from './onboarding.js';
import { evaluate as evaluateOnboarding, count as countSteps, nextPending as nextPendingStep, STATUS as ONBOARDING_STATUS } from './onboarding-state.js';
import { canConfigureUnlockPin, mountUnlockPin } from './unlock-pin.js';
import { canConfigureWindowsSecurity, mountWindowsSecurity } from './windows-security.js';
import { mountNotifications } from './notifications.js';
import { protectionPage } from './protection.js';
import { powerSchedulesPage } from './power-schedules.js';
import { mountIntegrations } from './integrations.js';
import { SCOPE_LABEL, CHOICES, CHOICE_LABEL, NOTHING, unsupportedRules, describeRule, itemize as itemizeRules, parseDomains, ruleChoices, buildRules, policySaveError, rulesTab } from './policy-rules.js';

// Pantallas con el diseño nuevo (orden de K3, estilo v4 índigo): Sedes, Organización y Asignaciones. Datos reales
// de la API; lo que la cuenta no puede ver se explica en vez de mostrarse vacío.
const $ = id => document.getElementById(id);
const page = document.body.dataset.page;
const el = (tag, text, className) => { const n = document.createElement(tag); if (text !== undefined && text !== null) n.textContent = text; if (className) n.className = className; return n; };
const when = v => v ? new Intl.DateTimeFormat('es-CO', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(v)) : 'Sin registro';
const pct = v => v === null || v === undefined || Number.isNaN(v) ? 'Sin dato' : `${new Intl.NumberFormat('es-CO', { maximumFractionDigits: 1 }).format(v)} %`;
// Productividad sobre la jornada esperada: sin jornada en el período, o con jornada y sin datos del equipo (2026-11-24), no hay porcentaje.
const jornadaPct = (productive, expected, days = 0) => expected > 0 ? pct(Math.min(100, 100 * productive / expected)) : days > 0 ? 'Sin datos' : 'Sin jornada en el período';
const kinds = { firm: 'Firma', company: 'Empresa interna', site: 'Sede', area: 'Área', position: 'Cargo' };
// Paises de las sedes (las remotas son "Remoto - <pais>"): de ahi sale el calendario de festivos de cada persona.
const COUNTRIES = [['CO', 'Colombia'], ['US', 'Estados Unidos'], ['HN', 'Honduras'], ['MX', 'México'], ['PE', 'Perú'], ['EC', 'Ecuador'], ['PA', 'Panamá'], ['CR', 'Costa Rica'], ['GT', 'Guatemala'], ['SV', 'El Salvador'], ['ES', 'España'], ['DO', 'República Dominicana'], ['NI', 'Nicaragua'], ['VE', 'Venezuela'], ['BO', 'Bolivia'], ['CL', 'Chile'], ['AR', 'Argentina'], ['UY', 'Uruguay'], ['PY', 'Paraguay'], ['BR', 'Brasil'], ['PR', 'Puerto Rico'], ['CA', 'Canadá']];
const countryName = code => code ? (COUNTRIES.find(([c]) => c === code)?.[1] || code) : '—';
// Ciudad de la sede: texto con sugerencias de las ya usadas (la base compara sin mayusculas ni tildes).
function cityInput(value, org) {
  const i = document.createElement('input'); i.maxLength = 80; i.value = value || ''; i.placeholder = 'Ej.: Cali';
  const list = document.createElement('datalist'); list.id = `cities-${Math.random().toString(36).slice(2)}`;
  [...new Set((org || []).filter(o => o.kind === 'site' && o.city).map(o => o.city))].sort((a, b) => a.localeCompare(b, 'es')).forEach(c => list.append(new Option(c)));
  i.setAttribute('list', list.id); document.body.append(list);
  return i;
}
// Ayuda común de «País» al crear o editar una sede (Organización y Sedes).
const SITE_COUNTRY_HINT = 'El país define el calendario automático de festivos de las personas de esta sede (salvo quien tenga un calendario propio). Sin país, usan el calendario predeterminado del cliente.';
const placeOf = site => site ? [site.city, site.country_code ? countryName(site.country_code) : null].filter(Boolean).join(', ') || '—' : '—';
function countrySelect(value, empty = 'Sin país') { const s = document.createElement('select'); s.append(new Option(empty, '')); COUNTRIES.forEach(([c, n]) => s.append(new Option(n, c))); s.value = value || ''; return s; }
const online = d => d.status === 'active' && d.last_seen_at && Date.now() - Date.parse(d.last_seen_at) <= 5 * 60 * 1000;
let tenant;

function fail(error) { $('page-error').textContent = error instanceof Error && !(error.status) ? error.message : errorMessage(error); $('page-error').hidden = false; $('page-status').textContent = ''; }
function done() { $('page-status').textContent = `Actualizado a las ${new Intl.DateTimeFormat('es-CO', { timeStyle: 'short' }).format(new Date()).replace(/\.$/, '')}.`; }
// Resultado de una acción en la región de estado de la página (role=status): se anuncia sin mover el foco.
function announce(text) { done(); $('page-error').hidden = true; $('page-status').textContent = `${text} ${$('page-status').textContent}`; }
function surface(title, parent = $('page-content')) {
  const s = el('section', undefined, 'surface'); const head = el('div', undefined, 'section-head'); head.append(el('h2', title)); s.append(head); parent.append(s); return s;
}
function empty(parent, title, text) { const box = el('div', undefined, 'empty'); box.append(el('h2', title), el('p', text)); parent.append(box); }
function badge(text, tone) { return el('span', text, `badge ${tone || ''}`.trim()); }
function kpis(items, parent = $('page-content')) {
  const dl = el('dl', undefined, 'kpis');
  // La explicación de cada indicador va detrás de un icono «i» junto a su título (no como texto en la tarjeta).
  for (const [label, value, note] of items) { const box = el('div', undefined, 'kpi'); const t = el('dt', label); if (note) t.append(infoTip(note, label)); box.append(t, el('dd', value)); dl.append(box); }
  parent.append(dl);
}
// Texto buscable: sin tildes, sin mayúsculas y con espacios normalizados.
const searchFold = v => String(v ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLocaleLowerCase('es').replace(/\s+/g, ' ').trim();
// Texto visible de una celda (string o nodo), sin botones ni controles de acciones.
function cellText(v) {
  if (v === null || v === undefined) return '';
  if (!(v instanceof Node)) return String(v);
  const c = v.cloneNode(true);
  if (c.querySelectorAll) c.querySelectorAll('button, select, input, textarea, .actions').forEach(x => x.remove());
  return c.matches?.('button, select, input, textarea') ? '' : (c.textContent || '');
}
// Estado de cada tabla por pantalla y cliente (revisión UX M2): búsqueda, filtros, orden y página se guardan en
// localStorage y se recuperan al volver a la pantalla o al redibujarla después de guardar. Sin almacenamiento (o con un
// valor dañado) la tabla arranca como siempre.
const tableKey = name => `keeper.table.${page}.${tenant || '-'}.${name}`;
function readTableState(key) { try { const v = JSON.parse(localStorage.getItem(key) || 'null'); return v && typeof v === 'object' && !Array.isArray(v) ? v : {}; } catch { return {}; } }
function writeTableState(key, value) { try { localStorage.setItem(key, JSON.stringify(value)); } catch { /* sin almacenamiento */ } }
// Tabla con filtro de texto y, opcionalmente, un select por columna. `search` (fila → textos) agrega
// campos de la entidad que la búsqueda debe encontrar aunque no se vean o se dibujen como nodos.
// `selection` ({ set, key, label, bar, onChange }) agrega una casilla por fila y otra en el encabezado que marca o
// desmarca las filas visibles (con búsqueda y filtros aplicados); `bar` se agrega a la barra y onChange(visibles) avisa.
// `stateKey` nombra el estado guardado (por defecto el título); null no guarda nada (tablas dentro de diálogos).
// Cambiar búsqueda o filtros vuelve a la primera página y conserva el orden; «Limpiar filtros» vuelve a los valores
// iniciales de los filtros y también conserva el orden.
// defaultSort ({ name, dir }): orden inicial cuando no hay uno guardado (p. ej. festivos del año, del más próximo al más lejano).
function table(parent, caption, columns, rows, { filters = [], search: searchFields, selection = null, stateKey = caption, defaultSort = null } = {}) {
  if (selection) {
    const { set, key, label } = selection;
    // Casillas por clave (tablekit ordena y pagina moviendo las filas: el orden del DOM no sirve para ubicarlas).
    selection.boxes = new Map();
    columns = [['', r => { const c = el('input'); c.type = 'checkbox'; c.checked = set.has(key(r)); c.setAttribute('aria-label', `Seleccionar a ${label(r)}`); selection.boxes.set(key(r), c);
      c.addEventListener('change', () => { if (c.checked) set.add(key(r)); else set.delete(key(r)); selection.sync?.(); }); return c; }], ...columns];
  }
  const key = stateKey ? tableKey(stateKey) : null;
  const saved = key ? readTableState(key) : {};
  const savedFilters = saved.filters && typeof saved.filters === 'object' && !Array.isArray(saved.filters) ? saved.filters : {};
  const st = { sort: saved.sort && typeof saved.sort.name === 'string' ? { name: saved.sort.name, dir: saved.sort.dir > 0 ? 1 : -1 } : defaultSort, page: Number.isInteger(saved.page) && saved.page > 0 ? saved.page : 0 };
  const bar = el('div', undefined, 'toolbar');
  const search = el('input'); search.type = 'search'; search.placeholder = 'Buscar';
  if (typeof saved.term === 'string') search.value = saved.term;
  const searchLabel = el('label', 'Buscar'); searchLabel.append(search); bar.append(searchLabel);
  // Un filtro puede traer valor inicial ([etiqueta, getter, inicial]); si no hay filas con ese valor queda en Todos.
  // Un valor guardado que ya no existe en las filas se ignora.
  const selects = filters.map(([label, getter, initial]) => {
    const l = el('label', label); const s = el('select'); s.append(new Option('Todos', ''));
    [...new Set(rows.map(getter).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'es')).forEach(v => s.append(new Option(v, v)));
    const has = v => [...s.options].some(o => o.value === v);
    const start = initial && has(initial) ? initial : '';
    s.value = typeof savedFilters[label] === 'string' && has(savedFilters[label]) ? savedFilters[label] : start;
    l.append(s); bar.append(l); return [s, getter, label, start];
  });
  const clear = el('button', 'Limpiar filtros', 'link-button table-clear'); clear.type = 'button';
  bar.append(clear);
  if (selection?.bar) bar.append(selection.bar);
  parent.append(bar);
  const filtered = () => !!search.value.trim() || selects.some(([s, , , start]) => s.value !== start);
  const persist = () => { if (key) writeTableState(key, { term: search.value, filters: Object.fromEntries(selects.map(([s, , label]) => [label, s.value])), sort: st.sort, page: st.page }); };
  const wrap = el('div', undefined, 'table-wrap'); wrap.tabIndex = 0; parent.append(wrap);
  let all = null, shownNow = [];
  if (selection) {
    selection.sync = () => {
      const n = shownNow.filter(r => selection.set.has(selection.key(r))).length;
      if (all) { all.checked = n > 0 && n === shownNow.length; all.indeterminate = n > 0 && n < shownNow.length; }
      selection.boxes.forEach((c, k) => { c.checked = selection.set.has(k); });
      selection.onChange?.(shownNow);
    };
  }
  const hay = new Map();
  const haystack = r => {
    if (!hay.has(r)) {
      const parts = columns.filter(([name]) => name && name !== 'Acciones').map(([, get]) => cellText(get(r)));
      if (searchFields) parts.push(...[].concat(searchFields(r)).filter(x => x !== null && x !== undefined));
      hay.set(r, searchFold(parts.join(' ')));
    }
    return hay.get(r);
  };
  const render = () => {
    const term = searchFold(search.value);
    const shown = rows.filter(r => selects.every(([s, g]) => !s.value || g(r) === s.value) && (!term || haystack(r).includes(term)));
    wrap.replaceChildren(); shownNow = shown; all = null; selection?.boxes.clear();
    clear.disabled = !filtered();
    if (wrap.nextElementSibling?.classList?.contains('tablekit-pager')) wrap.nextElementSibling.remove();
    if (!shown.length) {
      empty(wrap, 'Sin resultados', 'No hay resultados con estos filtros.');
      if (filtered()) { const again = el('button', 'Limpiar filtros'); again.type = 'button'; again.addEventListener('click', reset); wrap.querySelector('.empty').append(again); }
      selection?.sync(); return;
    }
    const t = el('table'); t.append(el('caption', `${caption} · ${shown.length} de ${rows.length}`));
    const head = el('thead'); const hr = el('tr'); columns.forEach(([name]) => { const th = el('th', name); th.scope = 'col'; hr.append(th); }); head.append(hr);
    if (selection) {
      all = el('input'); all.type = 'checkbox'; all.setAttribute('aria-label', 'Seleccionar o quitar todas las filas visibles');
      all.addEventListener('change', () => { shownNow.forEach(r => { if (all.checked) selection.set.add(selection.key(r)); else selection.set.delete(selection.key(r)); }); selection.sync(); });
      hr.firstElementChild.append(all);
    }
    const body = el('tbody');
    for (const r of shown) {
      const tr = el('tr');
      for (const [, get] of columns) { const v = get(r); const td = el('td'); if (v instanceof Node) td.append(v); else td.textContent = v ?? '—'; tr.append(td); }
      body.append(tr);
    }
    t.append(head, body); wrap.append(t);
    // Orden y página los maneja tablekit: recibe lo guardado y avisa cada cambio.
    t.kitInit = { sort: st.sort, page: st.page };
    t.addEventListener('kit:change', e => { st.sort = e.detail.sort; st.page = e.detail.page; persist(); });
    enhance(t);
    selection?.sync();
  };
  const changed = () => { st.page = 0; render(); persist(); };
  function reset() {
    search.value = ''; selects.forEach(([s, , , start]) => { s.value = start; });
    changed(); search.focus();
  }
  clear.addEventListener('click', reset);
  search.addEventListener('input', changed); selects.forEach(([s]) => s.addEventListener('change', changed)); render();
}
async function allPages(path, company) {
  const out = []; let cursor = null;
  do {
    const url = new URL(path, location.origin); url.searchParams.set('limit', '100'); if (cursor) url.searchParams.set('cursor', cursor);
    const r = await api('GET', url.pathname + url.search, company ? { tenant: company } : {}); out.push(...r.data); cursor = r.next_cursor;
  } while (cursor);
  return out;
}
async function optional(promise) { try { return await promise; } catch (e) { if ([401, 403].includes(e.status)) return null; throw e; } }
function names(org) { return new Map(org.map(o => [o.id, o.name])); }

async function sites() {
  const today = new Date(); const from = new Date(today); from.setDate(today.getDate() - 6); const to = new Date(today); to.setDate(today.getDate() + 1);
  const day = d => d.toISOString().slice(0, 10);
  const [org, users, devices, people] = await Promise.all([allPages('/organization'), allPages('/users'), optional(allPages(`/tenants/${tenant}/devices`)),
    optional(api('GET', `/reports/people?from=${day(from)}&to=${day(to)}`))]);
  const siteList = org.filter(o => o.kind === 'site' && o.active);
  const totals = new Map((people?.data || []).map(p => [p.user_id, p.totals]));
  const byUser = new Map(); (devices || []).filter(d => d.status === 'active').forEach(d => { if (!byUser.has(d.user_id)) byUser.set(d.user_id, []); byUser.get(d.user_id).push(d); });
  const rows = siteList.map(site => {
    const members = users.filter(u => u.site_id === site.id && u.status === 'active');
    const devs = members.flatMap(u => byUser.get(u.id) || []);
    // Productividad de la sede: tiempo productivo ÷ jornada esperada de sus personas (fórmula 2026-10-09), sumando, no promediando.
    const sum = members.reduce((acc, u) => { const t = totals.get(u.id); if (t) { acc.active += t.active_seconds; acc.productive += t.workday_productive_seconds || 0; acc.expected += t.workday_expected_seconds || 0; acc.days += t.person_days_expected || 0; acc.reported += t.person_days_reported || 0; } return acc; }, { active: 0, productive: 0, expected: 0, days: 0, reported: 0 });
    return { site, members: members.length, devices: devs.length, online: devs.filter(online).length, productive: sum.productive, expected: sum.expected, days: sum.days, reported: sum.reported, productivity: sum.expected ? Math.min(100, 100 * sum.productive / sum.expected) : null, hours: sum.active / 3600 };
  });
  const allDevs = (devices || []).filter(d => d.status === 'active');
  // Cuántos entraron en el porcentaje (días-persona de los 7 días); sin los conteos, nada.
  const counted = (days, reported) => coverageText({ person_days_expected: days, person_days_reported: reported, no_data_percent: 100 * (days - reported) / days }, 7);
  const add = field => rows.reduce((a, r) => a + r[field], 0);
  kpis([['Sedes activas', String(siteList.length)], ['Personas', String(users.filter(u => u.status === 'active').length)],
    ['Equipos en línea', devices ? `${allDevs.filter(online).length} / ${allDevs.length}` : 'Sin acceso', 'Con señal en los últimos 5 minutos'],
    ['Productividad (7 días)', people ? jornadaPct(add('productive'), add('expected'), add('days')) : 'Sin acceso', `Tiempo en apps productivas ÷ jornada esperada (horario menos almuerzo, festivos y ausencias). ${counted(add('days'), add('reported'))}`]]);
  const action = $('page-action'); action.textContent = 'Crear sede'; action.hidden = false;
  action.addEventListener('click', () => {
    const { dialog, body, ok, show } = dialogShell('Crear sede');
    const name = labeled(body, 'Nombre de la sede', el('input')); name.maxLength = 120;
    // Sin país por defecto (igual que en Organización): elegirlo decide el calendario de festivos.
    const country = labeled(body, 'País', countrySelect(''), `${SITE_COUNTRY_HINT} Para quien trabaja desde casa crea una sede "Remoto – <país>".`);
    const city = labeled(body, 'Ciudad', cityInput('', []), 'Ciudades sugeridas del país elegido; también puedes escribir una nueva. Sirve para ver y filtrar personas por ciudad.');
    const fillCities = () => { const list = $(city.getAttribute('list')); list.replaceChildren(); [...new Set(org.filter(o => o.kind === 'site' && o.city && (o.country_code || '') === country.value).map(o => o.city))].sort((a, b) => a.localeCompare(b, 'es')).forEach(c => list.append(new Option(c))); };
    country.addEventListener('change', fillCities); fillCities();
    body.append(el('p', 'Después la asignas a las personas en Personas (o llega sola desde AZC One si One manda en las sedes).', 'help'));
    ok.textContent = 'Crear sede';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault(); if (!name.value.trim()) { show('Escribe el nombre.'); return; }
      ok.disabled = true;
      try { await api('POST', '/organization', { body: { kind: 'site', name: name.value.trim(), parent_id: null, active: true, country_code: country.value || null, city: city.value.trim() || null } }); dialog.close(); location.reload(); }
      catch (e) { show(e); ok.disabled = false; }
    });
    dialog.showModal();
  });
  if (!siteList.length) { empty(surface('Sedes'), 'Aún no hay sedes', 'Crea la primera con "Crear sede".'); return; }
  const cards = el('div', undefined, 'three'); $('page-content').append(cards);
  for (const r of rows) {
    const s = surface(r.site.name, cards); mountSiteLocation(s, r.site.id); s.append(el('p', 'Operación de sede', 'eyebrow'));
    const big = el('p', devices ? `${r.online} ` : '—', 'kpi-inline'); big.append(el('small', devices ? `en línea / ${r.devices}` : 'sin acceso a equipos')); s.append(big);
    s.append(el('p', `${placeOf(r.site)} · ${r.members} personas · productividad ${jornadaPct(r.productive, r.expected, r.days)}`, 'help')); if (counted(r.days, r.reported)) s.append(el('p', counted(r.days, r.reported), 'help'));
  }
  table(surface('Detalle por sede'), 'Sedes', [['Sede', r => r.site.name], ['Ciudad', r => r.site.city || '—'], ['País', r => countryName(r.site.country_code)], ['Personas', r => String(r.members)], ['Equipos', r => String(r.devices)],
    ['En línea', r => devices ? String(r.online) : '—'], ['Uso real, horas (7 días)', r => people ? r.hours.toFixed(1) : '—'], ['Productividad', r => people ? jornadaPct(r.productive, r.expected, r.days) : '—']], rows);
}

// Organización: una pestaña por tipo, activas por defecto y "+ Nueva …" con el tipo de la pestaña (revisión UX ORG-1/3/4/5).
// Firmas solo aparece mientras existan: no se migran a empresas internas. La pestaña elegida se recuerda por cliente.
const ORG_TABS = [
  { kind: 'company', label: 'Empresas internas', create: '+ Nueva empresa interna', title: 'Nueva empresa interna', submit: 'Crear empresa interna', plural: 'empresas internas',
    help: 'Las empresas que emplean a las personas (AZC Legal, BilingueLaw…). Pueden compartir sedes. En Inicio y Reportes, sin filtro se ve todo el cliente; con filtro, solo una empresa interna, un país o una sede.' },
  { kind: 'site', label: 'Sedes', create: '+ Nueva sede', title: 'Nueva sede', submit: 'Crear sede', plural: 'sedes',
    help: 'Las sedes pueden ser compartidas por varias empresas internas. El país de la sede define el calendario automático de festivos de sus personas.' },
  { kind: 'area', label: 'Áreas', create: '+ Nueva área', title: 'Nueva área', submit: 'Crear área', plural: 'áreas',
    help: 'Las personas apuntan a la unidad, no a su nombre: si renombras un área, todas las personas de esa área la ven con el nombre nuevo.' },
  { kind: 'position', label: 'Cargos', create: '+ Nuevo cargo', title: 'Nuevo cargo', submit: 'Crear cargo', plural: 'cargos',
    help: 'Las personas apuntan al cargo, no a su nombre: si renombras un cargo, todas las personas con ese cargo lo ven con el nombre nuevo.' },
  { kind: 'firm', label: 'Firmas', create: null, plural: 'firmas',
    help: 'Firmas registradas antes de las empresas internas. Se conservan mientras existan; para una unidad nueva que emplea personas usa Empresas internas.' },
];
const orgFold = s => (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLocaleLowerCase('es').trim();
const NO_COUNTRY = '-';

// Revisión UX M1 (ORG-2/4): «Depende de» con buscador agrupado por tipo y ruta legible; al editar no se ofrecen la unidad
// ni sus descendientes (harían un círculo; la API también lo valida). No hay matriz de tipos: solo se ordenan los grupos.
const PARENT_ORDER = { site: ['company', 'site', 'area', 'position', 'firm'], area: ['site', 'company', 'area', 'position', 'firm'], position: ['area', 'site', 'company', 'position', 'firm'] };
const ORG_TREE_HELP = 'Dependencia organizativa: cada unidad aparece bajo la unidad de la que depende («Depende de»); primero las que no dependen de ninguna. No es un árbol de permisos: cambiar una dependencia no mueve personas ni cambia accesos.';
let orgPickerSeq = 0;

// Ruta legible por parent_id ("Tequendama › Agentes de servicio"); se corta si los datos tuvieran un círculo.
function orgPath(o, map) {
  const parts = []; const seen = new Set();
  for (let x = o; x && !seen.has(x.id); x = x.parent_id ? map.get(x.parent_id) : null) { seen.add(x.id); parts.unshift(x.name); }
  return parts.join(' › ');
}
function orgDescendants(org, id) {
  const kids = new Map();
  for (const o of org) if (o.parent_id) kids.set(o.parent_id, [...(kids.get(o.parent_id) || []), o.id]);
  const out = new Set([id]); const stack = [id];
  while (stack.length) for (const c of kids.get(stack.pop()) || []) if (!out.has(c)) { out.add(c); stack.push(c); }
  return out;
}
const orgSitesIn = (org, country) => org.filter(o => o.kind === 'site' && (!country || (country === NO_COUNTRY ? !o.country_code : o.country_code === country)));
const orgFillCities = (list, org, country) => { list.replaceChildren(); [...new Set(orgSitesIn(org, country).map(o => o.city).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'es')).forEach(c => list.append(new Option(c))); };
// Selector de dependencia (combobox con lista agrupada). Ofrece unidades activas; conserva el valor actual aunque
// no esté en la lista (p. ej. una superior inactiva) hasta que se elija otro.
function orgParentPicker(parent, { org, kind, value = '', excludeId = null, help }) {
  const map = new Map(org.map(o => [o.id, o]));
  const banned = excludeId ? orgDescendants(org, excludeId) : new Set();
  const order = PARENT_ORDER[kind] || ORG_TABS.map(t => t.kind);
  const candidates = org.filter(x => x.active && !banned.has(x.id)).map(x => ({ id: x.id, kind: x.kind, name: x.name, path: orgPath(x, map) }));
  const uid = `org-parent-${++orgPickerSeq}`;
  const box = el('div', undefined, 'org-picker');
  const input = el('input'); input.id = uid; input.type = 'text'; input.autocomplete = 'off'; input.placeholder = 'Buscar por nombre o ruta';
  input.setAttribute('role', 'combobox'); input.setAttribute('aria-autocomplete', 'list'); input.setAttribute('aria-expanded', 'false'); input.setAttribute('aria-controls', `${uid}-list`);
  const label = el('label', 'Depende de'); label.append(input);
  const list = el('div', undefined, 'org-picker-list'); list.id = `${uid}-list`; list.setAttribute('role', 'listbox'); list.setAttribute('aria-label', 'Unidades de las que puede depender'); list.hidden = true;
  box.append(label, list); parent.append(box);
  if (help) parent.append(el('p', help, 'help'));
  let selected = value || ''; let typed = false; let opts = []; let at = -1; let swallowEscape = false;
  const textOf = id => !id ? 'Sin dependencia' : (map.get(id) ? orgPath(map.get(id), map) : 'Unidad no disponible');
  input.value = textOf(selected);
  const setActive = i => {
    opts.forEach(o => o.classList.remove('active')); at = i;
    if (i >= 0 && opts[i]) { opts[i].classList.add('active'); input.setAttribute('aria-activedescendant', opts[i].id); opts[i].scrollIntoView?.({ block: 'nearest' }); }
    else input.removeAttribute('aria-activedescendant');
  };
  const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); typed = false; input.value = textOf(selected); };
  const choose = id => { selected = id; close(); };
  const option = (to, id, name, path) => {
    const o = el('div', undefined, 'org-picker-option'); o.id = `${uid}-o${opts.length}`; o.dataset.value = id;
    o.setAttribute('role', 'option'); o.setAttribute('aria-selected', String(id === selected));
    o.append(el('span', name)); if (path && path !== name) o.append(el('small', path));
    o.addEventListener('mousedown', e => e.preventDefault()); o.addEventListener('click', () => choose(id));
    to.append(o); opts.push(o);
  };
  const fill = () => {
    const term = typed ? orgFold(input.value) : '';
    list.replaceChildren(); opts = [];
    if (!term || orgFold('Sin dependencia').includes(term)) option(list, '', 'Sin dependencia', '');
    for (const k of order) {
      const tabLabel = ORG_TABS.find(t => t.kind === k)?.label || kinds[k];
      const items = candidates.filter(c => c.kind === k && (!term || orgFold(`${c.path} ${tabLabel} ${kinds[k]}`).includes(term))).sort((a, b) => a.path.localeCompare(b.path, 'es'));
      if (!items.length) continue;
      const g = el('div', undefined, 'org-picker-group'); g.setAttribute('role', 'group');
      const h = el('div', tabLabel, 'org-picker-head'); h.id = `${uid}-g-${k}`; g.setAttribute('aria-labelledby', h.id); g.append(h);
      items.forEach(c => option(g, c.id, c.name, c.path)); list.append(g);
    }
    if (!opts.length) list.append(el('p', 'Sin coincidencias. Prueba con otro nombre.', 'org-picker-empty'));
    setActive(typed ? (opts.length ? 0 : -1) : opts.findIndex(o => o.dataset.value === selected));
  };
  const open = () => { if (!list.hidden) return; fill(); list.hidden = false; input.setAttribute('aria-expanded', 'true'); };
  input.addEventListener('click', open);
  input.addEventListener('focus', () => input.select());
  input.addEventListener('input', () => { typed = true; fill(); list.hidden = false; input.setAttribute('aria-expanded', 'true'); });
  input.addEventListener('keydown', e => {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault(); if (list.hidden) { open(); return; }
      if (opts.length) setActive((at + (e.key === 'ArrowDown' ? 1 : -1) + opts.length) % opts.length);
    } else if (e.key === 'Enter' && !list.hidden) { e.preventDefault(); if (at >= 0) choose(opts[at].dataset.value); }
    else if (e.key === 'Escape' && !list.hidden) { e.preventDefault(); e.stopPropagation(); swallowEscape = true; setTimeout(() => { swallowEscape = false; }); close(); }
  });
  // Escape cierra la lista, no el diálogo.
  input.closest('dialog')?.addEventListener('cancel', e => { if (swallowEscape) e.preventDefault(); });
  box.addEventListener('focusout', e => { if (!box.contains(e.relatedTarget)) close(); });
  return { input, get value() { return selected; } };
}
// Diálogo «Nueva sede/área/cargo/empresa interna» con el tipo fijo: lo usan Organización y el alta y la ficha de
// personas («+ Nueva área» sin salir del formulario). onCreated recibe la unidad que devolvió la API.
// Si el tipo lo administra una fuente externa (p. ej. AZC One), crearlo aquí lo rechaza la API (managed_by_source):
// se avisa antes de llenar el formulario. Sin permiso para ver las fuentes se abre el formulario y decide la API.
const UNIT_DOMAINS = { firm: 'firmas', company: 'empresas', site: 'sedes', area: 'areas', position: 'cargos' };
async function unitOwner(kind) {
  const [domains, sources] = await Promise.all([optional(api('GET', '/data-domains')), optional(api('GET', '/data-sources'))]);
  const d = domains?.data?.find(x => x.domain === UNIT_DOMAINS[kind]);
  return d?.source_id ? (sources?.data?.find(x => x.id === d.source_id)?.name || 'una fuente externa') : null;
}
async function openOrgCreate({ kind, org, country: suggested = '', city: suggestedCity = '', onCreated }) {
  const tab = ORG_TABS.find(t => t.kind === kind);
  let owner = null;
  try { owner = await unitOwner(kind); } catch { owner = null; }
  if (owner) {
    await noticeBox({ title: tab.title, message: `Este cliente recibe sus ${tab.plural} desde ${owner}: se crean allá y llegan aquí en la próxima sincronización.` });
    return;
  }
  const { dialog, body, ok, show } = dialogShell(tab.title); ok.textContent = tab.submit;
  const name = labeled(body, 'Nombre', el('input')); name.maxLength = 120;
  let country = null, city = null;
  if (kind === 'site') {
    country = labeled(body, 'País', countrySelect(suggested), SITE_COUNTRY_HINT);
    city = labeled(body, 'Ciudad', cityInput(suggestedCity, orgSitesIn(org, suggested || NO_COUNTRY)), 'Ciudades sugeridas del país elegido; también puedes escribir una nueva.');
    if (suggested) body.append(el('p', 'País y ciudad sugeridos por el filtro actual: revísalos antes de crear.', 'help'));
    country.addEventListener('change', () => orgFillCities($(city.getAttribute('list')), org, country.value || NO_COUNTRY));
  }
  const parent = orgParentPicker(body, { org, kind, help: 'Opcional. Por ejemplo, un área que pertenece a una sede, o un cargo que depende de un área.' });
  dialog.querySelector('form').addEventListener('submit', async ev => {
    ev.preventDefault(); if (!name.value.trim()) { show('Escribe el nombre.'); return; }
    ok.disabled = true;
    try {
      const created = await api('POST', '/organization', { body: { kind, name: name.value.trim(), parent_id: parent.value || null, active: true, ...(country ? { country_code: country.value || null, city: city.value.trim() || null } : {}) } });
      dialog.close(); onCreated(created);
    } catch (e) { show(e); ok.disabled = false; }
  });
  dialog.showModal(); name.focus();
}
async function organization() {
  let org = await allPages('/organization');
  // null = la cuenta no puede consultar Personas: el conteo es "No disponible", nunca cero.
  const users = await optional(allPages('/users'));
  const usedBy = o => users ? users.filter(u => u.status === 'active' && [u.firm_id, u.company_id, u.site_id, u.area_id, u.position_id].includes(o.id)).length : null;
  // Por cliente: pestaña (clave histórica) y vista, agrupación y filtros (JSON). Un dato dañado se ignora.
  const storeKey = `keeper.organization.tab.${tenant}`;
  const viewKey = `keeper.organization.view.${tenant}`;
  const state = { tab: null, view: 'list', group: false, inactive: false, term: '', country: '', city: '' };
  try {
    state.tab = localStorage.getItem(storeKey);
    const saved = JSON.parse(localStorage.getItem(viewKey) || 'null');
    if (saved && typeof saved === 'object') {
      state.view = saved.view === 'tree' ? 'tree' : 'list'; state.group = saved.group === true; state.inactive = saved.inactive === true;
      for (const k of ['term', 'country', 'city']) if (typeof saved[k] === 'string') state[k] = saved[k].slice(0, 120);
    }
  } catch { /* sin almacenamiento o dato dañado */ }
  const persist = () => {
    try {
      if (state.tab) localStorage.setItem(storeKey, state.tab);
      localStorage.setItem(viewKey, JSON.stringify({ view: state.view, group: state.group, inactive: state.inactive, term: state.term, country: state.country, city: state.city }));
    } catch { /* sin almacenamiento */ }
  };
  const collapsed = new Set();
  const tabsShown = () => ORG_TABS.filter(t => t.kind !== 'firm' || org.some(o => o.kind === 'firm'));
  const current = () => tabsShown().find(t => t.kind === state.tab) || tabsShown()[0];
  const action = $('page-action');
  let notice = null;
  const tell = text => { if (!notice) { fail(new Error(text)); return; } notice.textContent = text; notice.hidden = false; notice.scrollIntoView?.({ block: 'nearest' }); };
  const quiet = () => { if (notice) notice.hidden = true; $('page-error').hidden = true; };
  const sitesIn = country => org.filter(o => o.kind === 'site' && (!country || (country === NO_COUNTRY ? !o.country_code : o.country_code === country)));
  const citiesOf = country => [...new Set(sitesIn(country).map(o => o.city).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'es'));
  const fillCities = (list, country) => { list.replaceChildren(); citiesOf(country).forEach(c => list.append(new Option(c))); };
  const unitMap = () => new Map(org.map(o => [o.id, o]));
  const pathOf = orgPath;
  const descendantsOf = id => orgDescendants(org, id);
  const kindRank = o => ORG_TABS.findIndex(t => t.kind === o.kind);
  const byKindName = (a, b) => kindRank(a) - kindRank(b) || a.name.localeCompare(b.name, 'es');

  const render = () => {
    const tab = current(); state.tab = tab.kind; const tree = state.view === 'tree';
    persist();
    action.textContent = tab.create || ''; action.hidden = tree || !tab.create;
    const content = $('page-content'); content.replaceChildren();
    const active = org.filter(o => o.active);
    kpis([['Unidades activas', String(active.length), 'Las mismas que listan las pestañas (sin inactivas)'],
      ['Unidades inactivas', String(org.length - active.length), 'Se ven con «Incluir inactivas»'],
      ['Personas activas', users ? String(users.filter(u => u.status === 'active').length) : 'No disponible', users ? 'Visibles para tu cuenta' : 'Tu cuenta no puede consultar Personas'],
      ['Sedes activas sin país', String(active.filter(o => o.kind === 'site' && !o.country_code).length), 'Usan el calendario de festivos predeterminado del cliente']]);
    const views = el('div', undefined, 'view-switch'); views.setAttribute('role', 'group'); views.setAttribute('aria-label', 'Vista de Organización');
    views.append(el('span', 'Vista', 'view-switch-label'));
    for (const [v, text] of [['list', 'Por tipo'], ['tree', 'Dependencias']]) {
      const b = el('button', text); b.type = 'button'; b.id = `org-view-${v}`; b.setAttribute('aria-pressed', String(state.view === v));
      b.addEventListener('click', () => { if (state.view === v) return; state.view = v; quiet(); render(); $(`org-view-${v}`)?.focus(); });
      views.append(b);
    }
    content.append(views);
    if (!tree) {
      const tabs = el('div', undefined, 'tabs'); tabs.setAttribute('role', 'tablist'); tabs.setAttribute('aria-label', 'Tipo de unidad'); content.append(tabs);
      const shownTabs = tabsShown();
      for (const t of shownTabs) {
        const n = active.filter(o => o.kind === t.kind).length;
        const b = el('button', `${t.label} `); b.type = 'button'; b.id = `org-tab-${t.kind}`; b.dataset.kind = t.kind;
        b.append(el('span', String(n), 'tab-count'));
        b.setAttribute('role', 'tab'); b.setAttribute('aria-selected', String(t === tab)); b.setAttribute('aria-controls', 'org-panel'); b.tabIndex = t === tab ? 0 : -1;
        b.setAttribute('aria-label', `${t.label}: ${n} activas`);
        b.addEventListener('click', () => { if (t === current()) return; state.tab = t.kind; state.term = state.country = state.city = ''; quiet(); render(); $(`org-tab-${t.kind}`)?.focus(); });
        b.addEventListener('keydown', e => {
          const i = shownTabs.indexOf(t); const next = e.key === 'ArrowRight' ? shownTabs[(i + 1) % shownTabs.length] : e.key === 'ArrowLeft' ? shownTabs[(i - 1 + shownTabs.length) % shownTabs.length] : null;
          if (next) { e.preventDefault(); $(`org-tab-${next.kind}`).click(); }
        });
        tabs.append(b);
      }
    }
    const s = surface(tree ? 'Dependencias' : tab.label); s.id = 'org-panel';
    if (!tree) { s.setAttribute('role', 'tabpanel'); s.setAttribute('aria-labelledby', `org-tab-${tab.kind}`); }
    s.append(el('p', tree ? ORG_TREE_HELP : tab.help, 'help'));
    notice = el('p', '', 'error-text'); notice.setAttribute('role', 'alert'); notice.hidden = true; s.append(notice);

    const sites = !tree && tab.kind === 'site';
    const bar = el('div', undefined, 'toolbar');
    const search = el('input'); search.type = 'search'; search.value = state.term; search.placeholder = tree ? 'Nombre, tipo o ruta' : 'Nombre o dependencia';
    const searchLabel = el('label', 'Buscar'); searchLabel.append(search); bar.append(searchLabel);
    let country = null, city = null;
    if (sites) {
      country = el('select'); country.append(new Option('Todos', ''), new Option('Sin país', NO_COUNTRY));
      [...new Set(sitesIn('').map(o => o.country_code).filter(Boolean))].map(c => [c, countryName(c)]).sort((a, b) => a[1].localeCompare(b[1], 'es')).forEach(([c, n]) => country.append(new Option(n, c)));
      country.value = state.country; if (country.value !== state.country) state.country = '';
      const cl = el('label', 'País'); cl.append(country); bar.append(cl);
      city = el('input'); city.type = 'search'; city.value = state.city; city.placeholder = 'Cualquiera'; city.maxLength = 80;
      const list = el('datalist'); list.id = 'org-city-filter'; city.setAttribute('list', list.id); fillCities(list, state.country);
      const ci = el('label', 'Ciudad'); ci.append(city, list); bar.append(ci);
      country.addEventListener('change', () => { state.country = country.value; state.city = city.value = ''; fillCities(list, state.country); renderTable(); });
      city.addEventListener('input', () => { state.city = city.value; renderTable(); });
    }
    const inactiveBox = el('input'); inactiveBox.type = 'checkbox'; inactiveBox.checked = state.inactive;
    const il = el('label', undefined, 'check'); il.append(inactiveBox, ' Incluir inactivas'); bar.append(il);
    if (sites) {
      const groupBox = el('input'); groupBox.type = 'checkbox'; groupBox.checked = state.group; groupBox.id = 'org-group-sites';
      const gl = el('label', undefined, 'check'); gl.append(groupBox, ' Agrupar por ubicación'); bar.append(gl);
      groupBox.addEventListener('change', () => { state.group = groupBox.checked; renderTable(); });
    }
    const clear = el('button', 'Limpiar filtros'); clear.type = 'button'; clear.id = 'org-clear'; bar.append(clear);
    s.append(bar);
    const wrap = el('div', undefined, 'table-wrap'); wrap.tabIndex = 0; s.append(wrap);
    if (sites) s.append(el('p', 'Cada sede aparece una sola vez, aunque la compartan varias empresas internas. «Sin ubicación»: sedes sin país.', 'help'));
    s.append(el('p', users ? '«Personas activas»: personas activas con esta unidad que tu cuenta puede ver. Desactivar o eliminar revisa además personas inactivas y otros usos.'
      : 'Tu cuenta no puede consultar Personas: el número de personas no está disponible (no significa que la unidad esté libre).', 'help'));
    search.addEventListener('input', () => { state.term = search.value; renderTable(); });
    inactiveBox.addEventListener('change', () => { state.inactive = inactiveBox.checked; renderTable(); });
    clear.addEventListener('click', () => {
      state.term = state.country = state.city = ''; state.inactive = false; search.value = ''; inactiveBox.checked = false;
      if (country) { country.value = city.value = ''; fillCities($('org-city-filter'), ''); }
      renderTable(); search.focus();
    });

    const n = names(org);
    const parentName = o => o.parent_id ? (n.get(o.parent_id) || '—') : 'Sin dependencia';
    const peopleCell = o => users ? String(usedBy(o)) : 'No disponible';
    const columns = [[tab.kind === 'site' ? 'Sede' : 'Nombre', o => o.name], ...(tab.kind === 'site' ? [['Ciudad y país', o => placeOf(o)]] : []),
      ['Depende de', parentName], ['Personas activas', peopleCell], ['Estado', o => badge(o.active ? 'Activa' : 'Inactiva', o.active ? 'good' : '')], ['Acciones', o => actions(o)]];
    const matches = o => {
      if (tab.kind === 'site') {
        if (state.country === NO_COUNTRY ? o.country_code : state.country && o.country_code !== state.country) return false;
        if (orgFold(state.city) && !orgFold(o.city).includes(orgFold(state.city))) return false;
      }
      const term = orgFold(state.term);
      return !term || [o.name, parentName(o), tab.kind === 'site' ? placeOf(o) : ''].some(v => orgFold(v).includes(term));
    };
    const noRows = (ofKind, pool, plural, create) => {
      const box = el('div', undefined, 'empty');
      const inactiveOnly = ofKind - pool;
      if (!ofKind) box.append(el('h2', `Aún no hay ${plural}`), el('p', create ? `Crea la primera para asignarla a las personas con «${create}».` : 'No hay registros de este tipo.'));
      else if (!pool) box.append(el('h2', `No hay ${plural} activas`), el('p', `Hay ${inactiveOnly} inactiva${inactiveOnly === 1 ? '' : 's'}: marca «Incluir inactivas» para verlas.`));
      else {
        box.append(el('h2', 'Sin resultados'), el('p', 'No hay resultados con estos filtros.'));
        const again = el('button', 'Limpiar filtros'); again.type = 'button'; again.addEventListener('click', () => clear.click()); box.append(again);
      }
      wrap.append(box);
    };
    const rowOf = (r, cols) => {
      const tr = el('tr'); tr.dataset.id = r.id;
      for (const [, get] of cols) { const v = get(r); const td = el('td'); if (v instanceof Node) td.append(v); else td.textContent = v ?? '—'; tr.append(td); }
      return tr;
    };
    const headOf = cols => { const head = el('thead'); const hr = el('tr'); cols.forEach(([name]) => { const th = el('th', name); th.scope = 'col'; hr.append(th); }); head.append(hr); return head; };
    // Fila de grupo plegable (País o Ciudad) dentro de la tabla de Sedes agrupada.
    const groupRow = (body, key, label, count, city, note) => {
      const open = !collapsed.has(key);
      const tr = el('tr', undefined, city ? 'group-row city' : 'group-row'); const th = el('th'); th.colSpan = columns.length; tr.append(th);
      const b = el('button', undefined, 'group-toggle'); b.type = 'button'; b.dataset.group = key; b.setAttribute('aria-expanded', String(open));
      const caret = el('span', open ? '▾' : '▸', 'group-caret'); caret.setAttribute('aria-hidden', 'true');
      b.append(caret, el('span', label, 'group-label'), el('span', `${count} ${count === 1 ? 'sede' : 'sedes'}`, 'group-count'));
      b.addEventListener('click', () => {
        if (open) collapsed.add(key); else collapsed.delete(key);
        renderTable(); [...wrap.querySelectorAll('button[data-group]')].find(x => x.dataset.group === key)?.focus();
      });
      th.append(b); if (note) th.append(el('small', note, 'group-note'));
      body.append(tr); return open;
    };
    const renderGrouped = (body, rows) => {
      const groups = new Map();
      for (const r of rows) {
        const gk = r.country_code || NO_COUNTRY;
        if (!groups.has(gk)) groups.set(gk, { key: gk, label: r.country_code ? countryName(r.country_code) : 'Sin ubicación', rows: [], cities: new Map() });
        const g = groups.get(gk); g.rows.push(r);
        const ck = orgFold(r.city);
        if (!g.cities.has(ck)) g.cities.set(ck, { key: `${gk}|${ck}`, label: r.city || 'Sin ciudad', rows: [] });
        const c = g.cities.get(ck); c.rows.push(r);
        // Misma ciudad escrita distinto («cali» / «Cali»): un grupo, rotulado con la forma con mayúscula si existe.
        if (r.city && c.label === c.label.toLocaleLowerCase('es') && r.city !== r.city.toLocaleLowerCase('es')) c.label = r.city;
      }
      const ordered = [...groups.values()].sort((a, b) => (a.key === NO_COUNTRY) - (b.key === NO_COUNTRY) || a.label.localeCompare(b.label, 'es'));
      for (const g of ordered) {
        const pending = g.key === NO_COUNTRY;
        if (!groupRow(body, `c:${g.key}`, g.label, g.rows.length, false, pending ? 'Sin país: usan el calendario de festivos predeterminado del cliente.' : '')) continue;
        if (pending) { g.rows.forEach(r => body.append(rowOf(r, columns))); continue; }
        const cities = [...g.cities.values()].sort((a, b) => (a.key.endsWith('|')) - (b.key.endsWith('|')) || a.label.localeCompare(b.label, 'es'));
        for (const c of cities) if (groupRow(body, `c:${c.key}`, c.label, c.rows.length, true)) c.rows.forEach(r => body.append(rowOf(r, columns)));
      }
    };
    // Vista Dependencias: el parent_id tal cual. Con búsqueda se muestran también las unidades de las que dependen los resultados.
    const renderTree = () => {
      const map = unitMap(); const term = orgFold(state.term);
      const hit = o => (state.inactive || o.active) && (!term || [o.name, pathOf(o, map), kinds[o.kind]].some(v => orgFold(v).includes(term)));
      const pool = org.filter(o => state.inactive || o.active).length;
      const show = new Set(); let hits = 0;
      for (const o of org) {
        if (!hit(o)) continue; hits++;
        for (let x = o; x && !show.has(x.id); x = x.parent_id ? map.get(x.parent_id) : null) show.add(x.id);
      }
      wrap.replaceChildren();
      if (!hits) { noRows(org.length, pool, 'unidades', null); return; }
      const kids = new Map(); const roots = [];
      for (const o of org) {
        if (!show.has(o.id)) continue;
        if (o.parent_id && map.has(o.parent_id)) kids.set(o.parent_id, [...(kids.get(o.parent_id) || []), o]); else roots.push(o);
      }
      const cols = [['Unidad', null], ['Tipo', o => o.kind === 'site' && placeOf(o) !== '—' ? `${kinds[o.kind]} · ${placeOf(o)}` : (kinds[o.kind] || o.kind)],
        ['Personas activas', peopleCell], ['Estado', o => badge(o.active ? 'Activa' : 'Inactiva', o.active ? 'good' : '')], ['Acciones', o => actions(o)]];
      const t = el('table', undefined, 'org-tree');
      t.append(el('caption', `${hits} de ${pool} unidades ${state.inactive ? '(activas e inactivas)' : 'activas'}${show.size > hits ? ' · en gris, las unidades de las que dependen' : ''}`));
      t.append(headOf(cols));
      const body = el('tbody'); const drawn = new Set();
      const add = (o, depth) => {
        if (drawn.has(o.id)) return; drawn.add(o.id);
        const tr = rowOf(o, cols.slice(1)); tr.dataset.depth = String(depth); if (!hit(o)) tr.classList.add('context-row');
        const name = el('div', undefined, 'tree-name'); name.style.setProperty('--depth', String(depth));
        if (depth) { const branch = el('span', '└', 'tree-branch'); branch.setAttribute('aria-hidden', 'true'); name.append(branch); }
        name.append(el('span', o.name));
        if (depth) name.append(el('span', `, depende de ${map.get(o.parent_id).name}`, 'sr-only'));
        else if (o.parent_id && !map.has(o.parent_id)) name.append(el('small', 'Depende de una unidad que tu cuenta no ve.'));
        const td = el('td'); td.append(name); tr.prepend(td); body.append(tr);
        for (const c of (kids.get(o.id) || []).sort(byKindName)) add(c, depth + 1);
      };
      roots.sort((a, b) => Boolean(a.parent_id) - Boolean(b.parent_id) || byKindName(a, b)).forEach(o => add(o, 0));
      for (const o of org) if (show.has(o.id) && !drawn.has(o.id)) add(o, 0);
      t.append(body); wrap.append(t);
    };
    const renderTable = () => {
      clear.disabled = !(state.term || state.inactive || (sites && (state.country || state.city))); persist();
      if (tree) { renderTree(); return; }
      const ofKind = org.filter(o => o.kind === tab.kind);
      const pool = ofKind.filter(o => state.inactive || o.active);
      const rows = pool.filter(matches).sort((a, b) => (b.active - a.active) || a.name.localeCompare(b.name, 'es'));
      wrap.replaceChildren();
      if (!rows.length) { noRows(ofKind.length, pool.length, tab.plural, tab.create); return; }
      const grouped = sites && state.group;
      const t = el('table'); t.append(el('caption', `${rows.length} de ${pool.length} ${tab.plural} ${state.inactive ? '(activas e inactivas)' : 'activas'}${grouped ? ' · agrupadas por país y ciudad' : ''}`));
      const body = el('tbody');
      if (grouped) renderGrouped(body, rows); else rows.forEach(r => body.append(rowOf(r, columns)));
      t.append(headOf(columns), body); wrap.append(t);
    };
    renderTable();
  };
  const save = async (o, changes) => {
    const body = { kind: o.kind, name: o.name, parent_id: o.parent_id, active: o.active, ...changes };
    const updated = await api('PATCH', `/organization/${o.id}`, { body, ifMatch: o.version });
    org = org.map(x => x.id === o.id ? updated : x); render();
  };
  const parentPicker = (parent, kind, value, excludeId, help) => orgParentPicker(parent, { org, kind, value, excludeId, help });
  const countryHint = SITE_COUNTRY_HINT;
  const actions = o => {
    const box = el('div', undefined, 'row-actions');
    const rename = el('button', 'Editar', 'link-button'); rename.type = 'button';
    rename.addEventListener('click', () => {
      const { dialog, body, ok, show } = dialogShell(`Editar ${o.name}`);
      const name = labeled(body, 'Nombre', el('input')); name.maxLength = 120; name.value = o.name;
      const count = usedBy(o);
      if (count) body.append(el('p', `${count} personas activas tienen esta unidad: verán el nombre nuevo.`, 'help'));
      else if (count === null) body.append(el('p', 'No se puede consultar cuántas personas tienen esta unidad: todas las que la tengan verán el nombre nuevo.', 'help'));
      const parent = parentPicker(body, o.kind, o.parent_id, o.id, 'Por ejemplo, un área que pertenece a una sede, o un cargo que depende de un área. No aparecen esta unidad ni las que dependen de ella: harían un círculo.');
      let country = null, city = null;
      if (o.kind === 'site') {
        country = labeled(body, 'País', countrySelect(o.country_code), countryHint);
        const warn = el('p', 'Cambiar el país puede cambiar el calendario automático de festivos de las personas de esta sede.', 'help'); warn.setAttribute('role', 'status'); warn.hidden = true; body.append(warn);
        city = labeled(body, 'Ciudad', cityInput(o.city, sitesIn(o.country_code || NO_COUNTRY)));
        country.addEventListener('change', () => { warn.hidden = country.value === (o.country_code || ''); fillCities($(city.getAttribute('list')), country.value || NO_COUNTRY); });
      }
      dialog.querySelector('form').addEventListener('submit', async ev => {
        ev.preventDefault(); if (!name.value.trim()) { show('Escribe el nombre.'); return; }
        ok.disabled = true;
        try { await save(o, { name: name.value.trim(), parent_id: parent.value || null, ...(country ? { country_code: country.value || null, city: city.value.trim() || null } : {}) }); dialog.close(); }
        catch (e) { show(e.status === 422 && !e.problem?.detail ? 'Esa dependencia no es válida (por ejemplo, haría un círculo o la unidad superior está inactiva).' : e); ok.disabled = false; }
      });
      dialog.showModal();
    });
    // Desactivar y eliminar quedan en "Más": no son la acción frecuente y la API puede negarlas por usos que el panel no ve.
    const more = el('details', undefined, 'row-more'); more.append(el('summary', 'Más'));
    const menu = el('div'); more.append(menu);
    more.addEventListener('toggle', () => { if (more.open) document.querySelectorAll('details.row-more[open]').forEach(d => { if (d !== more) d.open = false; }); });
    const toggle = el('button', o.active ? 'Desactivar' : 'Activar', 'link-button'); toggle.type = 'button';
    toggle.addEventListener('click', async () => {
      if (o.active && !await confirmBox({ title: `Desactivar ${kinds[o.kind] ? kinds[o.kind].toLowerCase() : 'unidad'}`, message: `¿Desactivar ${o.name}?`, details: ['Deja de ofrecerse para asignar; quien ya la tiene la conserva. Puedes activarla de nuevo cuando quieras.'], okText: 'Desactivar' })) return;
      try { quiet(); await save(o, { active: !o.active }); }
      catch (e) {
        const count = usedBy(o);
        if (e.code === 'org_unit_in_use') tell(`No se puede desactivar «${o.name}». La API indica que todavía la usan personas (activas o inactivas), unidades activas que dependen de ella, alcances de roles o reglas de los equipos${count ? ` (${count} personas activas visibles la tienen asignada)` : ''}. Cámbialo primero en Personas, Roles o Reglas y vuelve a intentarlo.`);
        else if (e.code === 'inactive_org_ancestor') tell(`No se puede activar «${o.name}»: la unidad de la que depende está inactiva. Actívala primero o cambia la dependencia.`);
        else tell(errorMessage(e));
      }
    });
    // Eliminar: desaparece del panel; si el historial la menciona se conserva como eliminada para ese historial.
    const remove = el('button', 'Eliminar', 'link-button danger'); remove.type = 'button';
    remove.addEventListener('click', async () => {
      if (!await confirmBox({ title: `Eliminar ${o.name}`, message: `¿Eliminar "${o.name}"? Desaparece de Organización y de las listas. El historial de quien la tuvo se conserva.`, okText: 'Eliminar', danger: true })) return;
      try { quiet(); await api('DELETE', `/organization/${o.id}`, { ifMatch: o.version }); org = org.filter(x => x.id !== o.id); render(); $('page-status').textContent = `«${o.name}» eliminada.`; }
      catch (e) {
        const uses = (e.problem?.detail || '').match(/^org_unit_in_use:(.+)$/)?.[1];
        tell(uses ? `No se puede eliminar «${o.name}»: la usan ${uses}. Cámbialos primero y vuelve a intentar.` : errorMessage(e));
      }
    });
    menu.append(toggle, remove); box.append(rename, more); return box;
  };
  action.addEventListener('click', () => {
    const tab = current(); if (!tab.create || state.view === 'tree') return;
    // Sin país por defecto: solo se sugiere el del filtro actual, y se dice.
    const suggested = state.country && state.country !== NO_COUNTRY ? state.country : '';
    openOrgCreate({ kind: tab.kind, org, country: suggested, city: suggested && state.city.trim() ? state.city.trim() : '', onCreated: created => {
      org = [...org, created]; quiet();
      // Si la sede cae en un grupo plegado, se despliega para poder verla.
      if (created.kind === 'site') { const gk = created.country_code || NO_COUNTRY; collapsed.delete(`c:${gk}`); collapsed.delete(`c:${gk}|${orgFold(created.city)}`); }
      render();
      const visible = document.querySelector(`#org-panel tr[data-id="${created.id}"]`);
      $('page-status').textContent = visible ? `«${created.name}» creada.` : `«${created.name}» creada, pero no coincide con los filtros de esta vista.`;
    } });
  });
  render();
}

async function assignments() {
  const [org, users, devices] = await Promise.all([optional(allPages('/organization')), allPages('/users'), allPages(`/tenants/${tenant}/devices`)]);
  const n = names(org || []); const people = new Map(users.map(u => [u.id, u]));
  const active = devices.filter(d => d.status === 'active');
  const withoutDevice = users.filter(u => u.status === 'active' && !active.some(d => d.user_id === u.id)).length;
  kpis([['Equipos activos', String(active.length)], ['Personas con equipo', String(new Set(active.map(d => d.user_id)).size)], ['Personas sin equipo', String(withoutDevice)],
    ['En línea', `${active.filter(online).length} / ${active.length}`, 'Con señal en los últimos 5 minutos']]);
  const s = surface('Equipos y personas');
  s.append(el('p', 'Reasignar cambia a quién pertenece el equipo desde este momento: el agente vuelve a iniciar sesión y aplica las reglas de la nueva persona. El historial anterior queda con la persona anterior.', 'help'));
  const row = d => { const u = people.get(d.user_id); return { d, u, site: u ? n.get(u.site_id) : null, area: u ? n.get(u.area_id) : null, position: u ? n.get(u.position_id) : null }; };
  const link = (text, href) => { const a = el('a', text); a.href = href; return a; };
  table(s, 'Asignaciones', [['Persona', r => r.u ? link(r.u.display_name, `/miembro.php?id=${encodeURIComponent(r.u.id)}`) : 'Fuera de tu alcance'],
    ['Equipo', r => link(r.d.hostname, `/equipo.php?id=${encodeURIComponent(r.d.id)}`)], ['Sede', r => r.site || '—'], ['Área', r => r.area || '—'], ['Cargo', r => r.position || '—'],
    ['Última conexión', r => when(r.d.last_seen_at)], ['Acción', r => reassign(r.d)]], active.map(row),
    { filters: [['Sede', r => r.site], ['Área', r => r.area]] });
  function reassign(d) {
    const b = el('button', 'Reasignar', 'link-button'); b.type = 'button';
    b.addEventListener('click', () => {
      const dialog = el('dialog'); const form = el('form');
      form.append(el('h2', `Reasignar ${d.hostname}`));
      const who = el('select'); users.filter(u => u.status === 'active' && u.id !== d.user_id).sort((a, c) => a.display_name.localeCompare(c.display_name, 'es')).forEach(u => who.append(new Option(u.display_name, u.id)));
      const reason = el('input'); reason.maxLength = 500; reason.value = 'Reasignación desde el panel';
      for (const [label, input] of [['Nueva persona', who], ['Motivo', reason]]) { const l = el('label', label); l.append(input); form.append(l); }
      const error = el('p', '', 'error-text'); error.hidden = true;
      const footer = el('div', undefined, 'dialog-footer'); const cancel = el('button', 'Cancelar'); cancel.type = 'button'; const ok = el('button', 'Reasignar', 'primary'); ok.type = 'submit';
      if (!who.options.length) { ok.disabled = true; error.textContent = 'No hay otra persona activa a quien asignarlo.'; error.hidden = false; }
      footer.append(cancel, ok); form.append(error, footer); dialog.append(form); document.body.append(dialog);
      wireDialog(dialog, { error });
      cancel.addEventListener('click', () => dialog.close()); dialog.addEventListener('close', () => dialog.remove());
      form.addEventListener('submit', async ev => {
        ev.preventDefault(); ok.disabled = true;
        try {
          await api('POST', `/devices/${d.id}/assignment`, { body: { user_id: who.value, reason: reason.value.trim() || 'Reasignación desde el panel' }, ifMatch: d.version, idempotencyKey: crypto.randomUUID() });
          dialog.close(); $('page-content').replaceChildren(); await assignments(); done();
        } catch (e) { error.textContent = errorMessage(e); error.hidden = false; ok.disabled = false; }
      });
      dialog.showModal();
    });
    return b;
  }
}

// ---- Cuentas del panel ------------------------------------------------------------------------------------------
const moduleNames = { usuarios: 'Personas', equipos: 'Equipos', reglas: 'Reglas', actividad: 'Actividad', presencia: 'Presencia', reportes: 'Reportes',
  organizacion: 'Organización', horarios: 'Horarios', festivos: 'Festivos', cumplimiento: 'Doble empleo y apps sospechosas', cobertura: 'Cobertura de instalación',
  hardening: 'Seguridad de cuentas de Windows', roles: 'Roles y permisos', empresas: 'Empresa', notificaciones: 'Notificaciones',
  integraciones: 'Integraciones', auditoria: 'Auditoría', operacion: 'Operación del panel', releases: 'Versiones del agente', migration: 'Migración desde K3', permisos: 'Catálogo de permisos' };
// Editor de un acceso: rol (qué puede hacer) + alcance (qué datos ve), con la frase legible al pie (§4 y §5).
// El alcance siempre se muestra y se envía tal cual: cambiar el rol no lo toca, y ampliarlo exige elegirlo.
// groupOnly: cuenta de grupo en otra empresa, solo «todo» o filtros; sin acceso previo no hay alcance por defecto.
// newRole ({ company }): ofrece «+ Nuevo rol» con el editor de Roles. El rol creado se agrega a la lista pero no se
// elige: crear un rol no se lo da a nadie (F11); el borrador del acceso sigue igual.
function accessEditor(parent, { roles, org, current = null, groupOnly = false, newRole = null }) {
  const box = el('fieldset', undefined, 'perm-group'); box.append(el('legend', 'Acceso al panel')); parent.append(box);
  const n = names(org);
  const role = el('select');
  const fillRoles = () => {
    const v = role.value || current?.role_id || '';
    role.replaceChildren(new Option('Elige el rol…', ''));
    roles.filter(r => r.active || r.id === current?.role_id).sort((a, b) => a.name.localeCompare(b.name, 'es'))
      .forEach(r => role.append(new Option(r.active ? r.name : `${r.name} (inactivo)`, r.id)));
    role.value = v;
  };
  fillRoles();
  labeled(box, 'Rol (qué puede hacer)', role);
  if (newRole) {
    const add = el('button', '+ Nuevo rol', 'link-button new-role'); add.type = 'button';
    const made = el('div', '', 'help new-role-note'); made.setAttribute('aria-live', 'polite'); made.hidden = true; box.append(add, made);
    add.addEventListener('click', () => {
      add.disabled = true;
      openRoleEditor(null, { company: newRole.company || null, note: 'Se crea en Roles y permisos. No se le da a nadie al crearlo: después elígelo en «Rol» si quieres darlo aquí.',
        onSaved: created => {
          roles.push(created); fillRoles();
          made.textContent = `Rol «${created.name}» creado. No quedó elegido: elígelo en «Rol» si quieres darlo.`; made.hidden = false; role.focus();
        } }).catch(e => { made.textContent = `No se pudo abrir el editor de roles: ${errorMessage(e)}`; made.hidden = false; }).finally(() => { add.disabled = false; });
    });
  }
  const kind = el('select');
  if (groupOnly && !current) kind.append(new Option('Elige el alcance…', ''));
  [['all', 'Todo el cliente'], ['filters', 'Solo ciertas empresas, ciudades, sedes o áreas'], ...(groupOnly ? [] : [['team', TEAM_LABEL], ['self', 'Solo lo propio']])]
    .forEach(([v, t]) => kind.append(new Option(t, v)));
  kind.value = current?.scope.kind || (groupOnly ? '' : 'self'); labeled(box, 'Alcance (qué datos ve)', kind);
  // Revisión UX M8: todo el cliente, su equipo o solo lo propio se ven como un único chip; los filtros, por dimensión.
  const kindChip = el('ul', undefined, 'chips scope-kind'); kindChip.setAttribute('aria-label', 'Alcance elegido'); box.append(kindChip);
  const filters = el('div'); box.append(filters);
  // Revisión UX ACC-1: la intersección se explica y se lee con la selección actual, no se deja a la intuición.
  filters.append(el('p', SCOPE_RULE, 'help'));
  const had = key => current?.scope[key] || [];
  // Lo que ya tiene se conserva aunque la sede o el área esté inactiva: guardar no le quita alcance a escondidas.
  const units = (k, key) => org.filter(o => o.kind === k && (o.active || had(key).includes(o.id))).sort((a, b) => a.name.localeCompare(b.name, 'es')).map(o => [o.id, o.name]);
  const cities = [...new Set([...org.filter(o => o.kind === 'site' && o.city).map(o => o.city), ...had('cities')])].sort((a, b) => a.localeCompare(b, 'es')).map(c => [c, c]);
  // Cada dimensión: chips de lo elegido (con × para quitar) y una lista para agregar. Sin chips = «Todas».
  const picked = {};
  for (const [key, title, one, all, items] of [['company_ids', 'Empresas', 'empresa', 'Todas las empresas', units('company', 'company_ids')], ['cities', 'Ciudades', 'ciudad', 'Todas las ciudades', cities],
    ['site_ids', 'Sedes', 'sede', 'Todas las sedes', units('site', 'site_ids')], ['area_ids', 'Áreas', 'área', 'Todas las áreas', units('area', 'area_ids')]]) {
    const fs = el('fieldset', undefined, 'perm-group scope-dim'); fs.append(el('legend', title)); filters.append(fs);
    const chosen = new Set(had(key).filter(v => items.some(([id]) => id === v)));
    picked[key] = chosen;
    if (!items.length) { fs.append(el('p', `No hay ${title.toLowerCase()} creadas: no limita.`, 'help')); continue; }
    const chips = el('ul', undefined, 'chips'); chips.setAttribute('aria-label', `${title} elegidas`); fs.append(chips);
    const add = el('select'); add.dataset.dimension = key; labeled(fs, `Agregar ${one}`, add);
    const nameOf = v => items.find(([id]) => id === v)?.[1] || v;
    const article = one === 'área' ? 'un área' : `una ${one}`;
    const draw = () => {
      chips.replaceChildren();
      if (!chosen.size) chips.append(el('li', all, 'chip chip-all'));
      for (const [v] of items.filter(([id]) => chosen.has(id))) {
        const li = el('li', undefined, 'chip'); li.dataset.value = v; li.append(el('span', nameOf(v)));
        const x = el('button', '×', 'chip-remove'); x.type = 'button'; x.setAttribute('aria-label', `Quitar ${one} ${nameOf(v)}`);
        x.addEventListener('click', () => {
          chosen.delete(v); draw(); sync();
          (chips.querySelector('.chip-remove') || add).focus();
        });
        li.append(x); chips.append(li);
      }
      add.replaceChildren(new Option(chosen.size ? `Agregar otra ${one}…` : `Elige ${article}…`, ''));
      items.filter(([id]) => !chosen.has(id)).forEach(([v, t]) => add.append(new Option(t, v)));
      add.disabled = add.options.length < 2;
    };
    add.addEventListener('change', () => { if (!add.value) return; chosen.add(add.value); draw(); sync(); add.focus(); });
    draw();
  }
  const conditions = el('p', '', 'help'); filters.append(conditions);
  const line = el('p', '', 'help'); line.setAttribute('aria-live', 'polite'); box.append(line);
  const read = () => {
    if (!role.value) return null;
    const scope = { kind: kind.value, company_ids: [], cities: [], site_ids: [], area_ids: [] };
    if (kind.value === 'filters') for (const key of Object.keys(picked)) scope[key] = [...picked[key]];
    return { role_id: role.value, scope };
  };
  const problem = () => {
    const a = read(); if (!a) return 'Elige el rol.';
    if (!a.scope.kind) return 'Elige el alcance.';
    return a.scope.kind === 'filters' && !['company_ids', 'cities', 'site_ids', 'area_ids'].some(k => a.scope[k].length) ? SCOPE_INCOMPLETE : null;
  };
  const valid = () => problem() === null;
  const sync = () => {
    filters.hidden = kind.value !== 'filters'; const a = read();
    kindChip.replaceChildren(); kindChip.hidden = !kind.value || kind.value === 'filters';
    if (!kindChip.hidden) kindChip.append(el('li', scopeChips({ kind: kind.value }, n)[0].label, 'chip chip-kind'));
    line.textContent = !a ? (current ? 'Sin rol elegido: conserva su acceso actual.' : 'Sin rol elegido: no tendrá acceso al panel.')
      : !a.scope.kind ? 'Elige el alcance: qué datos verá.' : scopeSummary(role.selectedOptions[0].textContent, a.scope, n);
    // Se calcula aunque falte el rol: la combinación depende solo de lo elegido.
    const marked = { kind: 'filters' }; for (const key of Object.keys(picked)) marked[key] = [...picked[key]];
    conditions.textContent = scopeConditions(marked, n) || SCOPE_INCOMPLETE;
  };
  role.addEventListener('change', sync); kind.addEventListener('change', sync); sync();
  return { read, valid, problem };
}
const SCOPE_INCOMPLETE = 'Marca al menos una empresa, ciudad, sede o área, o elige otro alcance.';
function dialogShell(title) {
  const dialog = el('dialog'); const form = el('form'); form.noValidate = true; form.append(el('h2', title));
  const body = el('div', undefined, 'dialog-body'); form.append(body);
  const error = el('p', '', 'error-text'); error.hidden = true;
  const footer = el('div', undefined, 'dialog-footer'); const cancel = el('button', 'Cancelar'); cancel.type = 'button'; const ok = el('button', 'Guardar', 'primary'); ok.type = 'submit';
  footer.append(cancel, ok); form.append(error, footer); dialog.append(form); document.body.append(dialog);
  cancel.addEventListener('click', () => dialog.close()); dialog.addEventListener('close', () => dialog.remove());
  // Revisión UX M11: título asociado, error como alerta, foco en el primer campo y retorno a quien lo abrió.
  wireDialog(dialog, { title: form.querySelector('h2'), error });
  // field: el campo a corregir; recibe el foco para no tener que buscarlo.
  const show = (e, field) => { error.textContent = typeof e === 'string' ? e : errorMessage(e); error.hidden = false; field?.focus?.(); };
  return { dialog, form, body, ok, cancel, show };
}
function labeled(parent, text, input, help) { const l = el('label', text); l.append(input); parent.append(l); if (help) parent.append(el('p', help, 'help')); return input; }
function checks(parent, items, selected = []) {
  const box = el('div', undefined, 'check-list'); parent.append(box);
  return items.map(([value, text, note]) => { const l = el('label', undefined, 'check'); const c = el('input'); c.type = 'checkbox'; c.value = value; c.checked = selected.includes(value); l.append(c, ` ${text}`); if (note) l.append(el('small', note)); box.append(l); return c; });
}
// La reautenticacion protege crear cuentas y restablecer contraseñas: se pide la contraseña de quien opera.
async function reauth(password) { await api('POST', '/auth/reauth', { body: { password } }); }
function showSecret(account, secret) {
  const { dialog, body, ok, cancel } = dialogShell('Contraseña temporal');
  body.append(el('p', `Entrégale esta contraseña a ${account.user_name || account.display_name || account.email}. Solo se muestra ahora: al entrar deberá cambiarla.`));
  const pre = el('pre', secret, 'secret'); body.append(pre);
  body.append(el('p', `Correo para entrar: ${account.email}`, 'help'));
  cancel.hidden = true; ok.textContent = 'Listo'; ok.type = 'button'; ok.addEventListener('click', () => dialog.close());
  const copy = el('button', 'Copiar contraseña'); copy.type = 'button'; copy.addEventListener('click', async () => { try { await navigator.clipboard.writeText(secret); copy.textContent = 'Copiada'; } catch { copy.textContent = 'Selecciónala y cópiala'; } });
  body.append(copy); dialog.showModal();
}

// Enlace a una pantalla de una empresa cliente: fija esa empresa en el selector antes de navegar.
function clientLink(text, tenantId, href, className = 'link-button') {
  const a = el('a', text, className); a.href = href;
  a.addEventListener('click', () => rememberClient(tenantId));
  return a;
}
// Empresas visibles para la plataforma (la duena primero). Se carga en start() solo para superadmin.
let companies = [];
const ownerName = () => companies.find(c => c.id === PLATFORM_TENANT)?.branding?.display_name || 'AZC Keeper';
const companyName = id => { const c = companies.find(x => x.id === id); return c ? (c.branding?.display_name || c.name) : 'Cliente'; };

async function accounts() {
  const portalPeople = await optional(allPages('/users'));
  const session = readSession(); const platform = !!session?.is_platform_admin;
  const list = await api('GET', '/panel-accounts');
  const groups = platform ? ((await optional(api('GET', '/company-groups')))?.data || []) : [];
  const groupOf = tenantId => groups.find(g => g.tenant_ids.includes(tenantId)) || null;
  // «+ Nuevo rol» en el acceso (F11): superadmin en cualquier cliente; una cuenta de cliente, con roles.gestionar y la
  // autogestión de accesos contratada (la API valida igual).
  const mine = platform ? null : await loadAccess();
  const rolesCreatable = company => platform || (mine?.permissions?.some(p => p.code === 'roles.gestionar') && (mine.features || []).includes('autogestion_accesos')) ? { company } : null;
  // Roles y nombres de sedes/areas por empresa (una cuenta solo tiene roles de su empresa).
  const perCompany = new Map();
  const companyData = async id => {
    if (!perCompany.has(id)) perCompany.set(id, Promise.all([optional(allPages('/roles', id)), optional(allPages('/organization', id))])
      .then(([roles, org]) => ({ roles: roles || [], org: org || [], n: names(org || []) })));
    return perCompany.get(id);
  };
  const ids = [...new Set(list.data.filter(a => a.kind === 'company').map(a => a.tenant_id))];
  const data = new Map(await Promise.all(ids.map(async id => [id, await companyData(id)])));
  // «Grupo Grupo AZC» no: si el nombre del grupo ya empieza por «Grupo», va tal cual.
  const groupText = a => `${/^grupo(\s|$)/i.test((a.group_name || '').trim()) ? a.group_name.trim() : `Grupo ${a.group_name}`}: también ${a.group_access.map(g => g.tenant_name).join(', ') || 'ninguna otra empresa aún'}`;
  const accessText = a => {
    if (a.kind === 'platform') return 'Todo, en todas las empresas';
    const own = a.access ? scopeSummary(a.access.role_name, a.access.scope, data.get(a.tenant_id)?.n || new Map()) : 'Sin acceso: no verá nada';
    return a.group_id ? `${own} · ${groupText(a)}` : own;
  };
  // Revisión UX M8: el acceso en chips (rol, cada condición del alcance y el grupo). La frase completa queda para
  // lectores de pantalla y búsqueda; los chips son su versión visual, pieza por pieza.
  const accessCell = a => {
    const d = el('div', undefined, 'access-cell');
    d.append(el('span', accessText(a), 'sr-only'));
    const ul = el('ul', undefined, 'chips'); ul.setAttribute('aria-hidden', 'true'); d.append(ul);
    const chip = (text, cls = '') => ul.append(el('li', text, `chip ${cls}`.trim()));
    if (a.kind === 'platform') { chip('Superadmin', 'chip-role'); chip('Todo, en todas las empresas', 'chip-all'); return d; }
    if (!a.access) { chip('Sin acceso: no verá nada', 'chip-warn'); }
    else {
      chip(a.access.role_name || 'Sin rol', 'chip-role');
      scopeChips(a.access.scope, data.get(a.tenant_id)?.n || new Map()).forEach(c => chip(c.label, c.kind === 'all' ? 'chip-all' : c.kind === 'none' ? 'chip-warn' : ''));
    }
    if (a.group_id) chip(groupText(a), 'chip-group');
    return d;
  };
  // Revisión UX ACC-2: activa, sin acceso al panel, debe cambiar la contraseña y desactivada son estados distintos.
  // El primero manda en la columna y en el filtro; el de contraseña se agrega si también aplica.
  const stateOf = a => !a.active ? 'Desactivada' : a.kind === 'company' && !a.access ? 'Sin acceso al panel' : a.must_change_password ? 'Debe cambiar la contraseña' : 'Activa';
  const STATE_TONE = { Desactivada: 'bad', 'Sin acceso al panel': 'warn', 'Debe cambiar la contraseña': 'warn', Activa: 'good' };
  const stateCell = a => {
    const d = el('div', undefined, 'account-state'); const st = stateOf(a); d.append(badge(st, STATE_TONE[st]));
    if (st === 'Sin acceso al panel' && a.must_change_password) d.append(' ', badge('Debe cambiar la contraseña', 'warn'));
    return d;
  };
  const STATE_HELP = [['Activa', 'entra al panel y ve lo que permite su acceso.'], ['Sin acceso al panel', 'puede iniciar sesión, pero no verá nada hasta que le des un rol y un alcance (Completar acceso).'],
    ['Debe cambiar la contraseña', 'aún no entra por primera vez: al hacerlo cambia la contraseña temporal.'], ['Desactivada', 'no puede entrar. La persona sigue activa en Personas y sus equipos siguen reportando.']];
  // ?empresa=<id> muestra solo las cuentas de esa empresa; con &crear=1 además abre la creación para ella.
  const params = new URLSearchParams(location.search);
  const only = platform && isUuid(params.get('empresa')) && params.get('empresa') !== PLATFORM_TENANT && companies.some(c => c.id === params.get('empresa')) ? params.get('empresa') : null;
  const render = all => {
    const rows = only ? all.filter(a => a.kind === 'company' && a.tenant_id === only) : all;
    $('page-content').replaceChildren();
    if (only) {
      const note = el('p', `Mostrando solo las cuentas de ${companyName(only)}. `, 'notice');
      const allLink = el('a', 'Ver todas las cuentas'); allLink.href = '/cuentas.php';
      const add = el('button', `Crear cuenta para ${companyName(only)}`, 'link-button'); add.type = 'button'; add.addEventListener('click', () => create(only));
      note.append(allLink, ' · ', add); $('page-content').append(note);
    }
    kpis([['Cuentas', String(rows.length)], ['Superadmin', String(rows.filter(a => a.kind === 'platform').length), `De ${ownerName()}`],
      ['De empresas', String(rows.filter(a => a.kind === 'company').length)],
      ['Pendientes de primer ingreso', String(rows.filter(a => a.must_change_password && a.active).length), 'Con contraseña temporal sin cambiar'],
      ['Sin acceso al panel', String(rows.filter(a => a.active && a.kind === 'company' && !a.access).length), 'Activas, pero sin rol: no ven nada']]);
    const s = surface('Cuentas con acceso al panel');
    s.append(el('p', platform
      ? `Las cuentas de ${ownerName()} son superadmin: administran todas las empresas. Las de una empresa pertenecen a una persona y ven lo que permita su acceso: un rol y un alcance (todo, ciertas empresas, ciudades, sedes o áreas, su equipo o solo lo propio).`
      : 'Cada cuenta pertenece a una persona de tu empresa y ve lo que permita su acceso: un rol y un alcance (todo, ciertas empresas, ciudades, sedes o áreas, su equipo o solo lo propio).', 'help'));
    const columns = [['Cuenta', a => { const d = el('div'); d.append(el('strong', a.user_name || a.display_name || a.email), el('small', a.email)); return d; }]];
    if (platform) columns.push(['Empresa', a => a.kind === 'platform' ? badge(`${ownerName()} · superadmin`, 'info') : a.tenant_name]);
    columns.push(['Acceso', accessCell], ['Estado', stateCell],
      ['Último ingreso', a => when(a.last_login_at)], ['Acciones', a => actionsFor(a)]);
    const legend = el('details', undefined, 'state-legend'); legend.append(el('summary', 'Qué significa cada estado'));
    const dl = el('dl'); STATE_HELP.forEach(([t, d]) => { const row = el('div'); row.append(el('dt', t), el('dd', d)); dl.append(row); }); legend.append(dl);
    legend.append(el('p', 'Desactivar la cuenta solo impide entrar al panel. Retirar a la persona (en Personas) revoca sus equipos: son decisiones distintas.', 'help'));
    s.append(legend);
    table(s, 'Cuentas', columns, rows, { filters: [...(platform ? [['Empresa', a => a.kind === 'platform' ? ownerName() : a.tenant_name]] : []), ['Estado', stateOf]],
      search: a => [a.user_name, a.display_name, a.email, a.tenant_name] });
    if (portalPeople) {
      const portal = surface('Acceso al Portal'); portal.append(el('p', 'Permiso guardado para el futuro Portal. La cuenta y su contraseña se administran arriba.', 'help'));
      table(portal, 'Personas y Portal', [['Persona', u => u.display_name], ['Rol', u => u.access?.role_name || 'Sin acceso al panel'], ['Puede entrar al Portal', u => { const input = el('input'); input.type = 'checkbox'; input.checked = !!u.portal_login_enabled; input.setAttribute('role', 'switch'); input.setAttribute('aria-label', `Puede entrar al Portal: ${u.display_name}`); input.onchange = async () => { input.disabled = true; try { const saved = await api('PUT', `/users/${u.id}/portal-access`, { body: { portal_login_enabled: input.checked } }); u.portal_login_enabled = saved.portal_login_enabled; } catch (e) { input.checked = !!u.portal_login_enabled; fail(e); } finally { input.disabled = false; } }; return input; }]], portalPeople, { search: u => [u.display_name, u.email] });
    }
  };
  const refresh = async () => {
    list.data = (await api('GET', '/panel-accounts')).data;
    for (const id of new Set(list.data.filter(a => a.kind === 'company').map(a => a.tenant_id))) if (!data.has(id)) data.set(id, await companyData(id));
    render(list.data); done();
  };
  const actionsFor = a => {
    const box = el('div', undefined, 'actions no-margin'); const opts = { tenant: a.tenant_id };
    const button = (text, fn) => { const b = el('button', text, 'link-button'); b.type = 'button'; b.addEventListener('click', fn); box.append(b); };
    if (a.kind === 'company') button(a.access ? 'Acceso' : 'Completar acceso', () => editAccess(a));
    if (a.kind === 'company' && platform && groupOf(a.tenant_id)) button('Grupo', () => editGroup(a));
    button(a.active ? 'Desactivar cuenta' : 'Activar cuenta', async () => {
      if (a.active && !await confirmBox({ title: 'Desactivar cuenta', message: `¿Desactivar la cuenta ${a.email}? Se cierran sus sesiones.`,
        details: ['No podrá entrar al panel hasta que la actives de nuevo. La persona sigue activa en Personas y sus equipos siguen reportando: desactivar la cuenta no la retira.'],
        okText: 'Desactivar cuenta', danger: true })) return;
      try { await api('PATCH', `/panel-accounts/${a.id}`, { ...opts, body: { active: !a.active } }); await refresh(); announce(a.active ? `Cuenta ${a.email} desactivada.` : `Cuenta ${a.email} activada.`); } catch (e) { fail(e); }
    });
    button('Restablecer contraseña', () => {
      const { dialog, body, ok, show } = dialogShell(`Restablecer contraseña de ${a.email}`);
      body.append(el('p', 'Se genera una contraseña temporal nueva y se cierran las sesiones de esa cuenta.'));
      const pw = labeled(body, 'Tu contraseña (confirmación)', el('input')); pw.type = 'password'; pw.autocomplete = 'current-password';
      ok.textContent = 'Restablecer';
      dialog.querySelector('form').addEventListener('submit', async ev => {
        ev.preventDefault(); ok.disabled = true;
        try { await reauth(pw.value); const r = await api('POST', `/panel-accounts/${a.id}/reset-password`, opts); dialog.close(); showSecret(r.account, r.temporary_password); await refresh(); }
        catch (e) { show(e.code === 'invalid_credentials' ? 'Tu contraseña no es correcta.' : e); ok.disabled = false; }
      });
      dialog.showModal();
    });
    return box;
  };
  // Cuenta de grupo (dueños y directivos): un acceso (rol + alcance) en cada una de las OTRAS empresas del grupo.
  // Su empresa casa usa "Acceso". Devuelve { read, problem } o null si la empresa no está en un grupo.
  const groupSection = async (parent, home, current) => {
    const g = groupOf(home); if (!g) return null;
    const box = el('fieldset', undefined, 'perm-group'); box.append(el('legend', `Grupo empresarial: ${g.name}`)); parent.append(box);
    const on = el('input'); on.type = 'checkbox'; on.checked = !!current?.group_id;
    const ol = el('label', undefined, 'check'); ol.append(on, ' Cuenta de grupo: entra también a otros clientes del grupo'); box.append(ol);
    box.append(el('p', 'Para dueños y directivos. No es superadmin: solo ve las empresas y lo que le des aquí.', 'help'));
    const inner = el('div'); box.append(inner);
    const picks = [];
    for (const tid of g.tenant_ids.filter(t => t !== home)) {
      const d = await companyData(tid);
      inner.append(el('h3', companyName(tid)));
      const given = current?.group_access?.find(x => x.tenant_id === tid) || null;
      const use = el('input'); use.type = 'checkbox'; use.checked = !!given;
      const ul = el('label', undefined, 'check'); ul.append(use, ' Tiene acceso en esta empresa'); inner.append(ul);
      const holder = el('div'); inner.append(holder);
      const ed = d.roles.length ? accessEditor(holder, { roles: d.roles, org: d.org, current: given, groupOnly: true }) : (holder.append(el('p', 'Esta empresa no tiene roles todavía.', 'help')), null);
      const syncUse = () => { holder.hidden = !use.checked; }; use.addEventListener('change', syncUse); syncUse();
      picks.push([tid, use, ed]);
    }
    const sync = () => { inner.hidden = !on.checked; }; on.addEventListener('change', sync); sync();
    // Una empresa marcada sin rol o sin alcance completo no se descarta en silencio: se pide completarla.
    const problem = () => {
      if (!on.checked) return null;
      for (const [tid, use, ed] of picks) {
        if (!use.checked) continue;
        const p = ed ? ed.problem() : 'Esta empresa no tiene roles todavía.';
        if (p) return `${companyName(tid)}: ${p}`;
      }
      return null;
    };
    const read = () => on.checked
      ? { group_id: g.id, group_access: picks.filter(([, use, ed]) => use.checked && ed?.read()).map(([tid, , ed]) => ({ tenant_id: tid, ...ed.read() })) }
      : { group_id: null, group_access: [] };
    return { read, problem };
  };
  const editGroup = async a => {
    const { dialog, body, ok, show } = dialogShell(`Grupo de ${a.user_name || a.email}`);
    dialog.classList.add('wide-dialog');
    const group = await groupSection(body, a.tenant_id, a); ok.textContent = 'Guardar grupo';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      const p = group?.problem(); if (p) { show(p); return; }
      ok.disabled = true;
      try { await api('PATCH', `/panel-accounts/${a.id}`, { tenant: a.tenant_id, body: { active: a.active, ...group.read() } }); dialog.close(); await refresh(); announce(`Grupo de ${a.user_name || a.email} guardado.`); }
      catch (e) { show(e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  const editAccess = async a => {
    const d = await companyData(a.tenant_id);
    const { dialog, body, ok, show } = dialogShell(`Acceso de ${a.user_name || a.email}`);
    dialog.classList.add('wide-dialog');
    if (!d.roles.length) body.append(el('p', 'Esta empresa aún no tiene roles: créalos en Roles y permisos.', 'help'));
    const ed = accessEditor(body, { roles: d.roles, org: d.org, current: a.access, newRole: await rolesCreatable(a.tenant_id) });
    ok.textContent = 'Guardar acceso';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      const p = ed.problem(); if (p) { show(p); return; }
      if (sameAccess(ed.read(), a.access)) { dialog.close(); return; }
      ok.disabled = true;
      try { await api('PATCH', `/panel-accounts/${a.id}`, { tenant: a.tenant_id, body: { active: a.active, access: ed.read() } }); dialog.close(); await refresh(); announce(`Acceso de ${a.user_name || a.email} guardado.`); }
      catch (e) { show(e.code === 'tenant_rbac_disabled' ? 'Este cliente no tiene la función «El cliente gestiona sus roles y cuentas»: pídesela a la plataforma.' : e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  // personId: la persona ya elegida (desde su ficha o el alta: «Crear cuenta del panel para esta persona»).
  const create = (preset, personId = null) => {
    const { dialog, body, ok, show } = dialogShell('Crear cuenta del panel');
    // La empresa decide el tipo: la duena da superadmin; cualquier otra, una cuenta de esa empresa ligada a una persona.
    const company = el('select'); let superWarn = null;
    if (platform) {
      // Por defecto, el cliente del contexto (el elegido arriba); la opción superadmin va al final y avisa su alcance.
      // Sin cliente en el contexto no se adivina: hay que elegirlo (elegir el primero crearía la cuenta en un cliente ajeno sin notarlo).
      const clients = companies.filter(c => c.id !== PLATFORM_TENANT && c.status === 'active');
      const initial = companies.some(c => c.id === preset) ? preset : clients.some(c => c.id === tenant) ? tenant : clients.length ? '' : PLATFORM_TENANT;
      if (initial === '') { const pick = new Option('Elige el cliente…', ''); pick.disabled = true; company.append(pick); }
      clients.forEach(c => company.append(new Option(c.branding?.display_name || c.name, c.id)));
      company.append(new Option(`${ownerName()} (dueña) · superadmin de todo`, PLATFORM_TENANT));
      company.value = initial;
      labeled(body, '¿De qué empresa es la cuenta?', company);
      superWarn = el('p', 'Esta cuenta verá y cambiará todos los clientes.', 'notice'); superWarn.id = 'account-super-warning'; body.append(superWarn);
    } else { company.append(new Option('', session.tenant_id)); company.value = session.tenant_id; }
    const email = labeled(body, 'Correo para entrar', el('input')); email.type = 'email'; email.maxLength = 254; email.autocomplete = 'off';
    const ownerBox = el('div'); body.append(ownerBox);
    const display = labeled(ownerBox, 'Nombre', el('input')); display.maxLength = 160;
    ownerBox.append(el('p', 'Superadmin: entra a todas las empresas, crea empresas y cuentas, y cambia la marca del producto.', 'help'));
    const companyBox = el('div'); body.append(companyBox);
    let person = null, accessEd = null, group = null; let wanted = personId;
    const drawCompany = async id => {
      companyBox.replaceChildren(el('p', 'Cargando personas y roles…', 'help'));
      const [users, d] = await Promise.all([allPages('/users', id), companyData(id)]);
      companyBox.replaceChildren();
      person = el('select'); person.append(new Option('Elige la persona…', ''));
      const withAccount = new Set(list.data.filter(a => a.user_id).map(a => a.user_id));
      users.filter(u => u.status === 'active' && !withAccount.has(u.id)).sort((x, y) => x.display_name.localeCompare(y.display_name, 'es'))
        .forEach(u => person.append(new Option(`${u.display_name}${u.email ? ' · ' + u.email : ''}`, u.id)));
      labeled(companyBox, '¿A quién pertenece?', person, users.length ? 'Si la persona no aparece, créala primero en Personas (o ya tiene cuenta).' : 'Esta empresa aún no tiene personas: créalas primero en Personas.');
      if (person.options.length < 2) {
        // Sin candidatos no hay cuenta posible: toda cuenta de empresa pertenece a una persona, que va primero.
        const need = el('p', users.length ? 'Todas las personas activas de esta empresa ya tienen cuenta. ' : 'Requisito pendiente: esta empresa aún no tiene personas. ', 'notice');
        need.append(clientLink('Crear la persona en Personas', id, '/usuarios.php', ''));
        companyBox.append(need);
      }
      person.addEventListener('change', () => { const u = users.find(x => x.id === person.value); if (u?.email && !email.value) email.value = u.email; });
      if (wanted) {
        if ([...person.options].some(o => o.value === wanted)) { person.value = wanted; person.dispatchEvent(new Event('change')); }
        else companyBox.prepend(el('p', 'Esa persona no está disponible para una cuenta nueva: ya tiene cuenta o está inactiva.', 'notice'));
        wanted = null;
      }
      accessEd = d.roles.length ? accessEditor(companyBox, { roles: d.roles, org: d.org, current: null, newRole: await rolesCreatable(id) }) : null;
      if (!d.roles.length) companyBox.append(el('p', 'Aún no hay roles en esta empresa: créalos en Roles y permisos. Sin rol, la cuenta no verá nada.', 'help'));
      group = platform ? await groupSection(companyBox, id, null) : null;
    };
    const sync = () => {
      const owner = company.value === PLATFORM_TENANT; ownerBox.hidden = !owner; companyBox.hidden = owner;
      if (superWarn) superWarn.hidden = !owner;
      if (!owner && !company.value) { companyBox.replaceChildren(); return; }
      if (!owner) drawCompany(company.value).catch(e => { companyBox.replaceChildren(); show(e); });
    };
    company.addEventListener('change', sync); sync();
    const pw = labeled(body, 'Tu contraseña (confirmación)', el('input')); pw.type = 'password'; pw.autocomplete = 'current-password';
    ok.textContent = 'Crear cuenta';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      const owner = company.value === PLATFORM_TENANT;
      if (!company.value) { show('Elige de qué cliente es la cuenta.'); return; }
      if (!email.value.includes('@')) { show('Escribe un correo válido.'); return; }
      if (!owner && !person?.value) { show('Elige a qué persona pertenece la cuenta.'); return; }
      if (owner && !display.value.trim()) { show('Escribe el nombre de la cuenta.'); return; }
      if (!pw.value) { show('Escribe tu contraseña para confirmar.'); return; }
      if (!owner && accessEd?.read() && !accessEd.valid()) { show(accessEd.problem()); return; }
      const groupProblem = owner ? null : group?.problem(); if (groupProblem) { show(groupProblem); return; }
      ok.disabled = true;
      try {
        await reauth(pw.value);
        const payload = owner
          ? { kind: 'platform', email: email.value.trim(), display_name: display.value.trim(), user_id: null }
          : { kind: 'company', email: email.value.trim(), display_name: null, user_id: person.value, ...(accessEd?.read() ? { access: accessEd.read() } : {}), ...(group ? group.read() : {}) };
        const r = await api('POST', '/panel-accounts', { tenant: company.value, body: payload });
        dialog.close(); showSecret(r.account, r.temporary_password); await refresh();
      } catch (e) {
        const detail = e.problem?.detail;
        show(e.code === 'invalid_credentials' ? 'Tu contraseña no es correcta.' : detail === 'email_in_use' ? 'Ese correo ya tiene una cuenta.' : detail === 'person_has_account' ? 'Esa persona ya tiene cuenta.'
          : e.code === 'tenant_rbac_disabled' ? 'Este cliente no tiene la función «El cliente gestiona sus roles y cuentas».' : e);
        ok.disabled = false;
      }
    });
    dialog.showModal();
  };
  const action = $('page-action'); action.textContent = 'Crear cuenta'; action.hidden = false;
  action.addEventListener('click', () => create(null));
  render(list.data);
  // &persona=<id> llega desde la ficha de la persona: la creación se abre con ella elegida.
  const presetPerson = isUuid(params.get('persona')) ? params.get('persona') : null;
  if (params.get('crear') === '1' && (only || (!platform && presetPerson))) create(only, presetPerson);
}

// ---- Clientes (solo plataforma) ---------------------------------------------------------------------------------
const LOGO_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const fileBase64 = file => new Promise((resolve, reject) => {
  const reader = new FileReader(); reader.onerror = () => reject(new Error('No se pudo leer el archivo.'));
  reader.onload = () => resolve(String(reader.result).split(',')[1] || ''); reader.readAsDataURL(file);
});
function logoImage(company, className = 'company-logo') {
  const url = company.branding?.logo_url || '';
  const img = el('img', undefined, className); img.alt = '';
  try { const u = new URL(url, location.origin); img.src = u.origin === location.origin && u.pathname === '/branding.svg' ? '/assets/brand/logo-main.png' : u.href; } catch { img.src = '/assets/brand/logo-main.png'; }
  img.onerror = () => { img.hidden = true; };
  return img;
}
// Casillas del catálogo agrupadas. Paquetes y funciones del cliente usan todo el catálogo; los planes por persona,
// solo las funciones de nivel persona.
// Las funciones `pending` se pueden contratar (política comercial) pero todavía no se aplican: se rotulan así en
// cada casilla y un aviso vivo dice cuáles de las marcadas están en ese estado (contratada ≠ disponible para aplicar).
const PENDING_LABEL = 'Pendiente de implementación';
function featureChecks(catalog, parent, selected, { personOnly = false } = {}) {
  const list = personOnly ? catalog.filter(f => f.level === 'person') : catalog;
  const boxes = [];
  const review = el('p', '', 'notice'); review.setAttribute('role', 'status'); review.hidden = true;
  if (list.some(f => f.pending)) parent.append(el('p', `Las funciones marcadas «${PENDING_LABEL}» se pueden contratar, pero todavía no se aplican en los equipos ni en el panel.`, 'help'));
  for (const group of [...new Set(list.map(f => f.group))]) {
    const fs = el('fieldset', undefined, 'perm-group'); fs.append(el('legend', group)); parent.append(fs);
    boxes.push(...checks(fs, list.filter(f => f.group === group).map(f => [f.code, f.name,
      personOnly ? (f.pending ? PENDING_LABEL : '') : `${f.level === 'person' ? 'Por persona' : 'Del cliente'}${f.pending ? ` · ${PENDING_LABEL}` : ''}`]), selected));
  }
  const pendingCodes = new Set(list.filter(f => f.pending).map(f => f.code));
  const sync = () => {
    const marked = boxes.filter(b => b.checked && pendingCodes.has(b.value)).map(b => list.find(f => f.code === b.value).name);
    review.hidden = !marked.length;
    review.textContent = marked.length ? `Contratadas pero pendientes de implementación (aún no se aplican): ${marked.join(', ')}.` : '';
  };
  boxes.forEach(b => b.addEventListener('change', sync)); parent.append(review); sync();
  boxes.refreshReview = sync;
  return boxes;
}
let showArchived = false;
// Ficha del cliente (G1, docs/design/2026-10-14-superadmin-por-tareas.md §2.2): pestañas con los mismos formularios que
// antes eran diálogos sueltos de la tabla. La URL lleva cliente y pestaña (empresas.php?cliente=<id>&pestana=<clave>)
// para recargarla o compartirla. La lista de Clientes sigue siendo el índice.
const CLIENT_TABS = [['resumen', 'Resumen'], ['marca', 'Datos y marca'], ['funciones', 'Funciones y plan'], ['administradores', 'Administradores'], ['equipos', 'Equipos e instalación'], ['puesta', 'Puesta en marcha']];
const clientHref = (id, tab = null) => `/empresas.php?cliente=${encodeURIComponent(id)}${tab ? `&pestana=${tab}` : ''}`;
const clientName = c => c.branding?.display_name || c.name;
// Formulario de una pestaña: el mismo contrato que dialogShell ({ form, body, ok, cancel, show }), pintado en la página.
function formShell(parent, title) {
  const form = el('form', undefined, 'surface inline-form'); form.noValidate = true;
  const head = el('div', undefined, 'section-head'); head.append(el('h2', title)); form.append(head);
  const body = el('div', undefined, 'dialog-body'); form.append(body);
  const error = el('p', '', 'error-text'); error.hidden = true; error.setAttribute('role', 'alert');
  const footer = el('div', undefined, 'dialog-footer'); const cancel = el('button', 'Descartar cambios'); cancel.type = 'button'; const ok = el('button', 'Guardar', 'primary'); ok.type = 'submit';
  footer.append(cancel, ok); form.append(error, footer); parent.append(form);
  const show = (e, field) => { error.textContent = typeof e === 'string' ? e : errorMessage(e); error.hidden = false; field?.focus?.(); };
  return { form, body, ok, cancel, show };
}
const validZone = zone => { try { new Intl.DateTimeFormat('en', { timeZone: zone }); return !!zone; } catch { return false; } };
const DOCUMENT_RE = /^[0-9A-Za-z .-]{3,40}$/;
async function tenantsPage() {
  const catalog = (await api('GET', '/features', { tenant: PLATFORM_TENANT })).data;
  const packages = (await api('GET', '/feature-packages', { tenant: PLATFORM_TENANT })).data;
  let personPlans = (await api('GET', '/person-plans', { tenant: PLATFORM_TENANT })).data;
  const planName = id => personPlans.find(x => x.id === id)?.name || null;
  // «Mostrar clientes archivados» se recuerda como el resto del estado de la tabla (M2).
  const archivedKey = tableKey('Empresas:archivadas');
  if (!showArchived && readTableState(archivedKey).show === true) { showArchived = true; companies = sortCompanies(await allPages('/tenants?include_archived=true', PLATFORM_TENANT)); }
  const action = $('page-action');
  const render = () => {
    $('page-content').replaceChildren();
    const s = surface('Clientes');
    if (!companies.some(c => c.id !== PLATFORM_TENANT && !c.archived)) s.append(el('p', 'Aún no hay clientes activos. Da de alta el primero con "Dar de alta un cliente" (arriba a la derecha); las demás pantallas (Personas, Estructura del cliente, Equipos…) trabajan sobre un cliente y se habilitan cuando exista.', 'notice'));
    s.append(el('p', `${ownerName()} es la empresa dueña de Keeper: su nombre y logo son los del producto (login y barra lateral). Los demás son clientes; cada uno con su marca, sus personas, equipos y cuentas.`, 'help'));
    const plansLink = el('p', 'Haz clic en un cliente para abrir su ficha: datos y marca, lo que compró y el plan por defecto de sus personas, sus administradores, equipos y puesta en marcha. Los paquetes y los planes por persona se crean en ', 'help');
    const pa = el('a', 'Qué vendemos'); pa.href = '/planes.php'; plansLink.append(pa, '.'); s.append(plansLink);
    // Archivadas: ocultas por defecto en todo el panel y de solo lectura (nadie las modifica hasta desarchivarlas).
    const toggle = el('label', undefined, 'check'); const box = el('input'); box.type = 'checkbox'; box.checked = showArchived;
    toggle.append(box, ' Mostrar clientes archivados'); s.append(toggle);
    box.addEventListener('change', async () => { showArchived = box.checked; writeTableState(archivedKey, { show: showArchived }); try { await reload(); } catch (e) { fail(e); } });
    renderTree();
    table(s, 'Clientes', [
      ['Cliente', c => { const d = el('div', undefined, 'company-cell'); const t = el('div'); const a = el('a', clientName(c)); a.href = clientHref(c.id); const st = el('strong'); st.append(a); t.append(st, el('small', c.name)); d.append(logoImage(c), t); return d; }],
      ['Tipo', c => badge(c.id === PLATFORM_TENANT ? 'Dueña de la plataforma' : 'Cliente', c.id === PLATFORM_TENANT ? 'info' : '')],
      ['Grupo empresarial', c => c.id === PLATFORM_TENANT ? '—' : groupOf(c.id)?.name || 'Independiente'],
      ['Estado', c => c.archived ? badge('Archivada', '') : badge(c.status === 'active' ? 'Activa' : 'Suspendida', c.status === 'active' ? 'good' : 'bad')],
      ['Zona horaria', c => c.timezone],
      ['Roles propios', c => c.id === PLATFORM_TENANT ? '—' : c.rbac_self_management ? 'Los gestiona el cliente' : 'Los gestiona la plataforma'],
      ['Acciones', c => { const a = el('a', 'Abrir ficha', 'link-button'); a.href = clientHref(c.id); a.setAttribute('aria-label', `Abrir la ficha de ${clientName(c)}`); return a; }]], companies, { search: c => [c.name, c.branding?.display_name] });
    renderGroups();
  };
  let groups = (await optional(api('GET', '/company-groups', { tenant: PLATFORM_TENANT })))?.data || [];
  const groupOf = id => groups.find(g => g.tenant_ids.includes(id)) || null;
  // Quien va debajo de quien: plataforma > grupos empresariales > empresas. Dentro de cada empresa, sus empresas
  // internas (AZC Legal, BilingueLaw...) se editan en Organizacion de esa empresa.
  const renderTree = () => {
    const t = surface('Estructura');
    t.append(el('p', 'Quién va debajo de quién. Para mover un cliente a otro grupo (o dejarlo independiente) abre su ficha → «Datos y marca». Las empresas internas de cada cliente (por ejemplo AZC Legal o BilingueLaw dentro de Grupo AZC) se editan en Estructura del cliente, eligiendo ese cliente arriba.', 'help'));
    const label = c => { const li = el('li'); const a = el('a', clientName(c)); a.href = clientHref(c.id); const st = el('strong'); st.append(a); li.append(st); if (c.archived) li.append(' ', badge('Archivada', '')); else if (c.status !== 'active') li.append(' ', badge('Suspendida', 'bad')); return li; };
    const root = el('ul', undefined, 'tree'); const owner = companies.find(c => c.id === PLATFORM_TENANT);
    const top = owner ? label(owner) : el('li', 'Plataforma'); if (owner) top.append(' ', badge('Dueña de la plataforma', 'info'));
    const level = el('ul'); top.append(level); root.append(top);
    const clients = companies.filter(c => c.id !== PLATFORM_TENANT);
    for (const g of groups) {
      const li = el('li'); li.append(el('strong', g.name), ' ', badge('Grupo empresarial', 'info'));
      const members = clients.filter(c => g.tenant_ids.includes(c.id)); const ul = el('ul');
      if (members.length) members.forEach(c => ul.append(label(c))); else ul.append(el('li', 'Sin clientes todavía', 'help'));
      li.append(ul); level.append(li);
    }
    const alone = clients.filter(c => !groupOf(c.id));
    if (alone.length) { const li = el('li'); li.append(el('strong', 'Clientes independientes')); const ul = el('ul'); alone.forEach(c => ul.append(label(c))); li.append(ul); level.append(li); }
    t.append(root);
  };
  const renderGroups = () => {
    const g = surface('Grupos empresariales');
    g.append(el('p', 'Clientes de un mismo dueño. Una cuenta de grupo (por ejemplo, la del presidente) entra a todos los del grupo con un solo usuario; se configura en Administradores.', 'help'));
    const add = el('button', 'Crear grupo'); add.type = 'button'; add.addEventListener('click', () => groupEditor(null)); g.append(add);
    if (!groups.length) { g.append(el('p', 'Aún no hay grupos.', 'help')); return; }
    table(g, 'Grupos', [['Grupo', x => x.name], ['Clientes', x => x.tenant_ids.map(companyName).join(', ')],
      ['', x => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => groupEditor(x)); return b; }]], groups);
  };
  const groupEditor = x => {
    const { dialog, body, ok, show } = dialogShell(x ? `Editar ${x.name}` : 'Crear grupo empresarial');
    const nm = labeled(body, 'Nombre del grupo', el('input')); nm.maxLength = 120; nm.value = x?.name || '';
    body.append(el('p', 'Clientes del grupo (un cliente solo puede estar en un grupo). Sacar un cliente quita el acceso que las cuentas del grupo tenían allí.', 'help'));
    const taken = new Map(groups.filter(g => g.id !== x?.id).flatMap(g => g.tenant_ids.map(t => [t, g.name])));
    const items = companies.filter(c => c.id !== PLATFORM_TENANT).map(c => [c.id, c.branding?.display_name || c.name, taken.has(c.id) ? `Ya está en ${taken.get(c.id)}` : null]);
    const boxes = checks(body, items, x?.tenant_ids || []);
    boxes.forEach(b => { if (taken.has(b.value)) b.disabled = true; });
    if (x) {
      // Eliminar: sus empresas quedan independientes; con cuentas de grupo atadas se rechaza (reasignarlas en Cuentas).
      const del = el('button', 'Eliminar grupo'); del.type = 'button'; ok.before(del);
      del.addEventListener('click', async () => {
        if (!await confirmBox({ title: 'Eliminar grupo', message: `¿Eliminar el grupo "${x.name}"? Sus clientes no se borran: quedan independientes.`, okText: 'Eliminar grupo', danger: true })) return;
        del.disabled = ok.disabled = true;
        try { await api('DELETE', `/company-groups/${x.id}`, { tenant: PLATFORM_TENANT, ifMatch: x.version }); groups = (await api('GET', '/company-groups', { tenant: PLATFORM_TENANT })).data; dialog.close(); render(); done(); }
        catch (e) {
          const n = (e.problem?.detail || '').match(/^group_has_accounts:(\d+)$/)?.[1];
          show(n ? `No se puede eliminar: ${n} cuenta(s) de grupo dependen de él. Cámbialas primero en Cuentas (quítales el grupo o asígnales otro).` : e.status === 412 ? 'Alguien más cambió el grupo: recarga la página.' : e);
          del.disabled = ok.disabled = false;
        }
      });
    }
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (!nm.value.trim()) { show('Escribe el nombre del grupo.'); return; }
      ok.disabled = true;
      const payload = { name: nm.value.trim(), tenant_ids: boxes.filter(b => b.checked).map(b => b.value) };
      try {
        if (x) await api('PATCH', `/company-groups/${x.id}`, { tenant: PLATFORM_TENANT, body: payload, ifMatch: x.version }); else await api('POST', '/company-groups', { tenant: PLATFORM_TENANT, body: payload });
        groups = (await api('GET', '/company-groups', { tenant: PLATFORM_TENANT })).data; dialog.close(); render(); done();
      } catch (e) { show(e.problem?.detail === 'company_in_other_group' ? 'Uno de los clientes ya está en otro grupo.' : e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  // Funciones contratadas del cliente: paquete de origen + ajustes de la venta (docs/architecture/v4-clientes-funciones-accesos.md).
  // Pestaña «Funciones y plan» de la ficha (antes, el diálogo «Funciones»): el plan por defecto va arriba (§2.4).
  const featuresEditor = async (c, parent, after) => {
    const current = await api('GET', `/tenants/${c.id}/features`, { tenant: c.id });
    const { form, body, ok, cancel, show } = formShell(parent, 'Funciones y plan');
    body.append(el('p', 'Lo que el cliente compró. Lo que no esté marcado desaparece de su panel y la API lo rechaza; apagar no borra datos. El núcleo (organización, horarios, personas, equipos) siempre está incluido.', 'help'));
    const defPlan = el('select'); defPlan.append(new Option('Sin plan (sus equipos no reciben controles)', '')); personPlans.filter(x => x.active || x.id === current.default_plan_id).forEach(x => defPlan.append(new Option(x.active ? x.name : `${x.name} (inactivo)`, x.id)));
    defPlan.value = current.default_plan_id || '';
    labeled(body, 'Plan por defecto de sus personas', defPlan, 'Las personas sin plan propio usan este. Los planes se crean en Qué vendemos.');
    const usage = el('p', undefined, 'help'); body.append(usage);
    const warn = el('p', 'Sin plan por defecto, los equipos de este cliente no reciben reglas de funciones vendibles (web, USB, descargas, instalaciones) hasta que se asigne un plan.', 'notice'); body.append(warn);
    const syncWarn = () => { warn.hidden = !!defPlan.value; };
    defPlan.addEventListener('change', syncWarn); syncWarn();
    api('GET', `/tenants/${c.id}/plan-usage`, { tenant: c.id }).then(u => {
      const parts = (u.data || []).filter(x => x.people > 0).map(x => `${x.people} en ${x.name || 'Sin plan'}`);
      usage.textContent = parts.length ? `Planes en uso: ${parts.join(' · ')}` : 'Planes en uso: aún no hay personas.';
    }).catch(() => { usage.hidden = true; });
    const pkg = el('select'); pkg.append(new Option('Sin paquete (a medida)', '')); packages.forEach(p => pkg.append(new Option(p.name, p.id))); pkg.value = current.package_id || '';
    labeled(body, 'Paquete con que se vendió', pkg, 'Al elegir un paquete se marcan sus funciones; después puedes ajustar las de esta venta.');
    const boxes = featureChecks(catalog, body, current.features);
    pkg.addEventListener('change', () => { const p = packages.find(x => x.id === pkg.value); if (p) { boxes.forEach(b => { b.checked = p.features.includes(b.value); }); boxes.refreshReview(); } });
    ok.textContent = 'Guardar funciones y plan';
    cancel.addEventListener('click', () => after(null));
    form.addEventListener('submit', async ev => {
      ev.preventDefault(); ok.disabled = true;
      try { await api('PUT', `/tenants/${c.id}/features`, { tenant: c.id, body: { package_id: pkg.value || null, features: boxes.filter(b => b.checked).map(b => b.value), ...((defPlan.value || null) === (current.default_plan_id || null) ? {} : { default_plan_id: defPlan.value || null }) } }); personPlans = (await api('GET', '/person-plans', { tenant: PLATFORM_TENANT })).data; await after('Funciones y plan guardados.'); }
      catch (e) { show(e.problem?.detail === 'unknown_plan' ? 'Ese plan está inactivo; actívalo o elige otro.' : e); ok.disabled = false; }
    });
  };
  const reload = async () => { companies = sortCompanies(await allPages(showArchived ? '/tenants?include_archived=true' : '/tenants', PLATFORM_TENANT)); render(); done(); };
  // Eliminar una empresa archivada: se borra todo lo suyo salvo la auditoria. Pide contrasena y el nombre exacto.
  const purge = (c, after = reload) => {
    const { dialog, body, ok, show } = dialogShell(`Eliminar ${c.branding?.display_name || c.name}`);
    body.append(el('p', 'Se borran definitivamente sus personas, equipos, actividad, organización, horarios, festivos, reglas, planes y cuentas del panel. No se puede deshacer. Solo se conserva su auditoría (quién hizo qué), que no se muestra en el panel.', 'notice'));
    const password = labeled(body, 'Tu contraseña', el('input')); password.type = 'password'; password.autocomplete = 'current-password';
    const confirmName = labeled(body, `Escribe el nombre exacto del cliente: ${c.name}`, el('input'));
    let accept = null;
    ok.textContent = 'Eliminar definitivamente';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (confirmName.value.trim() !== c.name) { show('El nombre no coincide.'); return; }
      if (!password.value) { show('Escribe tu contraseña.'); return; }
      ok.disabled = true;
      try {
        await reauth(password.value);
        await api('POST', `/tenants/${c.id}/purge`, { tenant: c.id, body: { confirm_name: c.name, accept_hardening_loss: !!accept?.checked } });
        dialog.close(); await after();
      } catch (e) {
        const n = (e.problem?.detail || '').match(/^hardened_devices:(\d+)$/)?.[1];
        if (n && !accept) {
          [accept] = checks(body, [['ok', `Acepto perder la clave de administrador local de ${n} equipo(s) endurecido(s) de este cliente`]]);
          show(`Tiene ${n} equipo(s) endurecido(s): su administrador local usa una clave que se perderá. Marca la casilla para continuar.`);
        } else show(e.status === 401 ? 'La contraseña no es correcta.' : e);
        ok.disabled = false;
      }
    });
    dialog.showModal();
  };
  const archive = (c, on, after = reload) => {
    const name = c.branding?.display_name || c.name;
    const { dialog, body, ok, show } = dialogShell(on ? `Archivar ${name}` : `Desarchivar ${name}`);
    body.append(el('p', on
      ? 'El cliente queda suspendido: sus equipos dejan de conectarse y sus cuentas del panel dejan de entrar. Sale de su grupo empresarial, se oculta de las listas y selectores y nadie puede modificarlo hasta desarchivarlo. Sus datos se conservan.'
      : 'Vuelve a verse en las listas y se puede editar. Sigue suspendida: actívala después en "Editar y marca" si quieres que sus equipos y cuentas vuelvan a entrar, y agrégala de nuevo a su grupo si hace falta.', 'help'));
    const confirmName = labeled(body, `Escribe el nombre del cliente para confirmar: ${c.name}`, el('input'));
    ok.textContent = on ? 'Archivar cliente' : 'Desarchivar';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault(); if (confirmName.value.trim() !== c.name) { show('El nombre no coincide.'); return; }
      ok.disabled = true;
      try { await api('PATCH', `/tenants/${c.id}`, { tenant: c.id, body: { archived: on }, ifMatch: c.version }); dialog.close(); await after(); }
      catch (e) { show(e.status === 412 ? 'Alguien más la modificó: recarga la página.' : e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  // Pestaña «Datos y marca» (antes, el diálogo «Editar y marca»). La empresa dueña edita aquí la marca del producto.
  const editor = (c, parent, after) => {
    const owner = c.id === PLATFORM_TENANT; const brand = c.branding || {};
    const { form, body, ok, cancel, show } = formShell(parent, owner ? `Marca del producto (${c.name})` : 'Datos y marca');
    if (owner) body.append(el('p', 'Esta es la empresa dueña: lo que cambies aquí (nombre visible y logo) se ve en el login y en la barra lateral de todas las cuentas.'));
    const name = labeled(body, 'Nombre interno', el('input')); name.maxLength = 120; name.value = c.name;
    const display = labeled(body, owner ? 'Nombre del producto' : 'Nombre visible (marca)', el('input')); display.maxLength = 100; display.value = brand.display_name || c.name;
    const preview = el('div', undefined, 'logo-preview'); preview.append(logoImage(c, 'company-logo big')); body.append(preview);
    const file = labeled(body, 'Logo nuevo (PNG, JPG o WebP, máx. 512 KB)', el('input'), 'Mejor un PNG con fondo transparente y ancho de al menos 300 px.');
    file.type = 'file'; file.accept = LOGO_TYPES.join(',');
    file.addEventListener('change', () => {
      const f = file.files[0]; if (!f) return;
      const img = el('img', undefined, 'company-logo big'); img.alt = ''; img.src = URL.createObjectURL(f); preview.replaceChildren(img);
    });
    const colors = el('div', undefined, 'form-grid'); body.append(colors);
    const primary = labeled(colors, 'Color principal', el('input')); primary.type = 'color'; primary.value = /^#[0-9a-f]{6}$/i.test(brand.primary_color) ? brand.primary_color : '#3C4082';
    const accent = labeled(colors, 'Color de acento', el('input')); accent.type = 'color'; accent.value = /^#[0-9a-f]{6}$/i.test(brand.accent_color) ? brand.accent_color : '#5A61B3';
    const tz = labeled(body, 'Zona horaria', el('input'), 'Ejemplo: America/Bogota'); tz.maxLength = 64; tz.value = c.timezone;
    let status = null, group = null;
    if (!owner) {
      status = el('select'); status.append(new Option('Activa', 'active'), new Option('Suspendida (nadie del cliente puede entrar)', 'suspended')); status.value = c.status;
      labeled(body, 'Estado', status);
      // Q3 (Koichi, 2026-10-15): quién gestiona roles y cuentas lo decide solo la función vendible «El cliente gestiona sus
      // roles y cuentas» (autogestion_accesos), en Funciones. Aquí ya no hay una segunda casilla.
      group = el('select'); group.append(new Option('Ninguno (cliente independiente)', '')); groups.forEach(g => group.append(new Option(g.name, g.id)));
      group.value = groupOf(c.id)?.id || ''; labeled(body, 'Pertenece al grupo empresarial', group, 'Las cuentas de grupo (por ejemplo la del presidente) entran a todos los clientes de su grupo. Sacarlo de un grupo les quita ese acceso.');
    }
    ok.textContent = 'Guardar datos y marca';
    cancel.addEventListener('click', () => after(null));
    form.addEventListener('submit', async ev => {
      ev.preventDefault();
      const f = file.files[0];
      if (!name.value.trim() || !display.value.trim()) { show('Escribe el nombre interno y el visible.'); return; }
      if (f && (!LOGO_TYPES.includes(f.type) || f.size > 512 * 1024)) { show('El logo debe ser PNG, JPG o WebP de máximo 512 KB.'); return; }
      if (status?.value === 'suspended' && c.status !== 'suspended' && !await confirmBox({ title: 'Suspender cliente', message: `¿Suspender ${c.name}? Nadie de ese cliente podrá entrar al panel.`, okText: 'Suspender y guardar', danger: true })) return;
      ok.disabled = true;
      try {
        const patch = { name: name.value.trim(), timezone: tz.value.trim(), branding: { display_name: display.value.trim(), logo_url: brand.logo_url || `${location.origin}/branding.svg`, primary_color: primary.value.toUpperCase(), accent_color: accent.value.toUpperCase() } };
        if (status && status.value !== c.status) patch.status = status.value;
        let saved = await api('PATCH', `/tenants/${c.id}`, { tenant: c.id, body: patch, ifMatch: c.version });
        if (f) saved = await api('POST', `/tenants/${c.id}/logo`, { tenant: c.id, body: { content_type: f.type, data: await fileBase64(f) }, ifMatch: saved.version });
        const from = groupOf(c.id)?.id || '';
        if (group && group.value !== from) {
          const move = async (g, ids) => api('PATCH', `/company-groups/${g.id}`, { tenant: PLATFORM_TENANT, body: { name: g.name, tenant_ids: ids }, ifMatch: g.version });
          if (from) { const g = groups.find(x => x.id === from); await move(g, g.tenant_ids.filter(id => id !== c.id)); }
          if (group.value) { const g = (await api('GET', '/company-groups', { tenant: PLATFORM_TENANT })).data.find(x => x.id === group.value); await move(g, [...g.tenant_ids, c.id]); }
          groups = (await api('GET', '/company-groups', { tenant: PLATFORM_TENANT })).data;
        }
        if (owner) { location.reload(); return; }
        await after('Datos y marca guardados.');
      } catch (e) {
        show(e.status === 412 ? 'Alguien más cambió este cliente: recarga la página.' : e.problem?.detail === 'invalid_image' ? 'El archivo no es una imagen válida del tipo indicado.' : e);
        ok.disabled = false;
      }
    });
  };
  // ---- Ficha: pestañas de solo lectura y accesos directos --------------------------------------------------------
  const facts = parent => { const dl = el('dl', undefined, 'facts client-facts'); parent.append(dl); return (k, v) => { const d = el('div'); const dd = el('dd'); if (v instanceof Node) dd.append(v); else dd.textContent = v; d.append(el('dt', k), dd); dl.append(d); return dd; }; };
  const devicesOf = c => optional(api('GET', `/tenants/${c.id}/devices?limit=100`, { tenant: c.id }));
  const devicesText = r => !r ? 'Sin dato' : `${r.data.length}${r.next_cursor ? '+' : ''} registrados · ${r.data.filter(online).length} en línea ahora`;
  const progressOf = c => evaluateOnboarding({ tenant: c.id, apiFn: (m, p) => api(m, p, { tenant: c.id }) });
  const progressText = r => r.kind !== 'ready' ? 'No disponible' : r.saved?.status === 'closed' ? 'Finalizada' : (({ done: d, total }) => `${d} de ${total} pasos necesarios hechos`)(countSteps(r.steps));
  const summaryTab = async (c, panel, again, go) => {
    const owner = c.id === PLATFORM_TENANT;
    const s = surface('Resumen', panel);
    const state = el('div', undefined, 'actions no-margin client-state');
    state.append(c.archived ? badge('Archivado (solo lectura)', '') : badge(c.status === 'active' ? 'Activo' : 'Suspendido: nadie del cliente puede entrar', c.status === 'active' ? 'good' : 'bad'));
    if (!owner && !c.archived) {
      // §2.4: el estado se cambia desde el Resumen (también sigue en «Datos y marca»).
      const toggle = el('button', c.status === 'active' ? 'Suspender' : 'Reactivar', c.status === 'active' ? 'danger' : ''); toggle.type = 'button';
      toggle.addEventListener('click', async () => {
        const next = c.status === 'active' ? 'suspended' : 'active';
        if (next === 'suspended' && !await confirmBox({ title: 'Suspender cliente', message: `¿Suspender ${c.name}? Nadie de ese cliente podrá entrar al panel.`, okText: 'Suspender', danger: true })) return;
        toggle.disabled = true;
        try { await api('PATCH', `/tenants/${c.id}`, { tenant: c.id, body: { status: next }, ifMatch: c.version }); await again(next === 'active' ? 'Cliente reactivado.' : 'Cliente suspendido.'); }
        catch (e) { fail(e.status === 412 ? new Error('Alguien más cambió este cliente: recarga la página.') : e); toggle.disabled = false; }
      });
      state.append(toggle);
    }
    s.append(state);
    const fact = facts(s);
    fact('Zona horaria', c.timezone);
    if (owner) { fact('Tipo', 'Empresa dueña de Keeper: su nombre y logo son los del producto'); return; }
    fact('Grupo empresarial', groupOf(c.id)?.name || 'Independiente');
    const [feat, usage] = await Promise.all([optional(api('GET', `/tenants/${c.id}/features`, { tenant: c.id })), optional(api('GET', `/tenants/${c.id}/plan-usage`, { tenant: c.id }))]);
    fact('Paquete con que se vendió', feat ? feat.package_name || packages.find(p => p.id === feat.package_id)?.name || 'Sin paquete (a medida)' : 'Sin dato');
    fact('Funciones contratadas', feat ? `${feat.features.length} de ${catalog.length} del catálogo` : 'Sin dato');
    fact('Plan por defecto de sus personas', feat ? planName(feat.default_plan_id) || 'Sin plan (sus equipos no reciben controles)' : 'Sin dato');
    const inUse = (usage?.data || []).filter(x => x.people > 0);
    fact('Planes en uso', usage ? inUse.map(x => `${x.people} en ${x.name || 'Sin plan'}`).join(' · ') || 'Aún no hay personas' : 'Sin dato');
    fact('Personas', usage ? String(inUse.reduce((t, x) => t + x.people, 0)) : 'Sin dato');
    const devices = fact('Equipos', 'Consultando…');
    const progress = fact('Puesta en marcha', 'Calculando…');
    devicesOf(c).then(r => { devices.textContent = devicesText(r); }).catch(() => { devices.textContent = 'Sin dato'; });
    if (c.archived) progress.textContent = 'No aplica (archivado)';
    else progressOf(c).then(r => { progress.textContent = progressText(r); }).catch(() => { progress.textContent = 'No disponible'; });
    if (!c.archived) {
      const next = el('div', undefined, 'actions');
      [['marca', 'Editar datos y marca'], ['funciones', 'Revisar funciones y plan'], ['administradores', 'Ver administradores']].forEach(([k, t]) => { const b = el('button', t, 'link-button'); b.type = 'button'; b.addEventListener('click', () => go(k)); next.append(b); });
      s.append(next);
    }
  };
  const adminsTab = async (c, panel) => {
    const owner = c.id === PLATFORM_TENANT;
    const s = surface(owner ? 'Superadministradores' : 'Administradores', panel);
    s.append(el('p', owner ? 'Las cuentas de la empresa dueña son superadmin: administran todos los clientes.' : 'Cuentas del panel de este cliente. Cada una pertenece a una persona y ve lo que permita su acceso: un rol y un alcance.', 'help'));
    const all = (await api('GET', '/panel-accounts', { tenant: PLATFORM_TENANT })).data;
    const rows = all.filter(a => owner ? a.kind === 'platform' : a.kind === 'company' && a.tenant_id === c.id);
    const links = el('div', undefined, 'actions no-margin');
    const manage = el('a', 'Gestionar en Administradores', 'button'); manage.href = owner ? '/cuentas.php' : `/cuentas.php?empresa=${encodeURIComponent(c.id)}`; links.append(manage);
    if (!owner && !c.archived) {
      const add = el('a', 'Crear cuenta', 'link-button'); add.href = `/cuentas.php?empresa=${encodeURIComponent(c.id)}&crear=1`; links.append(add);
      links.append(clientLink('Crear la persona primero (Personas)', c.id, '/usuarios.php'));
    }
    s.append(links);
    if (!rows.length) { s.append(el('p', owner ? 'No hay superadministradores.' : 'Aún no tiene administradores: crea la persona y luego su cuenta, o usa el asistente «Dar de alta un cliente» para un cliente nuevo.', 'notice spaced')); return; }
    table(s, 'Cuentas del panel', [['Cuenta', a => { const d = el('div'); d.append(el('strong', a.user_name || a.display_name || a.email), el('small', a.email)); return d; }],
      ['Acceso', a => a.kind === 'platform' ? 'Superadmin · todo, en todos los clientes' : a.access ? scopeSummary(a.access.role_name, a.access.scope, new Map()) : 'Sin acceso: no verá nada'],
      ['Estado', a => !a.active ? badge('Desactivada', 'bad') : a.must_change_password ? badge('Debe cambiar la contraseña', 'warn') : badge('Activa', 'good')],
      ['Último ingreso', a => when(a.last_login_at)]], rows, { stateKey: 'Ficha:cuentas' });
  };
  const devicesTab = async (c, panel) => {
    const s = surface('Equipos e instalación', panel);
    s.append(el('p', `Estas pantallas trabajan sobre un cliente: cada enlace deja elegido a ${clientName(c)} arriba.`, 'help'));
    const fact = facts(s); const count = fact('Equipos', 'Consultando…');
    devicesOf(c).then(r => { count.textContent = devicesText(r); }).catch(() => { count.textContent = 'Sin dato'; });
    const links = el('div', undefined, 'actions');
    if (!c.archived) links.append(clientLink('Registrar equipos nuevos', c.id, '/alta.php', 'button primary'));
    links.append(clientLink('Ver equipos', c.id, '/equipos.php', 'button'), clientLink('Cobertura de instalación', c.id, '/cobertura.php', 'link-button'), clientLink('Asignación de equipos', c.id, '/asignaciones.php', 'link-button'));
    s.append(links);
  };
  const onboardingTab = async (c, panel) => {
    const s = surface('Puesta en marcha', panel);
    const line = el('p', 'Calculando el avance…', 'help'); line.setAttribute('role', 'status'); s.append(line);
    const open = el('div', undefined, 'actions client-open'); open.append(clientLink('Abrir Puesta en marcha', c.id, '/puesta-en-marcha.php', 'button primary')); s.append(open);
    let r; try { r = await progressOf(c); } catch (e) { line.textContent = `No se pudo calcular el avance: ${errorMessage(e)}`; return; }
    if (r.kind !== 'ready') { line.textContent = 'No disponible para este cliente.'; return; }
    const next = nextPendingStep(r.steps);
    line.textContent = `${progressText(r)}.${next ? ` Siguiente: paso ${next.n} · ${next.title}.` : ''}`;
    const ol = el('ol', undefined, 'next-steps client-steps');
    r.steps.forEach(st => { const li = el('li'); const [text, tone] = ONBOARDING_STATUS[st.status] || ONBOARDING_STATUS.pending; li.append(el('strong', st.title), ' ', badge(text, tone)); if (st.summary) li.append(el('small', st.summary)); ol.append(li); });
    s.append(ol);
  };
  const advanced = c => {
    const adv = el('details', undefined, 'more-options client-advanced'); adv.id = 'client-advanced';
    adv.append(el('summary', 'Avanzado: archivar o eliminar el cliente'));
    const zone = el('div', undefined, 'danger-zone'); adv.append(zone);
    const button = (text, fn, cls = '') => { const b = el('button', text, cls); b.type = 'button'; b.addEventListener('click', fn); return b; };
    if (!c.archived) {
      zone.append(el('h3', 'Archivar el cliente'), el('p', 'Lo suspende (sus equipos y cuentas dejan de entrar), lo saca de su grupo empresarial y lo oculta de listas y selectores. Sus datos se conservan y se puede desarchivar.'),
        button('Archivar cliente', () => archive(c, true, () => openClient(c.id, 'resumen', 'Cliente archivado.')), 'danger'));
    } else {
      zone.append(el('h3', 'Desarchivar o eliminar'), el('p', 'Desarchivar lo devuelve a las listas (sigue suspendido). Eliminar borra definitivamente sus datos; solo queda su auditoría.'));
      const row = el('div', undefined, 'actions no-margin');
      row.append(button('Desarchivar', () => archive(c, false, () => openClient(c.id, 'resumen', 'Cliente desarchivado.'))), button('Eliminar definitivamente', () => purge(c, async () => { location.assign('/empresas.php'); }), 'danger'));
      zone.append(row);
    }
    const g = el('p', 'Los grupos empresariales se crean y editan en ', 'help'); const gl = el('a', 'la lista de Clientes'); gl.href = '/empresas.php'; g.append(gl, '.'); zone.append(g);
    return adv;
  };
  const clientHeader = (title, c = null) => {
    const h1 = document.querySelector('.page-head h1'); h1.replaceChildren(title);
    if (c) h1.append(' ', c.archived ? badge('Archivado', '') : c.id === PLATFORM_TENANT ? badge('Dueña de la plataforma', 'info') : badge(c.status === 'active' ? 'Activo' : 'Suspendido', c.status === 'active' ? 'good' : 'bad'));
    document.querySelector('.page-head p').textContent = !c ? '' : c.id === PLATFORM_TENANT ? 'Ficha de la empresa dueña de Keeper: su marca es la del producto.' : `Ficha del cliente · ${c.name}`;
    const crumbs = document.querySelector('.breadcrumb'); const list = el('a', 'Clientes'); list.href = '/empresas.php';
    crumbs.replaceChildren(crumbs.firstElementChild, el('span', '/'), list, el('span', '/'), el('span', title));
    document.title = `${title} · ${document.title.split(' · ').slice(1).join(' · ') || 'Keeper'}`;
  };
  const openClient = async (id, tab = null, note = null) => {
    action.hidden = true;
    let c;
    try { c = await api('GET', `/tenants/${id}`, { tenant: id }); }
    catch (e) {
      if (![403, 404].includes(e.status)) throw e;
      clientHeader('Cliente no encontrado'); $('page-content').replaceChildren();
      empty($('page-content'), 'Cliente no encontrado', 'No existe o fue eliminado. Vuelve a la lista de Clientes.'); done(); return;
    }
    const owner = c.id === PLATFORM_TENANT; const name = clientName(c);
    clientHeader(name, c);
    const content = $('page-content'); content.replaceChildren();
    if (c.archived) content.append(el('p', 'Cliente archivado: es de solo lectura. Para cambiarlo, desarchívalo en «Avanzado» (al final de la ficha).', 'notice'));
    const keys = owner ? ['resumen', 'marca', 'administradores'] : c.archived ? ['resumen', 'administradores', 'equipos'] : CLIENT_TABS.map(([k]) => k);
    const tabs = CLIENT_TABS.filter(([k]) => keys.includes(k));
    const drawn = new Set(); let ts = null;
    const draw = key => {
      if (!ts || drawn.has(key)) return;
      drawn.add(key); const panel = ts.panels[key];
      const again = n => openClient(c.id, key, n);
      const run = { resumen: () => summaryTab(c, panel, again, k => ts.choose(k, true)), marca: () => editor(c, panel, again), funciones: () => featuresEditor(c, panel, again),
        administradores: () => adminsTab(c, panel), equipos: () => devicesTab(c, panel), puesta: () => onboardingTab(c, panel) }[key];
      Promise.resolve().then(run).catch(e => { panel.append(el('p', e instanceof Error && !e.status ? e.message : errorMessage(e), 'error-text')); });
    };
    ts = tabSet(content, { id: 'cliente', label: `Ficha de ${name}`, tabs, initial: keys.includes(tab) ? tab : 'resumen',
      onChange: key => { history.replaceState(null, '', clientHref(c.id, key)); draw(key); } });
    const current = keys.find(k => !ts.panels[k].hidden);
    history.replaceState(null, '', clientHref(c.id, current)); draw(current);
    if (!owner) content.append(advanced(c));
    if (note) announce(note); else done();
  };
  // ---- Asistente «Dar de alta un cliente» (G2): 5 pasos y un solo POST /tenants/provision (todo o nada) -------------
  const wizard = async () => {
    const listed = (await optional(api('GET', '/roles/templates', { tenant: PLATFORM_TENANT })))?.data || [];
    const templates = listed.some(t => t.seed_key === 'corporativo') ? listed : [{ seed_key: 'corporativo', name: 'Corporativo' }, ...listed];
    const { dialog, form, body, ok, cancel, show } = dialogShell('Dar de alta un cliente');
    dialog.classList.add('wide-dialog', 'client-wizard');
    const STEPS = ['Datos', 'Qué compra', 'Primer administrador', 'Revisar y crear', 'Listo'];
    const bar = el('ol', undefined, 'wizard-steps'); bar.setAttribute('aria-label', 'Pasos del alta');
    const marks = STEPS.map((t, i) => { const li = el('li'); li.append(el('span', String(i + 1), 'wizard-num'), el('span', t)); bar.append(li); return li; });
    form.querySelector('h2').after(bar);
    const progress = el('p', '', 'help wizard-progress'); progress.setAttribute('aria-live', 'polite'); bar.after(progress);
    const panes = STEPS.map(() => { const p = el('div', undefined, 'wizard-pane'); body.append(p); return p; });
    const back = el('button', 'Anterior'); back.type = 'button'; ok.before(back);
    // 1) Datos
    const [p1, p2, p3, p4, p5] = panes;
    p1.append(el('p', 'Cómo se llama y dónde está. El país queda en su primera sede: de él salen los festivos de sus personas.'));
    const name = labeled(p1, 'Nombre del cliente', el('input')); name.maxLength = 100; name.autocomplete = 'off';
    const zoneRow = el('div', undefined, 'form-grid'); p1.append(zoneRow);
    const tz = labeled(zoneRow, 'Zona horaria', el('input')); tz.maxLength = 64; tz.value = 'America/Bogota';
    const country = labeled(zoneRow, 'País', countrySelect('CO', 'Elige el país…'));
    p1.append(el('p', 'Zona horaria en formato de la lista IANA, por ejemplo America/Bogota o America/Tegucigalpa.', 'help'));
    const siteName = labeled(p1, 'Primera sede', el('input'), 'Aquí queda su primer administrador. Se renombra o se agregan más en Estructura del cliente.'); siteName.maxLength = 120; siteName.value = 'Sede principal';
    // 2) Qué compra
    p2.append(el('p', 'El paquete marca sus funciones; puedes ajustarlas para esta venta. El plan por defecto decide qué reciben sus personas sin plan propio.'));
    const pkg = el('select'); pkg.append(new Option('Sin paquete (solo el núcleo)', '')); packages.forEach(p => pkg.append(new Option(p.name, p.id)));
    labeled(p2, 'Paquete', pkg);
    const activePlans = personPlans.filter(x => x.active);
    const defPlan = el('select'); defPlan.append(new Option('Sin plan (sus equipos no reciben controles)', '')); activePlans.forEach(x => defPlan.append(new Option(x.name, x.id)));
    defPlan.value = activePlans.find(x => x.name === 'Completo')?.id || '';
    labeled(p2, 'Plan por defecto de sus personas', defPlan, 'Solo entrega las funciones que el cliente compró.');
    const planWarn = el('p', 'Sin plan por defecto, sus equipos no reciben reglas de funciones vendibles (web, USB, descargas, instalaciones) hasta que se asigne un plan.', 'notice'); p2.append(planWarn);
    const syncPlan = () => { planWarn.hidden = !!defPlan.value; }; defPlan.addEventListener('change', syncPlan); syncPlan();
    const featBox = el('div'); p2.append(featBox);
    const boxes = featureChecks(catalog, featBox, []);
    pkg.addEventListener('change', () => { const p = packages.find(x => x.id === pkg.value); boxes.forEach(b => { b.checked = !!p && p.features.includes(b.value); }); boxes.refreshReview(); });
    // 3) Primer administrador (Q4: «Corporativo» con alcance «Todo el cliente», editable)
    p3.append(el('p', 'La persona que administrará el cliente. Se crea como persona del cliente con su cuenta del panel y su acceso, en un solo paso.'));
    const adminName = labeled(p3, 'Nombre completo', el('input')); adminName.maxLength = 160; adminName.autocomplete = 'off';
    const idRow = el('div', undefined, 'form-grid'); p3.append(idRow);
    const doc = labeled(idRow, 'Documento o cédula (opcional)', el('input')); doc.maxLength = 40; doc.autocomplete = 'off';
    const email = labeled(idRow, 'Correo para entrar al panel', el('input')); email.type = 'email'; email.maxLength = 254; email.autocomplete = 'off';
    const accessRow = el('div', undefined, 'form-grid'); p3.append(accessRow);
    const role = el('select'); templates.forEach(t => role.append(new Option(t.name, t.seed_key))); role.value = templates.some(t => t.seed_key === 'corporativo') ? 'corporativo' : templates[0].seed_key;
    labeled(accessRow, 'Rol (qué puede hacer)', role);
    const kind = el('select'); [['all', 'Todo el cliente'], ['team', TEAM_LABEL], ['self', 'Solo lo propio']].forEach(([v, t]) => kind.append(new Option(t, v))); kind.value = 'all';
    labeled(accessRow, 'Alcance (qué datos ve)', kind);
    const accessNote = el('p', '', 'help'); accessNote.setAttribute('aria-live', 'polite'); p3.append(accessNote);
    const syncAccess = () => { accessNote.textContent = role.value === 'corporativo' && kind.value === 'all' ? 'Por defecto: «Corporativo» con alcance «Todo el cliente». Puedes cambiarlo ahora o después en Administradores.' : `Elegiste: ${scopeSummary(role.selectedOptions[0]?.textContent, { kind: kind.value }, new Map())}. El valor por defecto es «Corporativo» con alcance «Todo el cliente».`; };
    role.addEventListener('change', syncAccess); kind.addEventListener('change', syncAccess); syncAccess();
    p3.append(el('p', 'Su área y su cargo quedan «Sin área» y «Sin cargo» hasta que los cambies en su ficha. La contraseña temporal se muestra al final, una sola vez.', 'help'));
    // 4) Revisar y crear
    const review = el('dl', undefined, 'facts one wizard-review'); p4.append(el('p', 'Revisa antes de crear. Se crea todo junto: si algo falla, no queda nada a medias.'), review);
    const pw = labeled(p4, 'Tu contraseña (confirmación)', el('input'), 'Crear la cuenta del administrador pide confirmar tu identidad.'); pw.type = 'password'; pw.autocomplete = 'current-password';
    const featureNames = () => boxes.filter(b => b.checked).map(b => catalog.find(f => f.code === b.value)?.name || b.value);
    const fillReview = () => {
      review.replaceChildren();
      const row = (k, v) => { const d = el('div'); d.append(el('dt', k), el('dd', v)); review.append(d); };
      row('Cliente', `${name.value.trim()} · ${tz.value.trim()} · ${countryName(country.value)}`);
      row('Primera sede', siteName.value.trim() || 'Sede principal');
      row('Paquete', pkg.selectedOptions[0].textContent);
      const fs = featureNames(); row('Funciones', fs.length ? `${fs.length}: ${fs.join(', ')}` : 'Solo el núcleo');
      row('Plan por defecto de sus personas', defPlan.selectedOptions[0].textContent);
      row('Primer administrador', `${adminName.value.trim()}${doc.value.trim() ? ` · documento ${doc.value.trim()}` : ''} · ${email.value.trim()}`);
      row('Acceso', scopeSummary(role.selectedOptions[0].textContent, { kind: kind.value }, new Map()));
    };
    let step = 0; let created = null;
    const go = (n, focus = true) => {
      step = n;
      panes.forEach((p, i) => { p.hidden = i !== n; });
      marks.forEach((li, i) => { li.classList.toggle('done', i < n); if (i === n) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current'); });
      progress.textContent = `Paso ${n + 1} de ${STEPS.length}: ${STEPS[n]}`;
      back.hidden = n === 0 || n === 4; cancel.hidden = n === 4;
      ok.textContent = n === 3 ? 'Crear cliente' : n === 4 ? 'Cerrar' : 'Siguiente';
      ok.classList.toggle('primary', true); ok.disabled = false;
      form.querySelector('.error-text').hidden = true;
      if (n === 3) fillReview();
      if (focus) (panes[n].querySelector('input:not([type=checkbox]), select') || ok).focus();
    };
    const taken = v => companies.some(c => fold(c.name) === fold(v) || fold(clientName(c)) === fold(v));
    const problem = n => {
      if (n === 0) {
        if (!name.value.trim()) return ['Escribe el nombre del cliente.', name];
        if (taken(name.value)) return ['Ya existe un cliente con ese nombre. Ábrelo desde la lista o usa otro nombre.', name];
        if (!validZone(tz.value.trim())) return ['Esa zona horaria no existe. Ejemplo: America/Bogota.', tz];
        if (!country.value) return ['Elige el país del cliente.', country];
      }
      if (n === 2) {
        if (!adminName.value.trim()) return ['Escribe el nombre del administrador.', adminName];
        if (doc.value.trim() && !DOCUMENT_RE.test(doc.value.trim())) return ['El documento lleva de 3 a 40 letras o números (puede tener puntos, espacios o guiones).', doc];
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) return ['Escribe un correo válido para entrar al panel.', email];
      }
      if (n === 3 && !pw.value) return ['Escribe tu contraseña para confirmar.', pw];
      return null;
    };
    back.addEventListener('click', () => go(step - 1));
    dialog.addEventListener('close', () => { if (created) reload().catch(fail); });
    const finish = r => {
      created = r;
      p5.replaceChildren();
      const head = el('div', undefined, 'notice'); head.setAttribute('role', 'status');
      head.append(el('strong', `${clientName(r.tenant)} quedó dado de alta.`), el('p', `Primer administrador: ${r.user.display_name} (${r.account.email}) · ${scopeSummary(r.account.access?.role_name, r.account.access?.scope, new Map())}.`));
      p5.append(head);
      p5.append(el('p', `Entrégale esta contraseña temporal a ${r.user.display_name}. Solo se muestra ahora: al entrar deberá cambiarla.`));
      p5.append(el('pre', r.temporary_password, 'secret'));
      const copy = el('button', 'Copiar contraseña'); copy.type = 'button'; copy.addEventListener('click', async () => { try { await navigator.clipboard.writeText(r.temporary_password); copy.textContent = 'Copiada'; } catch { copy.textContent = 'Selecciónala y cópiala'; } });
      p5.append(copy, el('p', `Correo para entrar: ${r.account.email}`, 'help'));
      p5.append(el('h3', 'Siguientes pasos'));
      const links = el('div', undefined, 'actions wizard-next');
      const fichaLink = el('a', 'Abrir la ficha del cliente', 'button'); fichaLink.href = clientHref(r.tenant.id);
      links.append(clientLink('Seguir en Puesta en marcha', r.tenant.id, '/puesta-en-marcha.php', 'button primary'), fichaLink, clientLink('Registrar equipos nuevos', r.tenant.id, '/alta.php', 'button'));
      p5.append(links);
      go(4, false); copy.focus();
    };
    form.addEventListener('submit', async ev => {
      ev.preventDefault();
      if (step === 4) { dialog.close(); return; }
      const p = problem(step); if (p) { show(p[0], p[1]); return; }
      if (step < 3) { go(step + 1); return; }
      ok.disabled = true; back.disabled = true;
      try {
        await reauth(pw.value);
        const r = await api('POST', '/tenants/provision', { tenant: PLATFORM_TENANT, body: {
          name: name.value.trim(), timezone: tz.value.trim(), country_code: country.value || null, site_name: siteName.value.trim() || 'Sede principal',
          package_id: pkg.value || null, features: boxes.filter(b => b.checked).map(b => b.value), default_plan_id: defPlan.value || null,
          admin: { display_name: adminName.value.trim(), email: email.value.trim(), document: doc.value.trim() || null, role: role.value, scope_kind: kind.value } } });
        pw.value = ''; back.disabled = false; finish(r);
      } catch (e) {
        back.disabled = false; ok.disabled = false;
        const detail = e.problem?.detail;
        if (e.code === 'invalid_credentials') { show('Tu contraseña no es correcta.', pw); return; }
        if (detail === 'tenant_name_taken') { go(0); show('Ya existe un cliente con ese nombre. Usa otro nombre.', name); return; }
        if (detail === 'email_in_use') { go(2); show('Ese correo ya tiene una cuenta del panel. Usa otro correo.', email); return; }
        if (detail === 'document_in_use') { go(2); show('Ese documento ya está registrado.', doc); return; }
        if (detail === 'unknown_plan') { go(1); show('Ese plan está inactivo; elige otro.', defPlan); return; }
        show(e.status === 422 ? `Revisa los datos: ${errorMessage(e)}` : e);
      }
    });
    go(0, false);
    dialog.showModal();
  };
  action.textContent = 'Dar de alta un cliente'; action.hidden = false;
  action.addEventListener('click', () => { wizard().catch(fail); });
  const params = new URLSearchParams(location.search);
  if (isUuid(params.get('cliente'))) await openClient(params.get('cliente').toLowerCase(), params.get('pestana'));
  else render();
}
const sortCompanies = list => [...list].sort((a, b) => (b.id === PLATFORM_TENANT) - (a.id === PLATFORM_TENANT) || (a.branding?.display_name || a.name).localeCompare(b.branding?.display_name || b.name, 'es'));

// ---- Personas ---------------------------------------------------------------------------------------------------
const fold = v => String(v ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').trim().toLowerCase().replace(/\s+/g, ' ');
const ORG_FIELDS = [['firm', 'Firma'], ['site', 'Sede'], ['area', 'Área'], ['position', 'Cargo']];
// Separa una linea CSV (coma o punto y coma, comillas dobles con "" escapado).
function csvRows(text) {
  const lines = text.replace(/^﻿/, '').split(/\r?\n/).filter(l => l.trim());
  if (!lines.length) return [];
  const sep = (lines[0].match(/;/g) || []).length > (lines[0].match(/,/g) || []).length ? ';' : ',';
  return lines.map(line => {
    const out = []; let cur = '', quoted = false;
    for (let i = 0; i < line.length; i++) {
      const ch = line[i];
      if (quoted) { if (ch === '"' && line[i + 1] === '"') { cur += '"'; i++; } else if (ch === '"') quoted = false; else cur += ch; }
      else if (ch === '"') quoted = true; else if (ch === sep) { out.push(cur); cur = ''; } else cur += ch;
    }
    out.push(cur); return out.map(c => c.trim());
  });
}
const sleep = ms => new Promise(r => setTimeout(r, ms));
// Reintenta cuando la API limita la velocidad (importaciones grandes).
async function patient(fn) {
  for (let attempt = 0; ; attempt++) {
    try { return await fn(); } catch (e) { if (e.status !== 429 || attempt > 8) throw e; await sleep(Math.max(1, Number(e.retryAfter) || 2) * 1000); }
  }
}
async function people() {
  const [users, org, schedules, domains, sources, calendarPage] = await Promise.all([allPages('/users'), allPages('/organization'), optional(allPages('/schedules')), optional(api('GET', '/data-domains')), optional(api('GET', '/data-sources')), optional(api('GET', '/schedules/holiday-calendars?limit=100'))]);
  let list = users; const n = names(org);
  const personUrl = u => `/miembro.php?id=${encodeURIComponent(u.id)}&tab=datos`;
  const calendars = (calendarPage?.data || []).filter(c => c.active);
  const siteCountry = u => org.find(o => o.id === u.site_id)?.country_code || null;
  // Si una fuente (p. ej. AZC One) manda en "personas", aqui no se crean ni editan: se cambian en la fuente.
  const ownerId = domains?.data?.find(d => d.domain === 'personas')?.source_id || null;
  const owner = ownerId ? (sources?.data?.find(x => x.id === ownerId)?.name || 'una fuente externa') : null;
  const units = kind => org.filter(o => o.kind === kind && o.active).sort((a, b) => a.name.localeCompare(b.name, 'es'));
  const fallback = kind => { const u = units(kind); return u.length === 1 ? u[0] : u.find(o => fold(o.name).startsWith('sin ')) || null; };
  const scheduleList = (schedules || []).sort((a, b) => a.name.localeCompare(b.name, 'es'));
  const defaultSchedule = () => scheduleList.find(s => fold(s.name).includes('por defecto')) || scheduleList[0] || null;
  // Planes asignables en esta empresa (superadmin o permiso planes.asignar; sin acceso: null y no se muestran). Cada
  // plan trae las funciones que da aquí (plan ∩ funciones del cliente). Superadmin además ve el nombre de planes inactivos.
  const isSuper = !!readSession()?.is_platform_admin;
  const [avail, allPlans] = await Promise.all([optional(api('GET', '/person-plans/available')),
    isSuper ? optional(api('GET', '/person-plans', { tenant: PLATFORM_TENANT })).then(r => r?.data || []) : []]);
  // Acceso al panel en la ficha (§5): lo edita quien puede dar accesos (superadmin o roles.gestionar).
  const myAccess = isSuper ? null : await optional(api('GET', '/me/access'));
  const canCreatePeople = isSuper || !myAccess || !!myAccess.permissions?.some(p => p.code === 'usuarios.crear');
  const planName = id => avail?.data.find(p => p.id === id)?.name || allPlans.find(p => p.id === id)?.name || null;
  const defaultLabel = avail ? `Por defecto (${planName(avail.default_plan_id) || 'sin plan'})` : '';
  // Edición en lote: datos (usuarios.editar), plan (si se pueden ver planes) y acceso (roles.gestionar). La API valida igual.
  const can = code => isSuper || !!myAccess?.permissions?.some(p => p.code === code);
  const batchFields = { data: isSuper || !myAccess || can('usuarios.editar'), plan: !!avail, access: can('roles.gestionar') };
  const canBatch = batchFields.data || batchFields.plan || batchFields.access;
  const selected = new Set();
  const render = () => {
    $('page-content').replaceChildren();
    const content = $('page-content');
    const active = list.filter(u => u.status === 'active');
    kpis([['Personas activas', String(active.length)], ['Inactivas', String(list.length - active.length), 'Retiradas o suspendidas. No cuentan en los reportes. La lista muestra las activas: para verlas, cambia el filtro Estado.'],
      ['Con acceso al panel', String(active.filter(u => u.panel_login_enabled).length)]]);
    // La lista es el directorio: quién es cada persona y dónde trabaja. Su conexión está en Equipos, su llegada en
    // Presencia y su tiempo en Productividad (auditoría de pantallas 2026-11-13).
    const ts = tabSet(content, { id: 'personas', label: 'Personas', tabs: [['lista', 'Personas'], ...(excluded === null ? [] : [['configuracion', 'Configuración']])] });
    const s = surface('Personas', ts.panels.lista);
    s.classList.add('people-list');
    renderExclusions(ts.panels.configuracion);
    // Origen y plan por defecto (F7): el plan solo se nombra si la cuenta puede verlo; nunca se infiere «sin plan» de un 403.
    s.append(el('p', `Origen de las personas: ${owner ? `${owner} (se corrigen allá)` : 'Keeper (se crean y editan aquí)'}${avail ? ` · Plan por defecto del cliente: ${planName(avail.default_plan_id) || 'sin plan'}` : ''}.`, 'help people-origin'));
    if (owner) s.append(el('p', `Las personas las gestiona ${owner}: las altas, cambios y retiros se hacen allá y llegan solos. Solo las que no vienen de ${owner} se editan aquí.`, 'notice'));
    else if (canCreatePeople) {
      const tools = el('div', undefined, 'actions no-margin');
      const imp = el('button', 'Importar desde CSV'); imp.type = 'button'; imp.addEventListener('click', importer);
      const tpl = el('button', 'Descargar plantilla CSV'); tpl.type = 'button'; tpl.addEventListener('click', template);
      tools.append(imp, tpl); s.append(tools);
    }
    if (!list.length) {
      if (owner) empty(s, `Aún no llegan personas desde ${owner}`, `Llegan con la próxima carga aplicada de ${owner}; una simulación no las crea. Revisa la carga en Fuentes de datos.`);
      else if (!canCreatePeople) empty(s, 'Aún no hay personas', 'Tu cuenta no puede crear personas: pídeselo a quien administra Personas.');
      else empty(s, 'Aún no hay personas', 'Créalas una a una con "Crear persona" o impórtalas desde un CSV (descarga la plantilla).');
      return;
    }
    // Selección para editar en lote: casillas por fila, «Seleccionar las N filtradas» (búsqueda y filtros aplicados).
    let selection = null;
    if (canBatch) {
      for (const id of [...selected]) if (!list.some(u => u.id === id)) selected.delete(id);
      const bulk = el('div', undefined, 'bulk-bar'); bulk.setAttribute('role', 'group'); bulk.setAttribute('aria-label', 'Edición en lote');
      const count = el('span', '', 'bulk-count'); count.setAttribute('aria-live', 'polite');
      const pickAll = el('button'); pickAll.type = 'button';
      const clear = el('button', 'Quitar selección', 'link-button'); clear.type = 'button';
      const edit = el('button', '', 'primary'); edit.type = 'button';
      bulk.append(count, pickAll, clear, edit);
      let visible = [];
      selection = { set: selected, key: u => u.id, label: u => u.display_name, bar: bulk, onChange: shown => {
        visible = shown; const k = selected.size;
        count.textContent = k ? `${k} seleccionada${k === 1 ? '' : 's'}` : 'Marca personas para editarlas en lote';
        pickAll.textContent = `Seleccionar las ${shown.length} filtradas`; pickAll.disabled = !shown.length || shown.every(u => selected.has(u.id));
        clear.hidden = !k; edit.textContent = `Editar seleccionadas (${k})`; edit.disabled = !k;
      } };
      pickAll.addEventListener('click', () => { visible.forEach(u => selected.add(u.id)); selection.sync(); });
      clear.addEventListener('click', () => { selected.clear(); selection.sync(); });
      edit.addEventListener('click', () => batchEditor(list.filter(u => selected.has(u.id))).catch(fail));
    }
    table(s, 'Personas', [
      ['Nombre', u => { const a = el('a', u.display_name); a.href = `/miembro.php?id=${encodeURIComponent(u.id)}`; const d = el('div'); d.append(a); if (u.email) d.append(el('small', u.email)); return d; }],
      ['Acciones', u => { const d = el('div', undefined, 'actions no-margin'); const v = el('a', 'Ver', 'link-button'); v.href = `/miembro.php?id=${encodeURIComponent(u.id)}`; d.append(v); if (batchFields.data) { const b = el('a', 'Editar', 'link-button'); b.href = personUrl(u); d.append(b); } return d; }],
      ['Cargo', u => n.get(u.position_id) || '—'], ['Área', u => n.get(u.area_id) || '—'], ['Sede', u => n.get(u.site_id) || '—'],
      ['Estado', u => badge(u.status === 'active' ? 'Activa' : 'Inactiva', u.status === 'active' ? 'good' : '')]],
      list, { filters: [['Empresa', u => n.get(u.company_id) || 'Sin empresa'], ['País', u => countryName(siteCountry(u))], ['Ciudad', u => org.find(o => o.id === u.site_id)?.city || '—'], ['Sede', u => n.get(u.site_id) || '—'], ['Área', u => n.get(u.area_id) || '—'], ['Cargo', u => n.get(u.position_id) || '—'], ['Estado', u => u.status === 'active' ? 'Activa' : 'Inactiva', 'Activa']],
        search: u => [u.display_name, u.email, u.document, n.get(u.position_id), n.get(u.company_id)], selection, stateKey: 'Personas (directorio)' });
  };
  // Cargos que no se monitorean (directivos y dueños): sus equipos nunca se aprueban solos en el alta.
  let excluded = (await optional(api('GET', '/monitoring-exclusions')))?.position_ids || null;
  const renderExclusions = parent => {
    if (excluded === null) return;
    const s = surface('Cargos que no se monitorean', parent);
    s.append(el('p', 'Directivos y dueños. Una persona con estos cargos no se monitorea, salvo que en su ficha se marque "Siempre monitorear".', 'help'));
    const boxes = checks(s, units('position').map(o => [o.id, o.name]), excluded);
    const save = el('button', 'Guardar cargos'); save.type = 'button'; s.append(save);
    save.addEventListener('click', async () => {
      try { excluded = (await api('PUT', '/monitoring-exclusions', { body: { position_ids: boxes.filter(b => b.checked).map(b => b.value) } })).position_ids; list = await allPages('/users'); render(); done(); } catch (e) { fail(e); }
    });
  };
  // Plantilla e importación CSV (F7). Las unidades se buscan por nombre (o por su ruta «Padre › Unidad» si hay dos con el
  // mismo nombre); un nombre ambiguo o parecido nunca se resuelve eligiendo el primero: la fila queda con error y sugerencias.
  const CSV_COLUMNS = [['nombre', 'Obligatorio.'], ['cedula', 'Documento de identificación. Si ya existe en el cliente, la fila se omite (no se actualiza).'],
    ['correo', 'Opcional.'], ['firma', 'Legado, opcional: solo si el cliente todavía usa firmas.'],
    ['sede', 'Nombre de la sede. Si hay dos con el mismo nombre, escribe su ruta: «Padre › Sede».'], ['area', 'Nombre del área (o su ruta).'], ['cargo', 'Nombre del cargo (o su ruta).'],
    ['horario', 'Nombre del horario. Vacío: el horario sugerido, que conviene revisar.'], ['empresa', 'Empresa interna, opcional. Vacío: sin empresa interna (todo el cliente).']];
  const template = () => {
    const ex = k => fallback(k)?.name || units(k)[0]?.name || '';
    const csv = `${CSV_COLUMNS.map(([c]) => c).join(';')}\r\n` + `Ana María Pérez;1234567890;ana.perez@empresa.com;${ex('firm')};${ex('site')};${ex('area')};${ex('position')};${defaultSchedule()?.name || ''};${units('company')[0]?.name || ''}\r\n`;
    const a = el('a'); a.href = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' })); a.download = 'plantilla-personas.csv'; a.click();
  };
  const orgMap = new Map(org.map(o => [o.id, o]));
  const pathFold = v => fold(v).replace(/\s*(›|>|\/)\s*/g, ' › ');
  const distance = (a, b) => {
    if (Math.abs(a.length - b.length) > 2) return 3;
    let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
    for (let i = 1; i <= a.length; i++) {
      const cur = [i];
      for (let j = 1; j <= b.length; j++) cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
      prev = cur;
    }
    return prev[b.length];
  };
  const similar = (a, b) => a.length >= 3 && b.length >= 3 && (a.includes(b) || b.includes(a) || distance(a, b) <= (Math.min(a.length, b.length) >= 6 ? 2 : 1));
  // { item } si hay una sola coincidencia; { ambiguous } si varias; { inactive } si solo coincide una inactiva; { near } si ninguna.
  const resolve = (pool, inactive, value, label) => {
    const v = pathFold(value);
    const exact = pool.filter(x => fold(x.name) === v || pathFold(label(x)) === v);
    if (exact.length === 1) return { item: exact[0] };
    if (exact.length > 1) return { ambiguous: exact.map(label) };
    if (inactive.some(x => fold(x.name) === v || pathFold(label(x)) === v)) return { inactive: true };
    return { near: pool.filter(x => similar(fold(x.name), fold(value).replace(/.*›\s*/, ''))).map(label).slice(0, 3) };
  };
  const unitLabel = o => orgPath(o, orgMap);
  const unitIssue = (label, v, r) => r.ambiguous ? `${label} «${v}» coincide con ${r.ambiguous.length}: ${r.ambiguous.map(x => `«${x}»`).join(', ')} (escribe la ruta para elegir una)`
    : r.inactive ? `${label} «${v}» está inactiva` : `${label} «${v}» no existe${r.near.length ? `; ¿quisiste decir ${r.near.map(x => `«${x}»`).join(' o ')}?` : ''}`;
  const importer = () => {
    const { dialog, body, ok, show } = dialogShell('Importar personas desde CSV');
    dialog.classList.add('wide-dialog');
    body.append(el('p', 'La primera fila son los títulos. Separador coma o punto y coma. Cada fila crea una persona con su propio guardado: si alguna falla, las demás quedan creadas y puedes reintentar solo las fallidas.'));
    const cols = el('details', undefined, 'more-options'); cols.append(el('summary', 'Columnas de la plantilla'));
    const dl = el('dl', undefined, 'details csv-columns'); CSV_COLUMNS.forEach(([c, t]) => { const r = el('div'); r.append(el('dt', c), el('dd', t)); dl.append(r); }); cols.append(dl); body.append(cols);
    const file = labeled(body, 'Archivo CSV (exportado de Excel o Google Sheets)', el('input')); file.type = 'file'; file.accept = '.csv,text/csv';
    const preview = el('div', undefined, 'import-preview'); preview.setAttribute('aria-live', 'polite'); body.append(preview);
    let rows = []; let tries = 0; const initialIds = new Set(list.map(u => u.id));
    const group = (title, items, tone) => {
      if (!items.length) return;
      const box = el('div', undefined, `import-group ${tone || ''}`.trim()); box.append(el('h3', `${title} (${items.length})`));
      const ul = el('ul', undefined, 'import-issues'); items.slice(0, 60).forEach(x => ul.append(x instanceof Node ? x : el('li', x)));
      if (items.length > 60) ul.append(el('li', `y ${items.length - 60} más.`)); box.append(ul); preview.append(box);
    };
    const who = x => `Fila ${x.line} (${x.payload.display_name || 'sin nombre'})`;
    const skippedItem = x => {
      const li = el('li', `${who(x)}: ${x.skip}`);
      const existing = x.payload.document && list.find(u => u.document === x.payload.document);
      if (existing) { const a = el('a', 'abrir persona'); a.href = personUrl(existing); li.append(' · ', a); }
      return li;
    };
    file.addEventListener('change', async () => {
      preview.replaceChildren(); rows = []; tries = 0; ok.disabled = true; ok.hidden = false;
      dialog.querySelector('form > .error-text').hidden = true;
      const f = file.files[0]; if (!f) return;
      const lines = csvRows(await f.text());
      if (lines.length < 2) { show('El archivo no tiene filas de personas.'); return; }
      const head = lines[0].map(fold);
      const col = (...keys) => head.findIndex(h => keys.includes(h));
      const idx = { name: col('nombre', 'name', 'nombre completo'), doc: col('cedula', 'documento', 'cc', 'identificacion'), email: col('correo', 'email', 'e-mail'),
        firm: col('firma'), site: col('sede'), area: col('area'), position: col('cargo'), schedule: col('horario'), company: col('empresa', 'empresa del grupo') };
      if (idx.name < 0) { show('Falta la columna "nombre".'); return; }
      const known = new Set(list.map(u => u.document).filter(Boolean));
      const seen = new Set();
      const schedPool = scheduleList;
      for (const [i, r] of lines.slice(1).entries()) {
        const get = k => idx[k] >= 0 ? (r[idx[k]] || '').trim() : '';
        const problems = []; const assumes = []; const assume = (key, text) => assumes.push([key, text]); const payload = { display_name: get('name'), document: get('doc').replace(/[\s.\-]/g, '') || null, email: get('email') || null };
        if (!payload.display_name) problems.push('sin nombre');
        if (payload.email && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(payload.email)) problems.push('correo inválido');
        for (const [kind, label] of ORG_FIELDS) {
          const v = get(kind);
          if (!v) {
            const fb = fallback(kind);
            if (fb) { payload[`${kind}_id`] = fb.id; if (kind !== 'firm') assume(`${kind}:${fb.id}`, `${label} vacía: se usa «${fb.name}»`); }
            else if (kind !== 'firm') problems.push(`${label} vacía y no hay «Sin …» ni una única opción`);
            continue;
          }
          const res = resolve(units(kind), org.filter(o => o.kind === kind && !o.active), v, unitLabel);
          if (res.item) payload[`${kind}_id`] = res.item.id; else problems.push(unitIssue(label, v, res));
        }
        const sv = get('schedule');
        if (!sv) { payload.schedule_id = null; assume('schedule:default', 'Horario vacío: se usa el predeterminado de la empresa'); }
        else { const res = resolve(schedPool, [], sv, s => s.name); if (res.item) payload.schedule_id = res.item.id; else problems.push(unitIssue('Horario', sv, res).replace('está inactiva', 'está inactivo')); }
        const cv = get('company');
        if (cv) { const res = resolve(units('company'), org.filter(o => o.kind === 'company' && !o.active), cv, unitLabel); if (res.item) payload.company_id = res.item.id; else problems.push(unitIssue('Empresa', cv, res)); }
        let skip = null;
        if (payload.document && known.has(payload.document)) skip = 'la cédula ya existe en el cliente (no se actualiza)';
        else if (payload.document && seen.has(payload.document)) skip = 'cédula repetida en el archivo';
        if (payload.document) seen.add(payload.document);
        rows.push({ line: i + 2, payload, problems, skip, assumes, state: problems.length ? 'error' : skip ? 'skipped' : 'ready' });
      }
      const ready = rows.filter(x => x.state === 'ready'), bad = rows.filter(x => x.state === 'error'), skipped = rows.filter(x => x.state === 'skipped');
      // Supuestos («Sin …», horario sugerido) de las filas que sí se crearán: no equivalen a una asignación revisada.
      const assumed = new Map(); ready.flatMap(x => x.assumes).forEach(([key, text]) => assumed.set(key, { text, count: (assumed.get(key)?.count || 0) + 1 }));
      preview.append(el('p', `${ready.length} listas para crear · ${skipped.length} omitidas · ${bad.length} con errores.`, 'import-summary'));
      group('Con errores: no se crearán', bad.map(x => `${who(x)}: ${x.problems.join('; ')}`), 'bad');
      group('Omitidas', skipped.map(skippedItem));
      if (assumed.size && ready.length) group('Valores supuestos: revísalos', [...assumed.values()].map(a => `${a.text} en ${a.count} fila${a.count === 1 ? '' : 's'}.`), 'warn');
      ok.disabled = !ready.length; ok.textContent = `Crear ${ready.length} persona${ready.length === 1 ? '' : 's'}`;
    });
    ok.disabled = true; ok.textContent = 'Crear personas';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      const todo = rows.filter(x => x.state === 'ready' || x.state === 'failed');
      if (!todo.length) return;
      ok.disabled = true; file.disabled = true;
      // Reintento: antes de repetir se relee Personas; lo que ya quedó creado (respuesta perdida) no se vuelve a crear.
      if (tries > 0) {
        try {
          list = await allPages('/users');
          for (const x of todo) {
            const d = x.payload.document;
            const made = d ? list.find(u => u.document === d) : list.find(u => !initialIds.has(u.id) && fold(u.display_name) === fold(x.payload.display_name) && (u.email || null) === x.payload.email && !rows.some(y => y.created === u.id));
            if (made) { x.state = 'created'; x.created = made.id; x.note = 'ya estaba creada (intento anterior)'; }
          }
        } catch (e) { show(e); ok.disabled = false; file.disabled = false; return; }
      }
      tries++;
      preview.replaceChildren();
      const progress = el('p', '', 'help'); progress.setAttribute('role', 'status'); preview.append(progress);
      const pending = todo.filter(x => x.state !== 'created');
      for (const [i, x] of pending.entries()) {
        progress.textContent = `Creando ${i + 1} de ${pending.length}…`;
        try { const u = await patient(() => api('POST', '/users', { body: x.payload })); list = [...list, u]; x.state = 'created'; x.created = u.id; }
        catch (e) {
          if (e.problem?.detail === 'document_in_use') { x.state = 'skipped'; x.skip = 'la cédula ya existe en el cliente (no se actualiza)'; }
          else { x.state = 'failed'; x.error = personError(e); }
        }
      }
      render(); done();
      const created = rows.filter(x => x.state === 'created'), failed = rows.filter(x => x.state === 'failed'), skipped = rows.filter(x => x.state === 'skipped'), bad = rows.filter(x => x.state === 'error');
      progress.textContent = `Resultado: ${created.length} creada${created.length === 1 ? '' : 's'} · ${skipped.length} omitida${skipped.length === 1 ? '' : 's'} · ${failed.length} con error al crear · ${bad.length} no enviada${bad.length === 1 ? '' : 's'} por errores del archivo.`;
      $('page-status').textContent = `${created.length} persona${created.length === 1 ? '' : 's'} creada${created.length === 1 ? '' : 's'} desde CSV${failed.length ? `; ${failed.length} con error` : ''}.`;
      if (!failed.length && !bad.length && !skipped.length) { dialog.close(); return; }
      group('Con error al crear: puedes reintentarlas', failed.map(x => `${who(x)}: ${x.error}`), 'bad');
      group('Con errores del archivo: corrige el CSV y vuelve a cargarlo', bad.map(x => `${who(x)}: ${x.problems.join('; ')}`), 'bad');
      group('Omitidas', skipped.map(skippedItem));
      group('Creadas', created.map(x => `${who(x)}${x.note ? `: ${x.note}` : ''}`), 'good');
      if (failed.length) { ok.textContent = `Reintentar ${failed.length} fallida${failed.length === 1 ? '' : 's'}`; ok.disabled = false; ok.hidden = false; }
      else ok.hidden = true;
      file.disabled = false;
      dialog.querySelector('.dialog-footer button[type=button]').textContent = 'Cerrar';
    });
    dialog.showModal();
  };
  // Edición en lote (POST /users/batch): se marcan los campos a cambiar, «Revisar cambios» hace una simulación (dry_run)
  // que dice a cuántas se aplica y por qué no a las demás, y «Aplicar» repite lo mismo de verdad. Cada persona pasa por
  // las mismas validaciones que su ficha (alcance, fuente que gestiona el dato, delegación de accesos).
  const batchEditor = async picked => {
    const roles = batchFields.access ? (await optional(allPages('/roles'))) || [] : [];
    const plural = k => `${k} persona${k === 1 ? '' : 's'}`;
    const { dialog, body, ok, show } = dialogShell(`Editar ${plural(picked.length)} a la vez`);
    dialog.classList.add('wide-dialog');
    body.append(el('p', 'Marca solo lo que quieres cambiar; lo demás queda como está en cada persona. Antes de aplicar verás a cuántas se les puede cambiar y por qué no a las demás.'));
    const sourceName = id => sources?.data?.find(x => x.id === id)?.name || 'una fuente externa';
    const ownerOf = domain => { const d = domains?.data?.find(x => x.domain === domain); return d?.source_id ? sourceName(d.source_id) : null; };
    const fields = [];
    const add = (key, label, control, { domain = null, read, text, help = null }) => {
      const row = el('div', undefined, 'batch-field'); body.append(row);
      const on = el('input'); on.type = 'checkbox'; const l = el('label', undefined, 'check'); l.append(on, ` Cambiar ${label.toLowerCase()}`); row.append(l);
      const box = el('div', undefined, 'batch-control'); box.hidden = true; row.append(box);
      if (control instanceof Node) { const c = el('label', label); c.append(control); box.append(c); }
      const owner = domain ? ownerOf(domain) : null;
      const linked = owner ? picked.filter(u => u.managed_by).length : 0;
      const note = [help, owner && linked ? `${owner} gestiona este dato para ${linked === picked.length ? 'todas las elegidas' : `${linked} de las elegidas`}: a ellas no se les cambia aquí.` : null].filter(Boolean).join(' ');
      if (note) box.append(el('p', note, 'help'));
      on.addEventListener('change', () => { box.hidden = !on.checked; });
      fields.push({ key, label, on, box, read, text });
      return box;
    };
    const select = (items, first) => { const s = el('select'); if (first) s.append(new Option(first[1], first[0])); items.forEach(([v, t]) => s.append(new Option(t, v))); return s; };
    const unitItems = kind => units(kind).map(o => [o.id, o.name]);
    const shownText = s => s.selectedOptions[0]?.textContent || '—';
    if (batchFields.data) {
      for (const [kind, label, first] of [['company', 'Empresa interna', ['', 'Sin empresa interna (todo el cliente)']], ['site', 'Sede', ['', 'Elige la sede…']], ['area', 'Área', ['', 'Elige el área…']], ['position', 'Cargo', ['', 'Elige el cargo…']]]) {
        const s = select(unitItems(kind), first);
        add(`${kind}_id`, label, s, { domain: { company: 'empresas', site: 'sedes', area: 'areas', position: 'cargos' }[kind], text: () => shownText(s),
          read: out => { if (kind !== 'company' && !s.value) return `Elige ${label.toLowerCase()}.`; out.changes[`${kind}_id`] = s.value || null; return null; } });
      }
      const boss = select(list.filter(u => u.status === 'active').sort((a, b) => a.display_name.localeCompare(b.display_name, 'es')).map(u => [u.id, u.display_name]), ['', 'Nadie']);
      add('reports_to_user_id', 'Jefe (reporta a)', boss, { domain: 'jerarquia', text: () => shownText(boss), read: out => { out.changes.reports_to_user_id = boss.value || null; return null; } });
      const sched = select(scheduleList.map(x => [x.id, x.name]), ['', 'Predeterminado de empresa (sin horario propio)']);
      add('schedule_id', 'Horario', sched, { domain: 'horarios', text: () => shownText(sched), read: out => { out.changes.schedule_id = sched.value || null; return null; } });
      if (calendarPage) {
        const cal = select(calendars.map(c => [c.id, c.name]), ['', 'Automático (festivos del país de su sede)']);
        add('holiday_calendar_id', 'Calendario de festivos', cal, { text: () => shownText(cal), read: out => { out.changes.holiday_calendar_id = cal.value || null; return null; } });
      }
      const st = select([['active', 'Activa'], ['inactive', 'Inactiva (retirada)']]);
      add('status', 'Estado', st, { domain: 'personas', help: 'Retirar revoca sus equipos: dejan de reportar.', text: () => shownText(st), read: out => { out.changes.status = st.value; return null; } });
    }
    if (batchFields.plan) {
      const plan = select(avail.data.map(x => [x.id, x.name]), ['', defaultLabel]);
      add('plan', 'Plan', plan, { help: 'Define qué funciones de persona reciben. El plan no concede permisos para administrar el panel.', text: () => shownText(plan), read: out => { out.plan = { plan_id: plan.value || null }; return null; } });
    }
    if (batchFields.access && roles.length) {
      const box = add('access', 'Acceso al panel (rol y alcance)', null, { help: 'Solo puedes dar roles y alcances que no superen los tuyos; a quien ya tenga más acceso que tú no se le cambia.',
        text: () => { const a = ed.read(); return a ? scopeSummary(roles.find(r => r.id === a.role_id)?.name || 'Rol', a.scope, n) : '—'; },
        read: out => { const p = ed.problem(); if (p) return p; out.access = ed.read(); return null; } });
      const ed = accessEditor(box, { roles, org });
    }
    const preview = el('div', undefined, 'batch-preview'); preview.setAttribute('aria-live', 'polite'); body.append(preview);
    const request = () => {
      const out = { changes: {} }; const chosen = fields.filter(f => f.on.checked);
      if (!chosen.length) return ['Marca al menos un dato para cambiar.'];
      for (const f of chosen) { const p = f.read(out); if (p) return [p]; }
      if (!Object.keys(out.changes).length) delete out.changes;
      return [null, out, chosen];
    };
    const run = async (payload, dry) => {
      const results = [];
      for (let i = 0; i < picked.length; i += 500) {
        const users = picked.slice(i, i + 500).map(u => ({ id: u.id, version: u.version }));
        results.push(...(await patient(() => api('POST', '/users/batch', { body: { ...payload, users, dry_run: dry } }))).results);
      }
      return results;
    };
    const why = (r, chosen) => {
      const d = r.detail, c = r.error_code;
      if (d === 'managed_by_source') {
        const owners = [...new Set(chosen.map(f => ({ company_id: 'empresas', site_id: 'sedes', area_id: 'areas', position_id: 'cargos', reports_to_user_id: 'jerarquia', schedule_id: 'horarios', status: 'personas' }[f.key])).filter(Boolean).map(ownerOf).filter(Boolean))];
        return `esos datos los gestiona ${owners.join(' / ') || 'una fuente externa'} (se cambian allá)`;
      }
      return { scope_denied: 'el cambio las dejaría fuera de tu alcance', delegation_exceeds_own_access: 'tienen (o recibirían) un acceso mayor que el tuyo',
        hierarchy_cycle: 'el jefe elegido les reporta (directa o indirectamente) o es la misma persona', unknown_manager: 'el jefe elegido ya no existe',
        unknown_plan: 'ese plan está inactivo', policy_conflict: 'en el destino hay reglas que chocan entre sí (una bloquea y otra permite lo mismo) y se aplicarían a sus equipos; corrígelas en Reglas', role_inactive: 'ese rol está inactivo', role_not_found: 'ese rol ya no existe', group_scope_invalid: 'ese alcance no es válido' }[d]
        || { resource_not_found: 'están fuera de tu alcance o ya no existen', version_conflict: 'alguien las modificó después de cargar la lista (recarga la página)',
          validation_failed: 'algún dato no es válido para ellas (p. ej. el área no corresponde a su sede)', invalid_transition: 'el cambio choca con otros datos',
          permission_denied: 'tu cuenta no tiene permiso para ese cambio' }[c] || `error ${c}`;
    };
    const summary = (results, chosen, dry) => {
      preview.replaceChildren();
      const good = results.filter(r => r.ok).length;
      const what = chosen.map(f => `${f.label.toLowerCase()} a «${f.text()}»`).join(', ');
      preview.append(el('p', good ? `${dry ? 'Se cambiará' : 'Se cambió'} ${what} en ${plural(good)}.` : 'No se puede aplicar a ninguna de las personas elegidas.', good ? 'notice' : 'error-text'));
      if (dry && good && request()[1]?.changes?.status === 'inactive') preview.append(el('p', 'Las personas retiradas pierden sus equipos (quedan revocados y dejan de reportar).', 'help'));
      const groups = new Map();
      for (const r of results.filter(x => !x.ok)) { const k = why(r, chosen); groups.set(k, [...(groups.get(k) || []), r]); }
      if (groups.size) {
        const ul = el('ul', undefined, 'import-issues');
        for (const [reason, rs] of groups) {
          const who = rs.slice(0, 8).map(r => list.find(u => u.id === r.id)?.display_name || r.id).join(', ') + (rs.length > 8 ? ` y ${rs.length - 8} más` : '');
          const msg = rs.find(r => r.message)?.message;
          ul.append(el('li', `${rs.length} no se ${rs.length === 1 ? 'puede' : 'pueden'} cambiar porque ${reason}${msg && rs.length === 1 ? ` (${msg})` : ''}: ${who}.`));
        }
        preview.append(ul);
      }
      return good;
    };
    let reviewed = null; // payload revisado; cualquier cambio en el formulario obliga a revisar de nuevo
    const reset = () => { reviewed = null; ok.textContent = 'Revisar cambios'; ok.disabled = false; };
    body.addEventListener('change', e => { if (!preview.contains(e.target)) { preview.replaceChildren(); reset(); } });
    reset();
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      const [problem, payload, chosen] = request();
      if (problem) { show(problem); return; }
      dialog.querySelector('form > .error-text').hidden = true; ok.disabled = true;
      try {
        if (!reviewed) {
          ok.textContent = 'Revisando…';
          const good = summary(await run(payload, true), chosen, true);
          reviewed = payload; ok.textContent = good ? `Aplicar a ${plural(good)}` : 'Revisar cambios'; ok.disabled = !good;
          if (!good) reviewed = null;
          return;
        }
        ok.textContent = 'Aplicando…';
        const results = await run(reviewed, false);
        const good = summary(results, chosen, false);
        selected.clear(); results.filter(r => !r.ok).forEach(r => selected.add(r.id));
        list = await allPages('/users'); render();
        $('page-status').textContent = `${plural(good)} actualizada${good === 1 ? '' : 's'}${selected.size ? `; ${selected.size} sin cambiar siguen seleccionadas` : ''}.`;
        if (!selected.size) { dialog.close(); return; }
        ok.hidden = true; dialog.querySelector('.dialog-footer button').textContent = 'Cerrar';
      } catch (e) { show(personError(e)); reset(); }
    });
    dialog.showModal();
  };
  // Revisión UX M3: el alta es por bloques en su propia pantalla (miembro.php?nueva=1); «Editar» de cada fila abre su ficha.
  const action = $('page-action'); action.textContent = 'Crear persona'; action.hidden = !!owner || !canCreatePeople; action.addEventListener('click', () => { location.href = '/miembro.php?nueva=1'; });
  render();
}

// ---- Ficha única de la persona (revisión UX G1 · PER-4) y alta por bloques (M3 · PER-2/3) ---------------------------
// Las pestañas antiguas se traducen a la navegación actual; cada formulario conserva su guardado independiente.
// Pestañas por capas (Koichi 2026-11-13): Indicadores · Por día · Registro, y aparte su Equipo, sus Reglas y sus Datos.
// Los enlaces viejos (?tab=resumen, ventanas, linea, controles, presencia…) se traducen a la pestaña nueva.
const PERSON_TABS = [['indicadores', 'Indicadores'], ['dia', 'Por día'], ['registro', 'Registro'], ['equipo', 'Equipo'], ['politicas', 'Reglas'], ['datos', 'Datos y acceso']];
const PERSON_ALIASES = { acceso: 'datos', equipos: 'equipo', controles: 'equipo', ubicacion: 'equipo', actividad: 'indicadores', resumen: 'indicadores', ventanas: 'indicadores', linea: 'registro', presencia: 'dia', reglas: 'politicas' };
const UNIT_EMPTY = { company: 'Aún no hay empresas internas (es opcional).', site: 'Aún no hay sedes: crea la primera para asignarla a personas.', area: 'Aún no hay áreas: crea la primera para asignarla a personas.', position: 'Aún no hay cargos: crea el primero para asignarlo a personas.' };
const clock = () => new Intl.DateTimeFormat('es-CO', { timeStyle: 'short' }).format(new Date()).replace(/\.$/, '');
// Guardado fallido de una persona, en español (conflictos, validaciones y §7 de v4-clientes-funciones-accesos.md).
function personError(e) {
  const d = e?.problem?.detail;
  if (d === 'hierarchy_cycle') return 'Ese jefe reporta (directa o indirectamente) a esta persona: no puede ser su jefe.';
  if (d === 'document_in_use') return 'Esa cédula ya pertenece a otra persona de la empresa.';
  if (d === 'invalid_document') return 'La cédula no es válida.';
  if (d === 'unknown_plan') return 'Ese plan está inactivo; actívalo o elige otro.';
  if (e?.status === 412) return 'Alguien más la modificó: recarga la página.';
  if (e?.status === 403 && !d) return 'Tu cuenta no tiene permiso para guardar este cambio.';
  return errorMessage(e);
}
// Lo que la ficha y el alta necesitan del cliente y de la cuenta. Los permisos solo deciden qué se muestra editable.
async function personContext() {
  const isSuper = !!readSession()?.is_platform_admin;
  const me = isSuper ? null : await loadAccess();
  const has = code => isSuper || !!me?.permissions?.some(p => p.code === code);
  const canAssign = has('roles.gestionar');
  const [org, users, schedules, calendarPage, avail, allPlans, domains, sources, roles] = await Promise.all([
    optional(allPages('/organization')), optional(allPages('/users')), optional(allPages('/schedules')), optional(api('GET', '/schedules/holiday-calendars?limit=100')),
    optional(api('GET', '/person-plans/available')), isSuper ? optional(api('GET', '/person-plans', { tenant: PLATFORM_TENANT })).then(r => r?.data || []) : [],
    optional(api('GET', '/data-domains')), optional(api('GET', '/data-sources')), canAssign ? optional(allPages('/roles')).then(r => r || []) : []]);
  const ownerId = domains?.data?.find(d => d.domain === 'personas')?.source_id || null;
  // Un dominio que trae una fuente externa (p. ej. horarios desde AZC One) no se crea aquí.
  const externalOwner = domain => !!domains?.data?.find(d => d.domain === domain)?.source_id;
  const ctx = {
    isSuper, me, has, org: org || [], orgDenied: !org, users: users || [], roles, avail,
    canSchedules: has('horarios.editar') && !!schedules && !externalOwner('horarios'),
    // + Nuevo rol (F11) desde el acceso: quien gestiona roles y, en un cliente, con la autogestión contratada.
    canRoles: canAssign && (isSuper || (me?.features || []).includes('autogestion_accesos')),
    schedules: (schedules || []).sort((a, b) => a.name.localeCompare(b.name, 'es')), calendarPage, calendars: (calendarPage?.data || []).filter(c => c.active),
    owner: ownerId ? (sources?.data?.find(x => x.id === ownerId)?.name || 'una fuente externa') : null,
    canEdit: has('usuarios.editar'), canCreate: has('usuarios.crear'), canAssign: canAssign && roles.length > 0, canUnits: has('organizacion.editar'),
    canAccounts: isSuper || (!!me && allowed(me, 'accounts')), canIntake: isSuper || (!!me && allowed(me, 'intake')),
  };
  ctx.units = kind => ctx.org.filter(o => o.kind === kind && o.active).sort((a, b) => a.name.localeCompare(b.name, 'es'));
  ctx.unitName = id => ctx.org.find(o => o.id === id)?.name || null;
  ctx.planName = id => avail?.data.find(p => p.id === id)?.name || allPlans.find(p => p.id === id)?.name || null;
  ctx.defaultLabel = avail ? `Por defecto (${ctx.planName(avail.default_plan_id) || 'sin plan'})` : '';
  ctx.receives = planId => {
    const plan = avail.data.find(p => p.id === planId) || avail.data.find(p => p.id === avail.default_plan_id);
    const list = plan ? avail.features.filter(f => plan.features.includes(f.code)).map(f => f.name) : [];
    return `Recibe: ${list.length ? list.join(', ') : 'ninguna función de persona'}.`;
  };
  // Plan efectivo: el propio si está activo; si no, el por defecto del cliente.
  ctx.effectivePlan = u => {
    if (!avail) return null;
    const own = avail.data.find(p => p.id === u.plan_id);
    if (own) return { name: own.name, origin: 'Propio', planId: own.id };
    return { name: ctx.defaultLabel, origin: u.plan_id ? `Su plan propio (${ctx.planName(u.plan_id) || 'Plan'}) está inactivo` : 'Heredado del cliente', planId: avail.default_plan_id };
  };
  ctx.defaultRole = roles.find(r => r.active && fold(r.name) === 'colaborador') || null;
  ctx.accountsHref = (u, create) => {
    const q = new URLSearchParams(); if (isSuper) q.set('empresa', tenant);
    if (create) { q.set('persona', u.id); q.set('crear', '1'); }
    return `/cuentas.php${q.toString() ? `?${q}` : ''}`;
  };
  return ctx;
}
// Selector de una unidad (sede, área, cargo, empresa interna) con «+ Nueva …» si la cuenta puede crearla: el
// catálogo vacío se anticipa con su mensaje y la unidad creada queda elegida sin salir del formulario.
function unitField(parent, ctx, kind, label, value, { optionalText = null, onCreated } = {}) {
  const wrap = el('div', undefined, 'unit-field'); parent.append(wrap);
  const sel = el('select');
  const fill = v => {
    sel.replaceChildren(new Option(optionalText || `Elige ${label.toLowerCase()}…`, ''));
    ctx.units(kind).forEach(o => sel.append(new Option(o.name, o.id)));
    if (v && ![...sel.options].some(o => o.value === v)) sel.append(new Option(`${ctx.unitName(v) || 'Unidad no disponible'} (inactiva)`, v));
    sel.value = v || '';
  };
  fill(value); labeled(wrap, label, sel);
  const hint = el('p', '', 'help'); wrap.append(hint);
  const tab = ORG_TABS.find(t => t.kind === kind);
  const syncHint = () => {
    const none = !ctx.units(kind).length;
    hint.textContent = none ? `${UNIT_EMPTY[kind] || 'Sin unidades disponibles.'}${ctx.canUnits || kind === 'company' ? '' : ' Pide a quien administra Organización que la cree.'}` : '';
    hint.hidden = !none;
  };
  syncHint();
  if (ctx.canUnits && tab?.create) {
    const add = el('button', tab.create, 'link-button'); add.type = 'button'; wrap.append(add);
    add.addEventListener('click', () => openOrgCreate({ kind, org: ctx.org, onCreated: created => {
      ctx.org.push(created); fill(created.id); syncHint(); sel.dispatchEvent(new Event('change', { bubbles: true }));
      onCreated?.(created); sel.focus();
    } }));
  }
  return sel;
}
// Datos básicos de la persona (nombre, cédula, correo) y, aparte, jefe y monitoreo.
function identityFields(parent, ctx, u, extras = parent) {
  const name = labeled(parent, 'Nombre completo', el('input')); name.maxLength = 160; name.value = u?.display_name || ''; name.autocomplete = 'off';
  const doc = labeled(parent, 'Cédula', el('input'), 'Con ella, al instalar Keeper en su PC, el equipo queda asignado a esta persona.'); doc.maxLength = 40; doc.inputMode = 'numeric'; doc.value = u?.document || '';
  const email = labeled(parent, 'Correo (opcional)', el('input')); email.type = 'email'; email.maxLength = 254; email.value = u?.email || '';
  const boss = el('select'); boss.append(new Option('Nadie', ''));
  ctx.users.filter(x => x.status === 'active' && x.id !== u?.id).sort((a, b) => a.display_name.localeCompare(b.display_name, 'es')).forEach(x => boss.append(new Option(x.display_name, x.id)));
  if (u?.reports_to_user_id && ![...boss.options].some(o => o.value === u.reports_to_user_id)) boss.append(new Option('Persona fuera de tu alcance o inactiva', u.reports_to_user_id));
  boss.value = u?.reports_to_user_id || ''; labeled(extras, 'Reporta a (jefe)', boss, 'Con esto el jefe puede ver a su equipo si su acceso tiene el alcance "Su equipo".');
  const mon = el('select'); [['auto', 'Automático (según el cargo)'], ['monitored', 'Siempre monitorear'], ['excluded', 'No monitorear (directivo, dueño)']].forEach(([v, t]) => mon.append(new Option(t, v)));
  mon.value = u?.monitoring_override || 'auto'; labeled(extras, 'Monitoreo', mon);
  return { name, doc, email, boss, mon,
    read: () => ({ display_name: name.value.trim(), document: doc.value.trim() || null, email: email.value.trim() || null, reports_to_user_id: boss.value || null, monitoring_override: mon.value }) };
}
// Ubicación laboral: empresa interna, sede, área, cargo (y firma si existen), horario y festivos.
function laborFields(parent, ctx, u, extras = parent) {
  const grid = el('div', undefined, 'form-grid'); parent.append(grid);
  const fallback = kind => { const list = ctx.units(kind); return list.length === 1 ? list[0] : list.find(o => fold(o.name).startsWith('sin ')) || null; };
  const pick = kind => u ? u[`${kind}_id`] : fallback(kind)?.id;
  const company = unitField(grid, ctx, 'company', 'Empresa interna', u?.company_id, { optionalText: 'Sin empresa interna (todo el cliente)' });
  const selects = { site: unitField(grid, ctx, 'site', 'Sede', pick('site')), area: unitField(grid, ctx, 'area', 'Área', pick('area')), position: unitField(grid, ctx, 'position', 'Cargo', pick('position')) };
  // Firmas: solo mientras existan (no se crean nuevas; las reemplazan las empresas internas).
  if (ctx.units('firm').length || u?.firm_id) selects.firm = unitField(grid, ctx, 'firm', 'Firma', pick('firm'), { optionalText: 'Sin firma (se asigna después)' });
  const sched = el('select');
  const fillSchedules = v => {
    sched.replaceChildren(new Option('Predeterminado de empresa (sin horario propio)', '')); ctx.schedules.forEach(x => sched.append(new Option(x.placeholder ? `${x.name} · usa el predeterminado` : x.name, x.id)));
    if (v && ![...sched.options].some(o => o.value === v)) sched.append(new Option('Horario no disponible', v));
    sched.value = v || '';
  };
  fillSchedules(u?.schedule_id || '');
  const schedWrap = el('div', undefined, 'unit-field'); grid.append(schedWrap);
  labeled(schedWrap, 'Horario', sched);
  const schedHint = el('p', 'Sin horario propio se usa el predeterminado configurado en Horarios.', 'help');
  schedHint.hidden = !schedHint.textContent; schedWrap.append(schedHint);
  // + Nuevo horario (F6): el mismo editor de Horarios; el creado queda elegido y el resto del formulario no se toca.
  if (ctx.canSchedules) {
    const add = el('button', '+ Nuevo horario', 'link-button'); add.type = 'button'; schedWrap.append(add);
    add.addEventListener('click', () => openScheduleEditor(null, {
      note: 'Se crea en Horarios y queda elegido para esta persona. Lo que ya escribiste en el formulario no se pierde.',
      onSaved: created => {
        ctx.schedules = [...ctx.schedules, created].sort((a, b) => a.name.localeCompare(b.name, 'es'));
        fillSchedules(created.id); sched.dispatchEvent(new Event('change', { bubbles: true }));
        schedHint.textContent = `Horario «${created.name}» creado y elegido (${scheduleSummary(created)}, ${created.timezone}).`; schedHint.hidden = false;
        sched.focus();
      } }));
  }
  let holidays = null;
  if (ctx.calendarPage) {
    holidays = el('select'); holidays.append(new Option('Automático (festivos del país de su sede)', '')); ctx.calendars.forEach(c => holidays.append(new Option(c.name, c.id)));
    holidays.value = u?.holiday_calendar_id || ''; labeled(extras, 'Festivos', holidays, 'Solo cambia si esta persona sigue un calendario distinto al del país de su sede.');
  }
  const missing = () => ['site', 'area', 'position'].filter(k => !selects[k].value).map(k => kinds[k].toLowerCase());
  const read = () => {
    const out = { schedule_id: sched.value || null };
    for (const [k] of ORG_FIELDS) out[`${k}_id`] = selects[k] ? (selects[k].value || null) : (u?.[`${k}_id`] ?? null);
    if (!u || (company.value || null) !== (u.company_id || null)) out.company_id = company.value || null;
    if (holidays && (!u || (holidays.value || null) !== (u.holiday_calendar_id || null))) out.holiday_calendar_id = holidays.value || null;
    return out;
  };
  return { missing, read, company, selects, sched, holidays, fields: { company_id: company, schedule_id: sched, ...Object.fromEntries(Object.entries(selects).map(([k, v]) => [`${k}_id`, v])) } };
}
const formValues = root => JSON.stringify([...root.querySelectorAll('input, select, textarea')].map(i => i.type === 'checkbox' ? i.checked : i.value));
// Pie de un bloque: botón de guardar con su propio estado (éxito u error), independiente de los demás bloques.
function blockFooter(parent, text) {
  const bar = el('div', undefined, 'block-actions'); parent.append(bar);
  const save = el('button', text, 'primary'); save.type = 'submit';
  const status = el('p', '', 'help'); status.setAttribute('role', 'status');
  const error = el('p', '', 'error-text'); error.setAttribute('role', 'alert'); error.hidden = true;
  bar.append(save, status); parent.append(error);
  return { save, ok: t => { status.textContent = t; error.hidden = true; }, fail: t => { error.textContent = t; error.hidden = false; status.textContent = ''; }, busy: on => { save.disabled = on; if (on) { status.textContent = 'Guardando…'; error.hidden = true; } } };
}
function personHeader(ctx, u, title) {
  const name = title || u.display_name;
  const h1 = document.querySelector('.page-head h1'); h1.replaceChildren(name);
  if (u) h1.append(' ', badge(u.status === 'active' ? 'Activa' : 'Inactiva', u.status === 'active' ? 'good' : ''));
  const sub = document.querySelector('.page-head p');
  if (u) {
    const site = ctx.org.find(o => o.id === u.site_id);
    sub.textContent = [['Empresa', ctx.unitName(u.company_id)], ['Sede', site ? `${site.name}${site.city ? ` (${site.city})` : ''}` : null], ['Área', ctx.unitName(u.area_id)], ['Cargo', ctx.unitName(u.position_id)]]
      .filter(([, v]) => v).map(([k, v]) => `${k}: ${v}`).join(' · ') || (u.email || 'Sin datos laborales visibles');
  } else sub.textContent = 'Paso a paso: datos básicos, ubicación laboral y, si quieres, acceso y plan.';
  const crumbs = document.querySelector('.breadcrumb');
  const people = el('a', 'Personas'); people.href = '/usuarios.php';
  crumbs.replaceChildren(crumbs.firstElementChild, el('span', '/'), people, el('span', '/'), el('span', name));
  document.title = `${name} · ${document.title.split(' · ').slice(1).join(' · ') || 'Keeper'}`;
}
// Fechas de la pestaña Actividad en la zona horaria del cliente (igual que el resto de pantallas del coordinador).
let tenantZone = 'UTC';
const zoneToday = () => { const p = new Intl.DateTimeFormat('en', { timeZone: tenantZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date()); const g = t => p.find(x => x.type === t).value; return `${g('year')}-${g('month')}-${g('day')}`; };
const shiftDay = (day, days) => { const d = new Date(`${day}T00:00:00Z`); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10); };
const withQuery = (path, values) => { const url = new URL(path, location.origin); Object.entries(values).forEach(([k, v]) => { if (v !== null && v !== undefined) url.searchParams.set(k, v); }); return url.pathname + url.search; };

// Una ficha de persona pertenece a un cliente: al cambiar de empresa se vuelve a la lista de Personas de la nueva
// (recargar daría «Persona no encontrada»). El resto de pantallas se recargan donde están.
function leaveOtherClient() {
  if (/\/miembro\.php$/.test(location.pathname)) location.assign('/usuarios.php'); else location.reload();
}

async function personPage() {
  const params = new URLSearchParams(location.search);
  const ctx = await personContext();
  if (params.get('nueva') === '1') { personCreate(ctx); return; }
  const id = params.get('id');
  if (!isUuid(id)) { personHeader(ctx, null, 'Persona'); empty($('page-content'), 'Elige una persona', 'Abre la ficha desde Personas.'); return; }
  let u;
  try { u = await api('GET', `/users/${id}`); }
  catch (e) {
    if (e.status !== 404) throw e;
    personHeader(ctx, null, 'Persona no encontrada'); document.querySelector('.page-head p').textContent = '';
    empty($('page-content'), 'Persona no encontrada', 'No existe en este cliente o está fuera de tu alcance. Vuelve a Personas y búscala allí.'); return;
  }
  const requested = params.get('tab') || location.hash.slice(1);
  const key = PERSON_ALIASES[requested] || requested;
  const tab = PERSON_TABS.some(([k]) => k === key) ? key : (ctx.has('reportes.ver') ? 'indicadores' : 'datos');
  personProfile(ctx, u, { tab });
}

function personProfile(ctx, u, { tab = 'datos', created = null, draft = null } = {}) {
  const content = $('page-content'); content.replaceChildren(); personHeader(ctx, u);
  // Cabecera compacta: la hora de actualización queda solo para lectores de pantalla (cada pestaña consulta lo suyo).
  $('page-status')?.classList.add('sr-only');
  // Un solo período para toda la ficha: lo comparten Indicadores y Por día (coordinator.js lo lee y lo actualiza).
  const period = { value: null, changed: from => { for (const k of ['indicadores', 'dia']) if (k !== from && views[k]) views[k].drawn = false; } };
  if (created) {
    const n = el('div', undefined, 'notice'); n.setAttribute('role', created.pending.length ? 'alert' : 'status');
    if (created.pending.length) {
      const what = created.pending.map(([k, msg]) => `${k === 'plan' ? 'el plan' : 'el acceso'} no se guardó (${msg})`).join(' y ');
      n.append(el('p', `«${u.display_name}» quedó creada, pero ${what}. Lo que elegiste sigue abajo: revísalo y pulsa ${created.pending.map(([k]) => k === 'plan' ? '«Guardar plan»' : '«Guardar acceso»').join(' y ')} para reintentar.`));
    } else n.append(el('p', `«${u.display_name}» quedó creada con ${created.extras || 'el acceso y el plan por defecto'}.`));
    const next = el('div', undefined, 'actions no-margin');
    if (ctx.canAccounts && !u.panel_login_enabled) { const a = el('a', 'Crear cuenta del panel para esta persona', 'button'); a.href = ctx.accountsHref(u, true); next.append(a); }
    if (ctx.canIntake) { const a = el('a', 'Registrar su equipo', 'link-button'); a.href = '/alta.php'; next.append(a); }
    const more = el('a', 'Crear otra persona', 'link-button'); more.href = '/miembro.php?nueva=1'; next.append(more);
    n.append(el('p', u.panel_login_enabled ? '' : 'Todavía no puede iniciar sesión en el panel: necesita una cuenta.', 'help'), next); content.append(n);
  }
  const tabs = el('div', undefined, 'tabs person-tabs'); tabs.setAttribute('role', 'tablist'); tabs.setAttribute('aria-label', 'Ficha de la persona'); content.append(tabs);
  const views = {};
  for (const [key, label] of PERSON_TABS) {
    const b = el('button', label); b.type = 'button'; b.id = `person-tab-${key}`; b.dataset.key = key; b.setAttribute('role', 'tab'); b.setAttribute('aria-controls', `person-panel-${key}`);
    const p = el('div'); p.id = `person-panel-${key}`; p.setAttribute('role', 'tabpanel'); p.setAttribute('aria-labelledby', b.id); p.tabIndex = 0; p.hidden = true;
    tabs.append(b); content.append(p); views[key] = { button: b, panel: p, drawn: false, dirty: () => false, label };
    b.addEventListener('click', () => go(key));
  }
  let current = null;
  const draw = key => {
    const v = views[key]; v.panel.replaceChildren(); v.dirty = () => false; v.drawn = true;
    if (key === 'datos') {
      const saved = value => { u = value; personHeader(ctx, u); };
      const dataDirty = dataPanel(v.panel, ctx, () => u, saved);
      const accessDirty = accessPanel(v.panel, ctx, () => u, saved, draft);
      v.dirty = () => dataDirty() || accessDirty();
    } else if (key === 'politicas') {
      // Pestaña «Reglas»: lo que le aplica hoy y los botones para bloquear o permitir (policy-rules.js).
      rulesTab(v.panel, { type: 'user', id: u.id, name: u.display_name }).catch(e => { const p = el('p', errorMessage(e), 'error-text'); p.setAttribute('role', 'alert'); v.panel.append(p); });
    } else if (key === 'equipo') {
      // Sus equipos y, debajo, la ubicación del equipo (antes se dibujaba fuera de las pestañas).
      const list = el('div'), where = el('div'); v.panel.append(list, where);
      activityPanel(list, u, key, ctx.canIntake, period);
      mountLocation(where, { type: 'user', id: u.id }).catch(() => { /* la ubicación es opcional */ });
    } else activityPanel(v.panel, u, key, ctx.canIntake, period);
    draft = null;
  };
  const go = async (key, { force = false } = {}) => {
    if (key === current) return;
    const leaving = current && views[current];
    if (!force && leaving?.dirty() && !await confirmBox({ title: 'Cambios sin guardar', message: `Hay cambios sin guardar en «${leaving.label}». Si cambias de pestaña se descartan. ¿Cambiar de pestaña?`, okText: 'Descartar y cambiar', cancelText: 'Seguir editando' })) { leaving.button.focus(); return; }
    if (key === current) return;
    if (leaving?.dirty()) leaving.drawn = false; // descartados: al volver se dibuja con lo guardado
    current = key;
    for (const [k, v] of Object.entries(views)) { const on = k === key; v.button.setAttribute('aria-selected', String(on)); v.button.tabIndex = on ? 0 : -1; v.panel.hidden = !on; }
    if (!views[key].drawn) draw(key);
    history.replaceState(null, '', `/miembro.php?id=${encodeURIComponent(u.id)}&tab=${key}`);
  };
  tabs.addEventListener('keydown', e => {
    const list = [...tabs.children]; const i = list.indexOf(document.activeElement); let next;
    if (e.key === 'ArrowRight') next = (i + 1) % list.length; if (e.key === 'ArrowLeft') next = (i + list.length - 1) % list.length; if (e.key === 'Home') next = 0; if (e.key === 'End') next = list.length - 1;
    if (next !== undefined) { e.preventDefault(); list[next].click(); if (current === list[next].dataset.key) list[next].focus(); }
  });
  window.addEventListener('beforeunload', e => { if (Object.values(views).some(v => v.drawn && v.dirty())) { e.preventDefault(); e.returnValue = ''; } });
  const action = $('page-action');
  if (ctx.canEdit) {
    action.textContent = 'Editar persona'; action.hidden = false;
    action.onclick = () => { go('datos'); views.datos.panel.querySelector('input')?.focus(); };
  }
  go(PERSON_ALIASES[tab] || tab, { force: true });
}

// Pestaña Datos: datos básicos y ubicación laboral, un solo «Guardar datos» (PATCH /users/{id}).
async function personPassword(parent, ctx, user) {
  if (!ctx.canAccounts) return;
  const accounts = await api('GET', '/panel-accounts'); const account = accounts.data.find(a => a.user_id === user.id);
  const box = surface('Contraseña del panel / Portal', parent);
  if (!account) { const a = el('a', 'Crear cuenta', 'button'); a.href = ctx.accountsHref(user, true); box.append(a); return; }
  const form = el('form'); const password = labeled(form, 'Nueva contraseña', el('input')); password.type = 'password'; password.autocomplete = 'new-password'; password.minLength = 12; password.maxLength = 128; password.required = true;
  const save = el('button', 'Cambiar contraseña'); save.type = 'submit'; form.append(save); box.append(form);
  form.onsubmit = async e => { e.preventDefault(); if (!form.reportValidity()) return; save.disabled = true; try { const r = await withReauth(() => api('POST', `/panel-accounts/${account.id}/reset-password`, { body: { password: password.value } }), 'Confirma tu contraseña para cambiar la de esta cuenta.'); if (r !== canceled) { password.value = ''; announce('Contraseña cambiada. La persona deberá cambiarla al entrar.'); } } catch (e) { fail(e); } finally { save.disabled = false; } };
}
function dataPanel(panel, ctx, getUser, onSaved) {
  const u = getUser();
  const s = surface('Datos de la persona', panel);
  if (!ctx.canEdit) {
    s.append(el('p', u.managed_by ? `Los datos laborales los gestiona ${u.managed_by}: cámbialos allá y llegarán solos. El acceso y el plan sí se editan aquí.`
      : 'Tu cuenta puede ver estos datos, pero no editarlos (se necesita el permiso para editar personas).', 'notice'));
    const site = ctx.org.find(o => o.id === u.site_id);
    const dl = el('dl', undefined, 'details');
    [['Nombre', u.display_name], ['Cédula', u.document || '—'], ['Correo', u.email || '—'], ['Empresa interna', ctx.unitName(u.company_id) || 'Sin empresa interna (todo el cliente)'],
      ['Sede', site ? `${site.name} · ${placeOf(site)}` : '—'], ['Área', ctx.unitName(u.area_id) || '—'], ['Cargo', ctx.unitName(u.position_id) || '—'],
      ['Jefe', ctx.users.find(x => x.id === u.reports_to_user_id)?.display_name || (u.reports_to_user_id ? 'Fuera de tu alcance' : 'Nadie')],
      ['Horario', ctx.schedules.find(x => x.id === u.schedule_id)?.name || (u.schedule_id ? 'No disponible' : 'Sin horario')],
      ['Festivos', ctx.calendars.find(c => c.id === u.holiday_calendar_id)?.name || 'Automático (país de su sede)'], ['Estado', u.status === 'active' ? 'Activa' : 'Inactiva (retirada)']]
      .forEach(([k, v]) => { const r = el('div'); r.append(el('dt', k), el('dd', v)); dl.append(r); });
    s.append(dl);
    return () => false;
  }
  const form = el('form', undefined, 'person-form'); form.noValidate = true; s.append(form);
  const basic = el('fieldset', undefined, 'perm-group'); basic.append(el('legend', 'Datos básicos')); form.append(basic);
  const id = identityFields(basic, ctx, u);
  const work = el('fieldset', undefined, 'perm-group'); work.append(el('legend', 'Ubicación laboral')); form.append(work);
  const labor = laborFields(work, ctx, u);
  const status = el('select'); ['contratado', 'retirado', 'licencia', 'vacaciones', 'incapacidad'].forEach(v => status.append(new Option(v[0].toUpperCase() + v.slice(1), v))); status.value = u.employment_status || (u.status === 'inactive' ? 'retirado' : 'contratado'); labeled(work, 'Estado laboral', status);
  const domains = { display_name: 'personas', email: 'personas', document: 'personas', employment_status: 'personas', status: 'personas', company_id: 'empresas', firm_id: 'firmas', site_id: 'sedes', area_id: 'areas', position_id: 'cargos', schedule_id: 'horarios', reports_to_user_id: 'jerarquia' };
  const owned = new Map((u.source_owners || []).map(o => [o.domain, o]));
  const fields = { display_name: id.name, email: id.email, document: id.doc, reports_to_user_id: id.boss, employment_status: status, ...labor.fields };
  for (const [key, field] of Object.entries(fields)) { const source = owned.get(domains[key]); if (source) { field.disabled = true; field.parentElement.append(el('small', `Gestionado por ${source.name}`, 'help')); } }
  const refreshSources = [...new Map((u.source_owners || []).filter(o => Object.values(domains).includes(o.domain)).map(o => [o.source_id, o])).values()];
  for (const source of refreshSources.filter(() => ctx.isSuper || ctx.me?.permissions?.some(p => p.code === 'usuarios.editar' && p.scopes.includes('tenant')))) { const b = el('button', `Actualizar desde ${source.name}`); b.type = 'button'; s.append(b); b.onclick = async () => { b.disabled = true; try { const r = await api('POST', `/users/${u.id}/refresh-source`, { body: { source_id: source.source_id } }); if (r.status === 'applied') { const saved = await api('GET', `/users/${u.id}`); onSaved(saved); panel.replaceChildren(); dataPanel(panel, ctx, getUser, onSaved); } else await noticeBox({ title: 'Actualización desde origen', message: r.status === 'simulated' ? 'La fuente está en simulación: no se aplicaron cambios.' : 'La actualización no se aplicó. Revisa la sincronización en Integraciones.' }); } catch (e) { fail(e); } finally { b.disabled = false; } }; }
  personPassword(s, ctx, u).catch(fail);
  const foot = blockFooter(form, 'Guardar datos');
  let baseline = formValues(form);
  form.addEventListener('submit', async ev => {
    ev.preventDefault();
    const cur = getUser(); const basicData = id.read();
    if (!basicData.display_name) { foot.fail('Escribe el nombre.'); id.name.focus(); return; }
    const missing = labor.missing();
    if (missing.length) { foot.fail(`Falta ${missing.join(', ')}: elígela${ctx.canUnits ? ' o créala con «+ Nueva …»' : ''}.`); return; }
    if (status.value === 'retirado' && cur.status === 'active' && !await confirmBox({ title: 'Retirar persona', message: `¿Marcar a ${cur.display_name} como inactiva? Sus equipos quedan revocados y dejan de reportar.`, okText: 'Retirar y guardar', danger: true })) return;
    const payload = { ...basicData, ...labor.read() };
    payload.employment_status = status.value;
    if (cur.status === 'inactive' && status.value !== 'retirado') payload.status = 'active';
    for (const key of Object.keys(payload)) if (owned.has(domains[key])) delete payload[key];
    foot.busy(true);
    try {
      const saved = await api('PATCH', `/users/${cur.id}`, { body: payload, ifMatch: cur.version });
      onSaved(saved); baseline = formValues(form); foot.ok(`Datos guardados a las ${clock()}.`);
    } catch (e) { foot.fail(`Los datos no se guardaron: ${personError(e)}`); }
    finally { foot.save.disabled = false; }
  });
  return () => formValues(form) !== baseline;
}

// Pestaña Acceso y plan: cuenta del panel (estado y enlace), acceso (1 rol + 1 alcance) y plan por persona.
function accessPanel(panel, ctx, getUser, onSaved, draft) {
  const u = getUser(); const n = names(ctx.org);
  const summaryOf = x => x.access ? scopeSummary(x.access.role_name, x.access.scope, n) : 'Sin acceso al panel';
  const s = surface('Cuenta y acceso al panel', panel);
  const account = el('div', undefined, 'account-line'); s.append(account);
  const drawAccount = async () => {
    const x = getUser(); account.replaceChildren();
    const p = el('p');
    if (!x.panel_login_enabled) {
      p.append(badge('Sin cuenta', 'warn'), ' ', x.status === 'active' ? 'Todavía no puede iniciar sesión: no tiene cuenta del panel.' : 'La persona está inactiva: no puede iniciar sesión.');
      account.append(p);
      if (ctx.canAccounts && x.status === 'active') { const a = el('a', 'Crear cuenta del panel para esta persona', 'button'); a.href = ctx.accountsHref(x, true); account.append(a); }
      else if (!ctx.canAccounts) account.append(el('p', 'Las cuentas del panel las crea quien administra Cuentas.', 'help'));
      return;
    }
    p.append(badge('Cuenta habilitada', 'good')); account.append(p);
    if (ctx.canAccounts) {
      const list = await optional(api('GET', '/panel-accounts', ctx.isSuper ? { tenant: PLATFORM_TENANT } : {}));
      const acc = list?.data?.find(a => a.user_id === x.id);
      if (acc) p.append(' ', `${acc.email} · ${!acc.active ? 'Cuenta desactivada' : acc.must_change_password ? 'Primer ingreso pendiente (contraseña temporal)' : 'Primer ingreso completado'}`);
      const a = el('a', 'Gestionar en Cuentas', 'link-button'); a.href = ctx.accountsHref(x, false); account.append(a);
    }
  };
  drawAccount().catch(() => {});
  const now = el('p', undefined, 'access-now'); s.append(now);
  const drawNow = () => { now.replaceChildren(el('strong', 'Acceso actual: '), summaryOf(getUser())); };
  drawNow();
  s.append(el('p', 'El rol define qué puede hacer y el alcance qué datos ve. No crean la cuenta: sin cuenta del panel no puede iniciar sesión.', 'help'));
  let accessDirty = () => false;
  if (ctx.canAssign) {
    const form = el('form', undefined, 'person-form'); form.noValidate = true; s.append(form);
    const ed = accessEditor(form, { roles: ctx.roles, org: ctx.org, current: draft?.access || u.access, newRole: ctx.canRoles ? {} : null });
    const foot = blockFooter(form, 'Guardar acceso');
    const saved = () => { const x = getUser(); return x.access ? { role_id: x.access.role_id, scope: x.access.scope } : null; };
    accessDirty = () => { const w = ed.read(); return !!w && !sameAccess(w, saved()); };
    form.addEventListener('submit', async ev => {
      ev.preventDefault();
      const p = ed.problem(); if (p) { foot.fail(p); return; }
      const wanted = ed.read();
      if (sameAccess(wanted, saved())) { foot.ok('El acceso no cambió.'); return; }
      foot.busy(true);
      try { const x = await api('PUT', `/users/${getUser().id}/access`, { body: wanted, ifMatch: getUser().version }); onSaved(x); drawNow(); foot.ok(`Acceso guardado a las ${clock()}: ${summaryOf(x)}.`); }
      catch (e) { foot.fail(`El acceso no se guardó: ${personError(e)}`); }
      finally { foot.save.disabled = false; }
    });
  } else s.append(el('p', 'Tu cuenta no puede cambiar accesos: se necesita el permiso para gestionar roles y accesos.', 'notice'));

  const ps = surface('Plan por persona', panel);
  let planDirty = () => false;
  if (!ctx.avail) {
    ps.append(el('p', 'Tu cuenta no puede ver ni asignar planes (se necesita el permiso para asignar planes).', 'notice'));
    return () => accessDirty();
  }
  const eff = el('p', undefined, 'plan-now'); ps.append(eff);
  const drawPlan = () => { const e = ctx.effectivePlan(getUser()); eff.replaceChildren(el('strong', 'Plan vigente: '), e.name, ' ', badge(e.origin, e.origin === 'Propio' ? 'info' : '')); };
  drawPlan();
  const form = el('form', undefined, 'person-form'); form.noValidate = true; ps.append(form);
  const sel = el('select'); sel.append(new Option(ctx.defaultLabel, ''));
  ctx.avail.data.forEach(x => sel.append(new Option(x.name, x.id)));
  if (u.plan_id && !ctx.avail.data.some(p => p.id === u.plan_id)) sel.append(new Option(`${ctx.planName(u.plan_id) || 'Plan'} (inactivo: usa el por defecto)`, u.plan_id));
  sel.value = draft && 'plan' in draft ? (draft.plan || '') : (u.plan_id || '');
  labeled(form, 'Plan', sel, 'Define qué funciones de persona recibe. Sin plan propio usa el del cliente; nunca recibe lo que el cliente no compró.');
  const receives = el('p', '', 'help'); receives.setAttribute('aria-live', 'polite'); form.append(receives);
  const sync = () => { receives.textContent = ctx.receives(sel.value); }; sel.addEventListener('change', sync); sync();
  form.append(el('p', 'El plan no concede permisos para administrar el panel.', 'help'));
  const foot = blockFooter(form, 'Guardar plan');
  planDirty = () => (sel.value || null) !== (getUser().plan_id || null);
  form.addEventListener('submit', async ev => {
    ev.preventDefault();
    if (!planDirty()) { foot.ok('El plan no cambió.'); return; }
    foot.busy(true);
    try { const x = await api('PUT', `/users/${getUser().id}/plan`, { body: { plan_id: sel.value || null }, ifMatch: getUser().version }); onSaved(x); drawPlan(); foot.ok(`Plan guardado a las ${clock()}.`); }
    catch (e) { foot.fail(`El plan no se guardó: ${personError(e)}`); }
    finally { foot.save.disabled = false; }
  });
  return () => accessDirty() || planDirty();
}

function activityPanel(panel, u, subtab, canIntake, period = null) {
  const get = path => api('GET', path);
  coordinator({ page: 'member', tenant, timezone: tenantZone, get, allPages: path => allPages(path), today: zoneToday, shiftDay, query: withQuery, permissions: new Map(), root: panel, user: u, subtab, canIntake, period })
    .catch(e => { const p = el('p', errorMessage(e), 'error-text'); p.setAttribute('role', 'alert'); panel.append(p); });
}

// Alta por bloques: 1) datos básicos, 2) ubicación laboral (con «+ Nueva …» si falta el catálogo), 3) acceso y plan
// (opcional, con el valor por defecto a la vista). Crear guarda la persona y luego, por separado, plan y acceso: si uno
// falla, se dice qué quedó guardado y se sigue en la ficha de la persona para reintentarlo.
function personCreate(ctx) {
  personHeader(ctx, null, 'Crear persona');
  const content = $('page-content'); content.replaceChildren();
  if (!ctx.canCreate) { empty(content, 'Sin permiso', 'Tu cuenta no puede crear personas (se necesita el permiso para crear personas).'); return; }
  if (ctx.owner) { content.append(el('p', `Las personas las gestiona ${ctx.owner}: las altas se hacen allá y llegan solas.`, 'notice')); return; }
  const steps = [['basicos', 'Datos básicos'], ['ubicacion', 'Ubicación laboral'], ['acceso', 'Acceso y plan (opcional)']];
  const ol = el('ol', undefined, 'person-steps'); ol.setAttribute('aria-label', 'Pasos para crear la persona'); content.append(ol);
  const items = steps.map(([, t], i) => { const li = el('li'); li.append(el('span', String(i + 1), 'step-number'), ` ${t}`); ol.append(li); return li; });
  const form = el('form', undefined, 'person-form'); form.noValidate = true; content.append(form);
  const sections = steps.map(([key, title]) => { const s = surface(title, form); s.dataset.step = key; return s; });
  // 1) Datos básicos
  const extras1 = el('details', undefined, 'more-options'); extras1.append(el('summary', 'Opciones adicionales: jefe y monitoreo'));
  const id = identityFields(sections[0], ctx, null, extras1); sections[0].append(extras1);
  // 2) Ubicación laboral
  sections[1].append(el('p', 'Sede, área y cargo son obligatorios. Si falta alguno, puedes crearlo aquí mismo sin perder lo que ya escribiste.', 'help'));
  const extras2 = el('details', undefined, 'more-options'); extras2.append(el('summary', 'Opciones adicionales: festivos'));
  const labor = laborFields(sections[1], ctx, null, extras2); if (labor.holidays) sections[1].append(extras2);
  // 3) Acceso y plan
  const a = sections[2];
  a.append(el('p', 'Puedes dejarlo como está y cambiarlo después en su ficha.', 'help'));
  const defaultAccess = ctx.defaultRole || !ctx.canAssign ? 'Colaborador · Solo lo propio' : 'Sin acceso al panel (no hay un rol Colaborador activo)';
  const accessNow = el('p'); accessNow.append(el('strong', 'Acceso por defecto: '), defaultAccess); a.append(accessNow);
  a.append(el('p', 'Una regla por cargo puede proponer otro rol. El acceso no crea la cuenta: la cuenta del panel se crea después, como paso aparte.', 'help'));
  let accessEd = null, custom = null;
  if (ctx.canAssign) {
    custom = el('input'); custom.type = 'checkbox';
    const l = el('label', undefined, 'check'); l.append(custom, ' Darle otro acceso ahora'); a.append(l);
    const holder = el('div'); a.append(holder); accessEd = accessEditor(holder, { roles: ctx.roles, org: ctx.org, current: null, newRole: ctx.canRoles ? {} : null });
    const sync = () => { holder.hidden = !custom.checked; }; custom.addEventListener('change', sync); sync();
  } else a.append(el('p', 'Tu cuenta no puede asignar accesos: quedará con el acceso por defecto.', 'help'));
  let planSel = null;
  if (ctx.avail) {
    planSel = el('select'); planSel.append(new Option(ctx.defaultLabel, '')); ctx.avail.data.forEach(x => planSel.append(new Option(x.name, x.id)));
    labeled(a, 'Plan', planSel, 'Por defecto usa el plan del cliente. El plan no concede permisos para administrar el panel.');
    const rec = el('p', '', 'help'); rec.setAttribute('aria-live', 'polite'); a.append(rec);
    const sync = () => { rec.textContent = ctx.receives(planSel.value); }; planSel.addEventListener('change', sync); sync();
  } else a.append(el('p', 'Plan: el por defecto del cliente.', 'help'));
  const error = el('p', '', 'error-text'); error.setAttribute('role', 'alert'); error.hidden = true; form.append(error);
  const bar = el('div', undefined, 'dialog-footer step-actions'); form.append(bar);
  const cancel = el('a', 'Cancelar', 'button'); cancel.href = '/usuarios.php';
  const back = el('button', 'Anterior'); back.type = 'button';
  const next = el('button', 'Siguiente', 'primary'); next.type = 'button';
  const submit = el('button', 'Crear persona', 'primary'); submit.type = 'submit';
  bar.append(cancel, back, next, submit);
  let step = 0;
  const show = i => {
    step = i; error.hidden = true;
    sections.forEach((s, k) => { s.hidden = k !== i; });
    items.forEach((li, k) => { li.classList.toggle('done', k < i); if (k === i) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current'); });
    back.hidden = i === 0; next.hidden = i === steps.length - 1; submit.hidden = i !== steps.length - 1;
    sections[i].querySelector('input, select')?.focus();
  };
  const problem = i => {
    if (i >= 0 && !id.name.value.trim()) return [0, 'Escribe el nombre.'];
    if (i >= 1) { const m = labor.missing(); if (m.length) return [1, `Falta ${m.join(', ')}: elígela${ctx.canUnits ? ' o créala con «+ Nueva …»' : ' (pídela a quien administra Organización)'}.`]; }
    if (i >= 2 && custom?.checked && accessEd.read() && !accessEd.valid()) return [2, accessEd.problem()];
    if (i >= 2 && custom?.checked && !accessEd.read()) return [2, 'Elige el rol o desmarca «Darle otro acceso ahora».'];
    return null;
  };
  const fault = ([i, text]) => { if (i !== step) show(i); error.textContent = text; error.hidden = false; };
  next.addEventListener('click', () => { const p = problem(step); if (p) { fault(p); return; } show(step + 1); });
  back.addEventListener('click', () => show(step - 1));
  let baseline = formValues(form);
  window.addEventListener('beforeunload', e => { if (baseline !== null && formValues(form) !== baseline) { e.preventDefault(); e.returnValue = ''; } });
  form.addEventListener('submit', async ev => {
    ev.preventDefault();
    if (step !== steps.length - 1) { next.click(); return; }
    const p = problem(2); if (p) { fault(p); return; }
    submit.disabled = true; error.hidden = true;
    const payload = { ...id.read(), ...labor.read() };
    let u;
    try { u = await api('POST', '/users', { body: payload }); }
    catch (e) {
      const d = e.problem?.detail;
      fault([['document_in_use', 'invalid_document'].includes(d) ? 0 : d === 'hierarchy_cycle' ? 0 : step, `La persona no se creó: ${personError(e)}`]);
      submit.disabled = false; return;
    }
    // Desde aquí la persona existe: plan y acceso se guardan aparte y cada fallo se informa sin repetir el alta.
    baseline = null; ctx.users.push(u);
    const pending = []; const saved = []; const draft = {};
    if (planSel?.value) {
      try { u = await api('PUT', `/users/${u.id}/plan`, { body: { plan_id: planSel.value }, ifMatch: u.version }); saved.push(`plan ${ctx.planName(planSel.value)}`); }
      catch (e) { pending.push(['plan', personError(e)]); draft.plan = planSel.value; }
    }
    const wanted = custom?.checked ? accessEd.read() : null;
    if (wanted && !sameAccess(wanted, u.access ? { role_id: u.access.role_id, scope: u.access.scope } : null)) {
      try { u = await api('PUT', `/users/${u.id}/access`, { body: wanted, ifMatch: u.version }); saved.push(`acceso ${scopeSummary(u.access?.role_name, u.access?.scope, names(ctx.org))}`); }
      catch (e) { pending.push(['acceso', personError(e)]); draft.access = wanted; }
    }
    history.replaceState(null, '', `/miembro.php?id=${encodeURIComponent(u.id)}&tab=acceso`);
    personProfile(ctx, u, { tab: 'acceso', created: { pending, extras: saved.join(' y ') }, draft: pending.length ? draft : null });
    done();
  });
  show(0);
}

// ---- Horarios ---------------------------------------------------------------------------------------------------
const WEEKDAYS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];
const timeInput = (value = '') => { const i = el('input'); i.type = 'time'; i.step = 60; i.value = value || ''; return i; };
function scheduleSummary(s) {
  const own = new Map((s.day_hours || []).map(d => [d.weekday, d]));
  const general = s.days.filter(d => !own.has(d)).map(d => WEEKDAYS[d - 1].slice(0, 3)).join(', ');
  const parts = [];
  if (general) parts.push(`${general}: ${s.start_local}–${s.end_local}`);
  for (const d of s.day_hours || []) parts.push(`${WEEKDAYS[d.weekday - 1].slice(0, 3)}: ${d.start_local}–${d.end_local}`);
  return parts.join(' · ') || 'Sin días laborables';
}
// Revisión UX M9 / CAL-3: la semana que resulta del horario general y de los días con horas propias, día por día.
// Igual que el servidor (ActivityCalendar): una salida menor o igual que la entrada termina al día siguiente y el tiempo
// esperado del día va de la entrada a la salida (el almuerzo queda dentro). Un día con horas propias usa su almuerzo.
const minutesOf = t => { const [h, m] = String(t || '0:0').split(':').map(Number); return (h || 0) * 60 + (m || 0); };
const hoursText = min => { const h = Math.floor(min / 60), m = min % 60; return m ? `${h} h ${m} min` : `${h} h`; };
function scheduleWeek(s) {
  const own = new Map((s.day_hours || []).map(d => [d.weekday, d]));
  return WEEKDAYS.map((label, i) => {
    const weekday = i + 1;
    if (!(s.days || []).includes(weekday)) return { weekday, label, works: false };
    const d = own.get(weekday); const start = d?.start_local || s.start_local, end = d?.end_local || s.end_local;
    const lunch = d ? (d.lunch_start_local ? [d.lunch_start_local, d.lunch_end_local] : null) : (s.lunch_start_local ? [s.lunch_start_local, s.lunch_end_local] : null);
    let span = minutesOf(end) - minutesOf(start); const overnight = !!start && !!end && span <= 0; if (overnight) span += 1440;
    return { weekday, label, works: true, own: !!d, start, end, overnight, lunch, minutes: start && end ? span : 0 };
  });
}
const weekTotal = week => week.reduce((t, d) => t + (d.works ? d.minutes : 0), 0);
const dayText = d => !d.works ? 'No laborable' : `${d.start}–${d.end}${d.overnight ? ' (sale al día siguiente)' : ''}`;
const lunchText = d => !d.works ? '—' : d.lunch ? `${d.lunch[0]}–${d.lunch[1]}` : 'Sin almuerzo';
// Lista compacta para la tabla de horarios: «Lun 08:00–17:00 · almuerzo 12:00–13:00 · 9 h».
function weekList(s) {
  const week = scheduleWeek(s);
  const d = el('details', undefined, 'week-details'); d.append(el('summary', `Ver semana · ${hoursText(weekTotal(week))}`));
  const ul = el('ul', undefined, 'week-list');
  week.forEach(x => ul.append(el('li', x.works ? `${x.label.slice(0, 3)} ${dayText(x)} · ${x.lunch ? `almuerzo ${lunchText(x)}` : 'sin almuerzo'} · ${hoursText(x.minutes)}${x.own ? ' · horas propias' : ''}` : `${x.label.slice(0, 3)} no laborable`, x.works ? '' : 'muted')));
  d.append(ul); return d;
}
// Tabla de la semana (editor de horarios): se vuelve a pintar con cada cambio del formulario.
function weekTable(parent, s) {
  const week = scheduleWeek(s);
  // Tabla fija de 7 días: sin buscador, orden ni paginación de tablekit.
  const t = el('table', undefined, 'week-table'); t.dataset.kit = 'done'; t.append(el('caption', 'Semana efectiva'));
  const head = el('thead'); const hr = el('tr'); ['Día', 'Jornada', 'Almuerzo', 'Tiempo esperado'].forEach(h => { const th = el('th', h); th.scope = 'col'; hr.append(th); }); head.append(hr);
  const body = el('tbody');
  for (const d of week) {
    const tr = el('tr'); if (!d.works) tr.className = 'off';
    const th = el('th', d.label); th.scope = 'row'; if (d.own) th.append(' ', badge('Horas propias', 'info'));
    tr.append(th, el('td', dayText(d)), el('td', lunchText(d)), el('td', d.works ? hoursText(d.minutes) : '—')); body.append(tr);
  }
  const foot = el('tfoot'); const fr = el('tr'); const ft = el('th', 'Total semanal'); ft.scope = 'row'; const n = week.filter(d => d.works).length;
  const fd = el('td', `${hoursText(weekTotal(week))} en ${n === 1 ? '1 día laborable' : `${n} días laborables`}`); fd.colSpan = 3; fr.append(ft, fd); foot.append(fr);
  t.append(head, body, foot); parent.replaceChildren(t);
  if (week.some(d => d.overnight)) parent.append(el('p', 'Turno nocturno: una salida igual o anterior a la entrada termina al día siguiente.', 'help'));
}
// Editor único de horarios (fase 4, F6): lo usan Horarios y el «+ Nuevo horario» de la ficha y del alta de personas,
// sin un segundo formulario. onSaved recibe el horario que devolvió la API; cancelar solo cierra el diálogo.
function openScheduleEditor(x, { onSaved, note = null } = {}) {
  const { dialog, body, ok, show } = dialogShell(x ? `Editar ${x.name}` : 'Crear horario');
  dialog.classList.add('wide-dialog');
  if (note) body.append(el('p', note, 'help'));
  const name = labeled(body, 'Nombre', el('input')); name.maxLength = 120; name.value = x?.name || '';
  // La zona es la de la jornada, no la del navegador: por defecto la del cliente (o Bogotá si no se conoce).
  const zone = tenantZone && tenantZone !== 'UTC' ? tenantZone : 'America/Bogota';
  const tz = labeled(body, 'Zona horaria', el('input'), x ? 'Ejemplo: America/Bogota' : `Ejemplo: America/Bogota. Sugerida: la zona del cliente (${zone}).`); tz.maxLength = 64; tz.value = x?.timezone || zone;
  const grid = el('div', undefined, 'form-grid'); body.append(grid);
  const start = labeled(grid, 'Entrada', timeInput(x?.start_local || '08:00')); const end = labeled(grid, 'Salida', timeInput(x?.end_local || '17:00'));
  const lunchStart = labeled(grid, 'Inicio de almuerzo (opcional)', timeInput(x?.lunch_start_local)); const lunchEnd = labeled(grid, 'Fin de almuerzo (opcional)', timeInput(x?.lunch_end_local));
  body.append(el('h3', 'Días laborables'));
  body.append(el('p', 'Marca los días que se trabaja. Si un día tiene horas distintas, actívalo en "Horas propias".', 'help'));
  const own = new Map((x?.day_hours || []).map(d => [d.weekday, d]));
  const rows = WEEKDAYS.map((label, i) => {
    const weekday = i + 1; const row = el('div', undefined, 'day-row'); body.append(row);
    const works = el('input'); works.type = 'checkbox'; works.checked = x ? x.days.includes(weekday) : weekday <= 5;
    const wl = el('label', undefined, 'check'); wl.append(works, ` ${label}`); row.append(wl);
    const special = el('input'); special.type = 'checkbox'; special.checked = own.has(weekday);
    const sl = el('label', undefined, 'check'); sl.append(special, ' Horas propias'); row.append(sl);
    const d = own.get(weekday);
    const box = el('div', undefined, 'day-hours'); row.append(box);
    const ds = timeInput(d?.start_local || start.value), de = timeInput(d?.end_local || end.value), dls = timeInput(d?.lunch_start_local), dle = timeInput(d?.lunch_end_local);
    [['Entrada', ds], ['Salida', de], ['Almuerzo desde', dls], ['hasta', dle]].forEach(([t, inp]) => { const l = el('label', t); l.append(inp); box.append(l); });
    const sync = () => { special.disabled = !works.checked; box.hidden = !(works.checked && special.checked); };
    works.addEventListener('change', sync); special.addEventListener('change', sync); sync();
    return { weekday, label, works, special, ds, de, dls, dle };
  });
  // La semana que quedaría con lo escrito, antes de guardar (revisión UX CAL-3).
  const preview = el('div', undefined, 'week-preview'); preview.setAttribute('aria-live', 'polite'); body.append(el('h3', 'Así queda la semana'), preview);
  const draft = () => ({ days: rows.filter(r => r.works.checked).map(r => r.weekday), start_local: start.value, end_local: end.value, lunch_start_local: lunchStart.value || null, lunch_end_local: lunchEnd.value || null,
    day_hours: rows.filter(r => r.works.checked && r.special.checked).map(r => ({ weekday: r.weekday, start_local: r.ds.value, end_local: r.de.value, lunch_start_local: r.dls.value || null, lunch_end_local: r.dle.value || null })) });
  const redraw = () => weekTable(preview, draft());
  body.addEventListener('input', redraw); body.addEventListener('change', redraw); redraw();
  dialog.querySelector('form').addEventListener('submit', async ev => {
    ev.preventDefault();
    const days = rows.filter(r => r.works.checked).map(r => r.weekday);
    if (!name.value.trim()) { show('Escribe el nombre del horario.', name); return; }
    if (!start.value || !end.value) { show('Escribe la hora de entrada y de salida.', start.value ? end : start); return; }
    if (!!lunchStart.value !== !!lunchEnd.value || (lunchStart.value && lunchStart.value >= lunchEnd.value)) { show('El almuerzo necesita inicio y fin, y el inicio debe ser antes del fin.', lunchStart.value ? lunchEnd : lunchStart); return; }
    const dayHours = [];
    for (const r of rows.filter(r => r.works.checked && r.special.checked)) {
      if (!r.ds.value || !r.de.value) { show(`${r.label}: escribe entrada y salida.`, r.ds.value ? r.de : r.ds); return; }
      if (!!r.dls.value !== !!r.dle.value || (r.dls.value && r.dls.value >= r.dle.value)) { show(`${r.label}: el almuerzo necesita inicio y fin, en orden.`, r.dls); return; }
      dayHours.push({ weekday: r.weekday, start_local: r.ds.value, end_local: r.de.value, lunch_start_local: r.dls.value || null, lunch_end_local: r.dle.value || null });
    }
    ok.disabled = true;
    const payload = { name: name.value.trim(), timezone: tz.value.trim(), days, start_local: start.value, end_local: end.value,
      lunch_start_local: lunchStart.value || null, lunch_end_local: lunchEnd.value || null, day_hours: dayHours };
    try {
      const saved = x ? await api('PUT', `/schedules/${x.id}`, { body: payload, ifMatch: x.version }) : await api('POST', '/schedules', { body: payload });
      dialog.close(); onSaved?.(saved);
    } catch (e) {
      const d = e.problem?.detail;
      show(d === 'invalid_day_hours' ? 'Las horas propias solo pueden ir en días laborables.' : d === 'invalid_lunch' ? 'Revisa el almuerzo: inicio y fin, en orden.' : e.status === 412 ? 'Alguien más lo cambió: recarga la página.' : e.status === 422 ? 'Revisa la zona horaria (ejemplo: America/Bogota) y las horas.' : e);
      ok.disabled = false;
    }
  });
  ok.textContent = x ? 'Guardar horario' : 'Crear horario';
  dialog.showModal(); name.focus();
}
async function schedulesPage() {
  const [list0, users] = await Promise.all([allPages('/schedules'), optional(allPages('/users'))]);
  let settings = await api('GET', '/schedules/settings'); const access = await loadAccess();
  let list = list0;
  const people = id => (users || []).filter(u => u.schedule_id === id && u.status === 'active').length;
  const render = () => {
    $('page-content').replaceChildren();
    const config = surface('Margen de puntualidad y horario predeterminado');
    const form = el('form', undefined, 'toolbar'); config.append(form);
    const margin = labeled(form, 'Margen de puntualidad (minutos)', el('input')); margin.type = 'number'; margin.min = 0; margin.max = 180; margin.required = true; margin.value = settings.punctuality_margin_minutes;
    const schedule = labeled(form, 'Horario predeterminado de empresa', el('select')); schedule.append(new Option('Sin predeterminado', '')); list.filter(s => !s.placeholder).forEach(s => schedule.append(new Option(s.name, s.id))); schedule.value = settings.default_schedule_id || '';
    config.append(el('p', 'Las personas sin horario propio usan este horario. Cambiar estos ajustes recalcula los últimos 30 días; los días anteriores conservan su margen de puntualidad.', 'help'));
    const save = el('button', 'Guardar ajustes', 'primary'); save.type = 'submit'; form.append(save);
    const editable = access?.platform || access?.permissions?.some(p => p.code === 'horarios.editar' && p.scopes.includes('tenant')); save.hidden = !editable; margin.disabled = schedule.disabled = !editable;
    form.onsubmit = async e => { e.preventDefault(); if (!form.reportValidity()) return; save.disabled = true; try { settings = await api('PUT', '/schedules/settings', { body: { punctuality_margin_minutes: Number(margin.value), default_schedule_id: schedule.value || null } }); announce('Ajustes guardados. Últimos 30 días en cola para recalcular.'); } catch (e) { fail(e); } finally { save.disabled = false; } };
    const s = surface('Horarios de la empresa');
    s.append(el('p', 'La jornada de cada persona: con ella se calcula la puntualidad, el tiempo esperado y qué actividad es laboral, almuerzo o fuera de horario. Un día puede tener horas propias (por ejemplo, sábado medio día).', 'help'));
    if (!list.length) { empty(s, 'Aún no hay horarios', 'Crea el primero con "Crear horario".'); return; }
    table(s, 'Horarios', [['Horario', x => x.name], ['Días y horas', scheduleSummary],
      ['Almuerzo', x => x.lunch_start_local ? `${x.lunch_start_local}–${x.lunch_end_local}` : 'Sin almuerzo'], ['Semana', weekList], ['Zona horaria', x => x.timezone],
      ['Personas', x => users ? String(people(x.id)) : '—'],
      ['Acciones', x => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => editor(x)); return b; }]], list);
  };
  const editor = x => openScheduleEditor(x, {
    note: x && users && people(x.id) ? (people(x.id) === 1 ? 'Lo usa 1 persona activa: el cambio se le aplica.' : `Lo usan ${people(x.id)} personas activas: el cambio se aplica a todas.`) : null,
    onSaved: saved => { list = x ? list.map(y => y.id === x.id ? saved : y) : [...list, saved]; render(); announce(x ? `Horario «${saved.name}» guardado.` : `Horario «${saved.name}» creado.`); } });
  const action = $('page-action'); action.textContent = 'Crear horario'; action.hidden = false; action.addEventListener('click', () => editor(null));
  render();
}

// ---- Fuentes de datos -------------------------------------------------------------------------------------------
const DOMAIN_LABELS = { empresas: 'Empresas internas', firmas: 'Firmas', sedes: 'Sedes', areas: 'Áreas', cargos: 'Cargos', horarios: 'Horarios', festivos: 'Festivos', personas: 'Personas',
  jerarquia: 'Jerarquía (a quién reporta)', ausencias: 'Ausencias de RR. HH.', entradas: 'Entradas por puerta' };
const RUN_STATUS = { applied: ['Aplicada', 'good'], simulated: ['Simulación', 'info'], blocked: ['Bloqueada: requiere aprobación', 'warn'], failed: ['Falló', 'bad'], running: ['En curso', ''] };
const BLOCK_REASONS = { too_many_deactivations: 'Iba a retirar a más personas de las permitidas de una sola vez.', list_too_small: 'La fuente devolvió muy pocas personas (o ninguna): parece una lista incompleta.', too_many_creations: 'Iba a crear a más personas de las permitidas de una sola vez (p. ej. la primera carga): revisa las altas y apruébala.', too_many_org_changes: 'Iba a cambiar la empresa, firma, sede, área, cargo u horario de demasiadas personas (o a dejarlas «Sin …»).', domains_changed: 'La fuente acaba de recibir dominios nuevos: su primera vuelta real espera aprobación.' };
const RUN_ERRORS = { door_events_failed: 'No se pudieron guardar las entradas por puerta; el resto de la vuelta no se afectó.', door_events_invalid_envelope: 'La fuente respondió las entradas por puerta en un formato inválido.', door_events_cursor_changed: 'Otra vuelta estaba leyendo las entradas por puerta; se reintenta en la siguiente.', source_unreachable: 'No se pudo conectar con la fuente.', invalid_envelope: 'La fuente respondió con un formato que no es keeper.roster.v1.', incomplete_list: 'La fuente no marcó la lista como completa.',
  inconsistent_pages: 'Las páginas de la lista no eran de la misma fecha.', insecure_url: 'La URL no es https.', source_invalid_json: 'La fuente no devolvió JSON válido.', too_many_pages: 'La lista tenía demasiadas páginas.' };
const PENDING = {
  matched_name: ['Ya existe algo con el mismo nombre en Keeper. ¿Es lo mismo?', 'Sí, es lo mismo (vincular)', 'No, crear aparte'],
  similar_name: ['La fuente trae un nombre parecido a uno de Keeper. ¿Es lo mismo?', 'Sí, es lo mismo (vincular)', 'No, crear aparte'],
  orphan: ['Esta persona está en Keeper pero la fuente no la trae.', 'Retirarla', 'Dejarla como persona local'],
  document_change: ['La fuente cambió la cédula de esta persona.', 'Aceptar la nueva cédula', 'Mantener la actual'],
  deactivate_in_use: ['La fuente la desactivó, pero todavía tiene personas asignadas. Muévelas primero.', 'Desactivar (sin personas)', 'Entendido, dejar activa'],
};
const SYNC_REASONS = {
  unknown_door: 'Puerta sin registrar en Keeper: regístrala con ese nombre exacto.', unknown_person: 'La persona de esta entrada no está vinculada a la fuente.',
  feature_puertas_disabled: 'La empresa no tiene activa la función Entradas por puerta.', invalid_door_ref: 'El paso no trae el nombre de la puerta.', invalid_time: 'La hora del paso no es válida.', time_out_of_range: 'La hora del paso está en el futuro.',
  unknown_reference: 'Falta confirmar una unidad, un horario o una persona relacionada. Revisa los pendientes y vuelve a sincronizar.',
  invalid_reference: 'La fuente envió una referencia que no corresponde al tipo esperado.', missing_site: 'La persona no tiene sede en la fuente.',
  invalid_item: 'La fuente envió datos incompletos o inválidos.', duplicate_value: 'Hay un dato repetido que impide guardar este registro.',
  document_ambiguous: 'La cédula coincide con más de una persona en Keeper.', document_in_use: 'La cédula ya pertenece a otra persona vinculada.',
  email_in_use: 'El correo ya pertenece a otra persona activa.', hierarchy_cycle: 'La relación de jefes forma un círculo.',
  matched_document: 'Persona vinculada por su cédula.', absent_from_source: 'La fuente ya no incluye a esta persona.',
  orphan_retired: 'Persona retirada tras confirmación.', inactive_in_source: 'La persona está retirada en la fuente.',
  email_released: 'Se liberó el correo de una persona retirada.',
};
const runCounts = r => {
  const parts = [];
  for (const [domain, c] of Object.entries(r.counts || {})) {
    const bits = [['create', 'nuevas'], ['update', 'cambios'], ['link', 'vinculadas'], ['deactivate', 'retiros'], ['pending', 'pendientes'], ['error', 'errores']].filter(([k]) => c[k]).map(([k, t]) => `${c[k]} ${t}`);
    if (bits.length) parts.push(`${DOMAIN_LABELS[domain] || domain}: ${bits.join(', ')}`);
  }
  return parts.join(' · ') || 'Sin cambios';
};
async function sourcesPage() {
  // Crear, editar, eliminar, sincronizar, aprobar y elegir dueños es solo de la plataforma (la API responde 403 a los clientes):
  // a una cuenta de cliente se le muestra la lista en solo lectura y se le dice quién lo hace.
  const manage = !!readSession()?.is_platform_admin;
  const READ_ONLY_NOTE = 'Solo AZC Keeper configura y sincroniza fuentes de datos.';
  let [sources, domains, runs, pending] = await Promise.all([api('GET', '/data-sources'), api('GET', '/data-domains'), api('GET', '/sync-runs'), optional(api('GET', '/sync-items/pending'))]);
  const name = id => sources.data.find(s => s.id === id)?.name || 'Fuente';
  const reload = async () => {
    [sources, domains, runs, pending] = await Promise.all([api('GET', '/data-sources'), api('GET', '/data-domains'), api('GET', '/sync-runs'), optional(api('GET', '/sync-items/pending'))]);
    render(); done();
  };
  // Mientras dura la operación: botón con indicador y su grupo bloqueado, para ver que avanza y no repetirla.
  const busy = async (button, text, work) => {
    const label = button.textContent; const group = [...(button.parentElement?.querySelectorAll('button') || [button])];
    group.forEach(b => { b.disabled = true; }); button.textContent = text; button.setAttribute('aria-busy', 'true');
    try { return await work(); } finally { group.forEach(b => { b.disabled = false; }); button.textContent = label; button.removeAttribute('aria-busy'); }
  };
  const runNow = (s, simulate, button) => busy(button, simulate ? 'Simulando…' : 'Sincronizando…', async () => {
    $('page-status').textContent = simulate ? 'Simulando… puede tardar un minuto.' : 'Sincronizando… puede tardar un minuto.';
    try { const r = await api('POST', `/data-sources/${s.id}/runs`, { body: { kind: 'full', simulate } }); await reload(); showRun(r); } catch (e) { fail(e); }
  });
  const showRun = async r => {
    const { dialog, body, ok, cancel } = dialogShell(`Vuelta del ${when(r.started_at)}`);
    dialog.classList.add('wide-dialog'); cancel.hidden = true; ok.textContent = 'Cerrar'; ok.type = 'button'; ok.addEventListener('click', () => dialog.close());
    const [label, tone] = RUN_STATUS[r.status] || [r.status, ''];
    body.append(badge(label, tone), el('p', runCounts(r)));
    if (r.status === 'blocked') body.append(el('p', BLOCK_REASONS[r.blocked_reason] || r.blocked_reason, 'error-text'));
    if (r.status === 'failed' || r.error_code) body.append(el('p', RUN_ERRORS[r.error_code] || r.error_code, 'error-text'));
    if (r.simulate) body.append(el('p', 'Es una simulación: muestra lo que haría, sin cambiar nada.', 'help'));
    try {
      const items = (await api('GET', `/sync-runs/${r.id}/items`)).data;
      const t = el('div'); body.append(t);
      const action = { create: 'Nueva', update: 'Cambio', link: 'Vinculada', deactivate: 'Retiro / baja', error: 'Error', pending: 'Pendiente' };
      table(t, 'Detalle', [['Qué', i => action[i.action] || i.action], ['Dominio', i => DOMAIN_LABELS[i.domain] || i.domain], ['Nombre', i => i.label || i.external_id || '—'],
        ['Detalle', i => PENDING[i.reason]?.[0] || SYNC_REASONS[i.reason] || (i.reason ? 'Cambio recibido de la fuente.' : i.fields ? 'Se actualizaron los datos.' : '')]], items, { filters: [['Qué', i => action[i.action] || i.action], ['Dominio', i => DOMAIN_LABELS[i.domain] || i.domain]], stateKey: null });
    } catch (e) { const p = el('p', errorMessage(e), 'error-text'); p.setAttribute('role', 'alert'); body.append(p); }
    if (r.status === 'blocked' && manage) {
      const b = el('button', 'Aplicar igualmente (vuelve a leer la fuente)', 'danger'); b.type = 'button';
      b.addEventListener('click', async () => {
        if (!await confirmBox({ title: 'Aplicar sin frenos', message: 'Se aplicarán los retiros sin frenos. ¿Seguro?', details: ['La fuente se vuelve a leer y se aplican todos sus cambios, aunque superen los límites de seguridad.'], okText: 'Aplicar igualmente', danger: true })) return;
        ok.disabled = true;
        await busy(b, 'Aplicando… puede tardar unos segundos', async () => {
          try { const nr = await api('POST', `/sync-runs/${r.id}/approve`); dialog.close(); await reload(); showRun(nr); } catch (e) { fail(e); }
        });
        ok.disabled = false;
      });
      body.append(b);
    }
    dialog.showModal();
  };
  const editor = s => {
    const { dialog, body, ok, show } = dialogShell(s ? `Editar ${s.name}` : 'Conectar una fuente');
    body.append(el('p', 'Una fuente es otro sistema (por ejemplo AZC One) que entrega la nómina en el formato keeper.roster.v1. Arranca en simulación: no cambia nada hasta que la pases a real.'));
    const nm = labeled(body, 'Nombre', el('input')); nm.maxLength = 120; nm.value = s?.name || 'AZC One';
    const url = labeled(body, 'URL base (https)', el('input'), 'Ejemplo: https://one.azclegal.com/api/keeper/v1'); url.type = 'url'; url.maxLength = 2048; url.value = s?.base_url || '';
    const company = labeled(body, 'Empresa en la fuente (filtro)', el('input'), 'El identificador que la fuente usa para esta empresa, p. ej. grupo-azc.'); company.maxLength = 120; company.value = s?.company || '';
    const token = labeled(body, s?.has_token ? 'Token (déjalo vacío para conservar el actual)' : 'Token de acceso', el('input')); token.type = 'password'; token.autocomplete = 'off'; token.maxLength = 4096;
    const grid = el('div', undefined, 'form-grid'); body.append(grid);
    const every = labeled(grid, 'Revisar cambios cada (minutos)', el('input')); every.type = 'number'; every.min = 5; every.max = 1440; every.value = s?.interval_minutes ?? 10;
    const fullAt = labeled(grid, 'Revisión completa diaria a las', timeInput(s?.full_reconcile_local || '02:00'));
    let maxD, maxP, minL;
    if (s) {
      body.append(el('h3', 'Frenos de seguridad'));
      const g2 = el('div', undefined, 'form-grid'); body.append(g2);
      maxD = labeled(g2, 'Retiros máximos por vuelta', el('input')); maxD.type = 'number'; maxD.min = 0; maxD.value = s.max_deactivations;
      maxP = labeled(g2, '…o este % de las personas', el('input')); maxP.type = 'number'; maxP.min = 1; maxP.max = 100; maxP.value = s.max_deactivation_percent;
      minL = labeled(g2, 'Bloquear si la lista trae menos de este %', el('input')); minL.type = 'number'; minL.min = 0; minL.max = 100; minL.value = s.min_list_percent;
    }
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (!url.value.startsWith('https://')) { show('La URL debe empezar por https://'); return; }
      ok.disabled = true;
      const payload = { name: nm.value.trim(), base_url: url.value.trim(), company: company.value.trim() || null, interval_minutes: Number(every.value), full_reconcile_local: fullAt.value || '02:00' };
      if (token.value) payload.token = token.value;
      if (s) Object.assign(payload, { max_deactivations: Number(maxD.value), max_deactivation_percent: Number(maxP.value), min_list_percent: Number(minL.value) });
      try {
        if (s) await api('PATCH', `/data-sources/${s.id}`, { body: payload, ifMatch: s.version }); else await api('POST', '/data-sources', { body: payload });
        dialog.close(); await reload();
      } catch (e) { show(e.problem?.detail === 'https_required' ? 'La URL debe ser https.' : e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  const deleteSource = async (s, button) => {
    if (!await confirmBox({ title: 'Eliminar fuente', message: `Se eliminará la fuente «${s.name}», sus vínculos y su historial de vueltas. No se borrarán personas, unidades, horarios, festivos ni otros datos de Keeper. ¿Continuar?`, okText: 'Eliminar', danger: true })) return;
    await busy(button, 'Eliminando…', async () => {
      try { await api('DELETE', `/data-sources/${s.id}`); }
      catch (e) { fail(e.problem?.detail === 'source_in_use' ? new Error('No se puede eliminar la fuente: tiene dominios asignados, está en modo real o registra una vuelta exitosa. Actualiza la lista para revisar su estado.') : e); return; }
      try { await reload(); $('page-status').textContent = `Se eliminó la fuente «${s.name}».`; }
      catch (e) { fail(new Error('La fuente se eliminó, pero no se pudo actualizar la lista. Recarga la página.')); }
    });
  };
  const setMode = async (s, mode, button) => {
    if (mode === 'live' && !await confirmBox({ title: 'Activar sincronización real', message: `Desde ahora ${s.name} cambiará datos reales en Keeper (crear, actualizar y retirar personas según la fuente). ¿Continuar?`, okText: 'Activar' })) return;
    await busy(button, 'Cambiando…', async () => {
      try { await api('PATCH', `/data-sources/${s.id}`, { body: { mode }, ifMatch: s.version }); await reload(); }
      catch (e) { fail(e.problem?.detail === 'simulation_required' ? new Error('Primero corre y revisa una simulación completa.') : e); }
    });
  };
  const render = () => {
    $('page-content').replaceChildren();
    // Pendientes primero: es lo que requiere a alguien.
    if (pending?.data?.length) {
      const p = surface(`Pendientes de aprobación (${pending.data.length})`);
      p.append(el('p', manage ? 'La sincronización no adivina: estas decisiones las toma una persona.' : `La sincronización no adivina: estas decisiones las toma una persona. ${READ_ONLY_NOTE}`, 'help'));
      if (pending.data.length === 500) p.append(el('p', 'Se muestran hasta 500 pendientes. Al resolverlos, aparecerán los siguientes.', 'help'));
      const matches = pending.data.filter(i => i.reason === 'matched_name' && ['org_unit', 'schedule'].includes(i.entity_type));
      if (manage && matches.length) {
        const bulk = el('button', `Vincular todas las de mismo nombre (${matches.length})`); bulk.type = 'button';
        bulk.addEventListener('click', async () => {
          if (!await confirmBox({ title: 'Vincular nombres iguales', message: `Se vincularán ${matches.length} unidades y horarios con el mismo nombre. ¿Confirmas que son los mismos?`, details: ['La fuente pasará a mantener sus datos. Las personas pendientes se procesarán en la próxima sincronización.'], okText: `Vincular ${matches.length}` })) return;
          const bulkLabel = bulk.textContent; bulk.disabled = true; bulk.textContent = 'Vinculando…'; bulk.setAttribute('aria-busy', 'true');
          let result;
          try {
            result = await api('POST', '/sync-items/resolve-matched', { body: { ids: matches.map(i => i.id) } });
          } catch (e) {
            const message = e.status >= 500 || !e.status ? 'No se pudo confirmar el resultado. Actualiza los pendientes antes de intentarlo de nuevo.' : 'No se vinculó ningún elemento del lote. Actualiza los pendientes y revisa las coincidencias.';
            fail(new Error(message)); bulk.disabled = false; bulk.textContent = bulkLabel; bulk.removeAttribute('aria-busy'); return;
          }
          bulk.textContent = bulkLabel; bulk.removeAttribute('aria-busy');
          try { await reload(); $('page-status').textContent = `Se vincularon ${result.resolved} unidades y horarios.`; }
          catch (e) { fail(new Error(`Se vincularon ${result.resolved} unidades y horarios, pero no se pudo actualizar la lista. Recarga la página.`)); }
        });
        p.append(bulk);
      }
      p.append(el('p', 'Después de vincular o elegir «No, crear aparte», sincroniza la fuente para procesar las personas pendientes.', 'help'));
      table(p, 'Pendientes', [['Qué pasa', i => (PENDING[i.reason] || ['Requiere una decisión.'])[0]], ['Dominio', i => DOMAIN_LABELS[i.domain] || i.domain], ['Nombre en la fuente', i => i.reason === 'orphan' ? '—' : i.label || '—'], ['Nombre en Keeper', i => i.local_name || (i.reason === 'orphan' ? i.label : null) || '—'],
        ...(!manage ? [] : [['Decisión', i => {
          const box = el('div', undefined, 'actions no-margin'); const [, yes, no] = PENDING[i.reason] || ['', 'Aprobar', 'Rechazar'];
          for (const [text, approve] of [[yes, true], [no, false]]) {
            const b = el('button', text, approve ? 'link-button' : 'link-button'); b.type = 'button';
            b.addEventListener('click', async () => {
              if (approve && i.reason === 'orphan' && !await confirmBox({ title: 'Retirar persona', message: `¿Retirar a ${i.label}? Sus equipos dejan de reportar.`, okText: 'Retirar', danger: true })) return;
              await busy(b, 'Procesando…', async () => {
                try { await api('POST', `/sync-items/${i.id}/resolve`, { body: { approve } }); await reload(); }
                catch (e) { fail(e.code === 'org_unit_in_use' ? new Error('Todavía tiene personas o áreas activas: muévelas primero.') : e.problem?.detail === 'sync_match_conflict' ? new Error('Los datos de esta coincidencia cambiaron. Actualiza los pendientes y revisa la vinculación.') : e); }
              });
            });
            box.append(b);
          }
          return box;
        }]])], pending.data);
    }
    const s = surface('Fuentes conectadas');
    if (!manage) s.append(el('p', READ_ONLY_NOTE, 'notice'));
    if (!sources.data.length) empty(s, 'Sin fuentes', manage ? 'Keeper es el dueño de todos los datos de esta empresa (se cargan a mano o por CSV). Conecta una fuente como AZC One para que los mantenga al día.'
      : 'Keeper es el dueño de todos los datos de esta empresa (se cargan a mano o por CSV). Para conectar una fuente como AZC One, pídeselo a AZC Keeper.');
    else table(s, 'Fuentes', [['Fuente', x => { const d = el('div'); d.append(el('strong', x.name), el('small', `${x.base_url || ''}${x.company ? ' · ' + x.company : ''}`)); return d; }],
      ['Modo', x => badge(x.mode === 'live' ? 'Real' : 'Simulación', x.mode === 'live' ? 'good' : 'info')],
      ['Manda en', x => x.domains.map(d => DOMAIN_LABELS[d]).join(', ') || 'Nada aún'],
      ['Última vuelta exitosa', x => when(x.last_success_at)],
      ...(!manage ? [] : [['Acciones', x => {
        const box = el('div', undefined, 'actions no-margin');
        const add = (t, fn) => { const b = el('button', t, 'link-button'); b.type = 'button'; b.addEventListener('click', () => fn(b)); box.append(b); };
        add('Simular ahora', b => runNow(x, true, b));
        if (x.mode === 'live') add('Sincronizar ahora', b => runNow(x, false, b));
        add(x.mode === 'live' ? 'Volver a simulación' : 'Pasar a real', b => setMode(x, x.mode === 'live' ? 'simulate' : 'live', b));
        add('Editar', () => editor(x));
        if (!x.domains.length && x.mode === 'simulate' && x.last_success_at === null) add('Eliminar', b => deleteSource(x, b));
        return box;
      }]])], sources.data);
    const d = surface('¿Quién manda en cada dato?');
    d.append(el('p', 'Cada tipo de dato tiene un solo dueño. Lo que manda una fuente no se edita en Keeper; lo que manda Keeper se edita aquí o por CSV.', 'help'));
    if (!manage) {
      const dl = el('dl', undefined, 'facts');
      domains.data.forEach(row => { const box = el('div'); box.append(el('dt', DOMAIN_LABELS[row.domain] || row.domain), el('dd', row.source_id ? name(row.source_id) : 'Keeper (se edita aquí)')); dl.append(box); });
      d.append(dl);
    }
    const selects = !manage ? [] : domains.data.map(row => {
      const sel = el('select'); sel.append(new Option('Keeper (se edita aquí)', ''));
      sources.data.forEach(x => sel.append(new Option(x.name, x.id))); sel.value = row.source_id || '';
      labeled(d, DOMAIN_LABELS[row.domain] || row.domain, sel); return [row, sel];
    });
    if (manage) {
      const save = el('button', 'Guardar dueños', 'primary'); save.type = 'button'; d.append(save);
      save.addEventListener('click', async () => {
        const changed = selects.filter(([row, sel]) => (row.source_id || '') !== sel.value);
        if (!changed.length) return;
        const toKeeper = changed.filter(([, sel]) => !sel.value).map(([row]) => DOMAIN_LABELS[row.domain]);
        if (!await confirmBox({ title: 'Cambiar quién manda en los datos', message: toKeeper.length ? `${toKeeper.join(', ')} volverán a editarse en Keeper y la fuente dejará de actualizarlos. ¿Continuar?` : 'Esos datos pasarán a editarse solo en la fuente. ¿Continuar?', okText: 'Guardar cambios' })) return;
        try { await api('PUT', '/data-domains', { body: { domains: changed.map(([row, sel]) => ({ domain: row.domain, source_id: sel.value || null })) } }); await reload(); } catch (e) { fail(e); }
      });
    }
    const h = surface('Historial de sincronización');
    if (!runs.data.length) empty(h, 'Aún no hay vueltas', manage ? 'Corre una simulación para ver qué haría la fuente.' : 'Todavía no se ha sincronizado ninguna fuente.');
    else table(h, 'Vueltas', [['Cuándo', r => when(r.started_at)], ['Fuente', r => name(r.source_id)], ['Tipo', r => `${r.kind === 'full' ? 'Completa' : 'Cambios'}${r.trigger === 'manual' ? ' (manual)' : r.trigger === 'approval' ? ' (aprobada)' : ''}`],
      ['Resultado', r => { const [t, tone] = RUN_STATUS[r.status] || [r.status, '']; return badge(t, tone); }], ['Resumen', runCounts],
      ['Detalle', r => { const b = el('button', 'Ver', 'link-button'); b.type = 'button'; b.addEventListener('click', () => showRun(r)); return b; }]], runs.data);
  };
  const action = $('page-action'); action.textContent = 'Conectar fuente'; action.hidden = !manage; if (manage) action.addEventListener('click', () => editor(null));
  render();
}

// ---- Tablero del grupo (cuentas de grupo empresarial) -----------------------------------------------------------
async function groupPage() {
  const session = readSession();
  const companies = session?.group?.tenants || [];
  if (companies.length < 2) { empty($('page-content'), 'Sin grupo', 'Esta cuenta no es de un grupo empresarial.'); return; }
  $('tenant-name').textContent = session.group.name; $('tenant-name').nextElementSibling.textContent = 'Grupo empresarial';
  // Cada empresa se consulta con sus propios permisos: lo que la cuenta no puede ver ahi queda "sin acceso".
  const rows = await Promise.all(companies.map(async c => {
    const [users, devices, alerts] = await Promise.all([optional(allPages('/users', c.id)), optional(allPages(`/tenants/${c.id}/devices`, c.id)), optional(api('GET', '/reports/dual-job-alerts', { tenant: c.id }))]);
    return { ...c, people: users ? users.filter(u => u.status === 'active').length : null, devices: devices ? devices.filter(d => d.status === 'active').length : null,
      online: devices ? devices.filter(online).length : null, alerts: alerts?.data ? alerts.data.length : null };
  }));
  const sum = k => { const v = rows.map(r => r[k]).filter(x => x !== null); return v.length ? String(v.reduce((a, b) => a + b, 0)) : 'Sin acceso'; };
  kpis([['Empresas', String(rows.length)], ['Personas activas', sum('people')], ['Equipos', sum('devices'), `${sum('online')} en línea ahora`], ['Alertas de doble empleo', sum('alerts')]]);
  const s = surface('Por empresa');
  table(s, 'Empresas del grupo', [['Empresa', r => r.name], ['Personas', r => r.people ?? 'Sin acceso'], ['Equipos', r => r.devices ?? 'Sin acceso'], ['En línea', r => r.online ?? 'Sin acceso'],
    ['Alertas', r => r.alerts ?? 'Sin acceso'],
    ['', r => { const b = el('button', 'Abrir', 'link-button'); b.type = 'button'; b.addEventListener('click', () => { rememberClient(r.id); location.href = '/'; }); return b; }]], rows);
}

// ---- Puertas (entradas del sistema de acceso) -----------------------------------------------------------------------
// Modulo por capas (piloto, Koichi 2026-11-13; docs/architecture/v4-fichas-modulos.md §3): una pantalla con
// Indicadores (capa 3) · Por día (capa 2: hechos por persona) · Registro (capa 1: cada paso) · Configuración (puertas).
// La llegada y su origen salen de /reports/presence: esta pantalla no repite la regla de Presencia.
const PASS_KINDS = { in: 'Entrada', out: 'Salida' };
const PRESENCE_STATUS = { a_tiempo: ['A tiempo', 'good'], tarde: ['Tarde', 'bad'], temprano: ['Temprano', 'good'], sin_actividad: ['Sin actividad', 'warn'],
  actividad_sin_hora: ['Actividad sin hora', 'warn'], no_laborable: ['No laborable', ''] };
async function doorsPage() {
  const org = await allPages('/organization');
  let doors = (await api('GET', '/doors')).data, quarantine = await optional(api('GET', '/doors/quarantine'));
  const sites = org.filter(o => o.kind === 'site' && o.active).sort((a, b) => a.name.localeCompare(b.name, 'es'));
  const n = names(org);
  const content = $('page-content'); content.replaceChildren();
  const today = zoneToday();
  const day = el('input'); day.type = 'date'; day.value = today; day.max = today;
  const dayLabel = el('label', 'Día'); dayLabel.append(day);
  const bar = el('div', undefined, 'toolbar'); bar.append(dayLabel); content.append(bar);
  const time = v => v ? new Intl.DateTimeFormat('es-CO', { timeZone: tenantZone, timeStyle: 'short' }).format(new Date(v)) : '—';
  const person = (id, name) => { const a = el('a', name); a.href = `/miembro.php?id=${encodeURIComponent(id)}`; return a; };
  const action = $('page-action'); action.textContent = 'Registrar puerta';
  let panels = {}, current = null;
  // Hechos del dia (capa 2) y Presencia del mismo dia: se leen una vez por dia y los usan Indicadores y Por día.
  const byDay = new Map();
  const facts = d => {
    if (!byDay.has(d)) byDay.set(d, Promise.all([api('GET', `/doors/daily?date=${encodeURIComponent(d)}`), optional(api('GET', `/reports/presence?day=${encodeURIComponent(d)}`))])
      .catch(e => { byDay.delete(d); throw e; }));
    return byDay.get(d);
  };
  const failed = p => p.replaceChildren(el('p', 'No se pudieron leer las entradas de ese día. Intenta de nuevo.', 'error-text'));

  async function showIndicators(p) {
    const [daily] = await facts(day.value); const t = daily.totals;
    p.replaceChildren();
    kpis([['Personas que pasaron', String(t.people), 'Con al menos un paso asignado ese día'],
      ['Llegaron solo por puerta', String(t.door_only), 'Sin actividad en el computador ese día: su llegada sale de la puerta'],
      ['Pasos registrados', String(t.passes)],
      ['Pasos esperando asignación', String(t.waiting_passes), 'Puerta o persona desconocida: ver Configuración']], p);
    if (!t.people) empty(p, 'Sin pasos ese día', 'Los pasos llegan de One con la sincronización y solo aparecen los de tarjetas vinculadas a una persona.');
  }

  async function showDaily(p) {
    const [daily, presence] = await facts(day.value);
    p.replaceChildren();
    const s = surface(`Entradas del ${daily.date} por persona`, p);
    if (!daily.data.length) { empty(s, 'Sin pasos', 'No hay pasos asignados ese día.'); return; }
    const arrival = new Map((presence?.data || []).map(r => [r.user_id, r]));
    s.append(el('p', 'Primer y último paso por puerta, y la llegada que usó Presencia: si salió del computador, la hora de la puerta no cuenta aunque sea antes.', 'help'));
    table(s, 'Por persona', [
      ['Persona', x => person(x.user_id, x.display_name)],
      ['Primer paso', x => time(x.first_pass_at)], ['Último paso', x => time(x.last_pass_at)], ['Pasos', x => String(x.passes)],
      ['Puertas', x => x.doors.join(', ')],
      ['Llegada en Presencia', x => time(arrival.get(x.user_id)?.first_activity)],
      ['Origen de la llegada', x => { const src = arrival.get(x.user_id)?.arrival_source; return src ? badge(src === 'door' ? 'Puerta' : 'Computador', src === 'door' ? 'warn' : '') : '—'; }],
      ['Estado', x => { const st = PRESENCE_STATUS[arrival.get(x.user_id)?.status]; return st ? badge(st[0], st[1]) : '—'; }],
    ], daily.data, { search: x => [x.display_name, ...x.doors] });
  }

  async function showRecord(p) {
    p.replaceChildren();
    const door = el('select'); door.append(new Option('Todas', '')); doors.forEach(d => door.append(new Option(d.name, d.id)));
    const doorLabel = el('label', 'Puerta'); doorLabel.append(door);
    const tools = el('div', undefined, 'toolbar'); tools.append(doorLabel);
    const out = el('div'); p.append(tools, out);
    const load = async () => {
      try {
        const r = await api('GET', `/doors/passes?date=${encodeURIComponent(day.value)}${door.value ? `&door_id=${encodeURIComponent(door.value)}` : ''}`);
        out.replaceChildren();
        const s = surface(`Pasos del ${r.date}`, out);
        if (!r.data.length) { empty(s, 'Sin pasos', 'No hay pasos asignados ese día. Llegan de One con la sincronización y solo aparecen los de tarjetas vinculadas.'); return; }
        s.append(el('p', `${r.data.length} pasos de ${new Set(r.data.map(x => x.user_id)).size} personas.${r.truncated ? ' Se muestran solo los más recientes.' : ''} Llegan de One con la sincronización, no al instante.`, 'help'));
        table(s, 'Pasos', [['Hora', x => new Intl.DateTimeFormat('es-CO', { timeZone: tenantZone, timeStyle: 'medium' }).format(new Date(x.occurred_at))],
          ['Persona', x => person(x.user_id, x.display_name)], ['Puerta', x => x.door_name], ['Sede', x => x.site_name], ['Tipo', x => PASS_KINDS[x.direction] || 'Paso']], r.data,
          { search: x => [x.display_name, x.door_name, x.site_name] });
      } catch { failed(out); }
    };
    door.addEventListener('change', load);
    await load();
  }

  const reloadDoors = async () => { doors = (await api('GET', '/doors')).data; quarantine = await optional(api('GET', '/doors/quarantine')); showConfig(panels.config); done(); };
  const editor = (d, presetRef) => {
    const { dialog, body, ok, show } = dialogShell(d ? `Editar ${d.name}` : 'Registrar puerta');
    body.append(el('p', 'La referencia es el identificador de la puerta en el sistema de acceso (en uhppoted, su OID, por ejemplo 0.3.1).'));
    const nm = labeled(body, 'Nombre', el('input')); nm.maxLength = 120; nm.value = d?.name || '';
    const ref = labeled(body, 'Referencia en el sistema de acceso', el('input')); ref.maxLength = 160; ref.value = d?.source_ref || presetRef || ''; ref.disabled = !!d;
    const site = el('select'); sites.forEach(s => site.append(new Option(s.name, s.id))); site.value = d?.site_id || site.value; labeled(body, 'Sede', site);
    const counts = el('input'); counts.type = 'checkbox'; counts.checked = d ? d.counts_for_presence : true;
    const cl = el('label', undefined, 'check'); cl.append(counts, ' Es una entrada al edificio (cuenta para la presencia)'); body.append(cl);
    body.append(el('p', 'Desmárcalo para puertas internas (salas, archivo): su paso no marca llegada ni salida.', 'help'));
    let active = null;
    if (d) { active = el('input'); active.type = 'checkbox'; active.checked = d.active; const al = el('label', undefined, 'check'); al.append(active, ' Activa'); body.append(al); }
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (!nm.value.trim() || !ref.value.trim() || !site.value) { show('Escribe nombre, referencia y sede.'); return; }
      ok.disabled = true;
      try {
        if (d) await api('PATCH', `/doors/${d.id}`, { body: { name: nm.value.trim(), site_id: site.value, counts_for_presence: counts.checked, active: active.checked } });
        else await api('POST', '/doors', { body: { name: nm.value.trim(), source_ref: ref.value.trim(), site_id: site.value, counts_for_presence: counts.checked } });
        dialog.close(); await reloadDoors();
      } catch (e) { show(e.problem?.detail === 'door_exists' ? 'Esa referencia ya está registrada.' : e.problem?.detail === 'door_has_history' ? 'La puerta ya tiene entradas: no se puede cambiar de sede (crea otra).' : e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  function showConfig(p) {
    p.replaceChildren();
    if (quarantine && (quarantine.unknown_doors.length || quarantine.unknown_people.length)) {
      const q = surface('Entradas esperando', p);
      q.append(el('p', 'Llegaron del sistema de acceso pero aún no se pueden asignar. Se guardan 30 días y se asignan solas cuando registras la puerta o cuando la persona existe en Keeper.', 'help'));
      if (quarantine.unknown_doors.length) table(q, 'Puertas sin registrar', [['Referencia', x => x.door_ref], ['Entradas', x => String(x.events)], ['Última', x => when(x.last_at)],
        ['', x => { const b = el('button', 'Registrar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => editor(null, x.door_ref)); return b; }]], quarantine.unknown_doors);
      if (quarantine.unknown_people.length) table(q, 'Cédulas que no están en Keeper', [['Cédula', x => x.document_hint], ['Entradas', x => String(x.events)], ['Última', x => when(x.last_at)]], quarantine.unknown_people);
    }
    const s = surface('Puertas registradas', p);
    s.append(el('p', 'El sistema de acceso envía cada paso de tarjeta con la cédula de la persona. Solo las entradas al edificio cuentan para la presencia.', 'help'));
    if (!doors.length) { empty(s, 'Aún no hay puertas', 'Registra las puertas de acceso, o espera a que lleguen entradas y regístralas desde "Entradas esperando".'); return; }
    table(s, 'Puertas', [['Puerta', d => d.name], ['Referencia', d => d.source_ref], ['Sede', d => n.get(d.site_id) || '—'],
      ['Presencia', d => badge(d.counts_for_presence ? 'Entrada al edificio' : 'Interna', d.counts_for_presence ? 'good' : '')],
      ['Estado', d => badge(d.active ? 'Activa' : 'Inactiva', d.active ? 'good' : '')],
      ['', d => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => editor(d)); return b; }]], doors);
  }

  const SHOW = { indicadores: showIndicators, dia: showDaily, registro: showRecord, config: showConfig };
  const show = async key => {
    current = key;
    // El día no aplica a Configuración; la acción principal (registrar puerta) solo se ofrece allí.
    bar.hidden = key === 'config'; action.hidden = key !== 'config';
    const p = panels[key]; if (!p) return;
    try { await SHOW[key](p); } catch { failed(p); }
  };
  action.addEventListener('click', () => editor(null));
  day.addEventListener('change', () => { if (current) show(current); });
  const initial = new URLSearchParams(location.search).get('tab');
  ({ panels } = tabSet(content, { id: 'doors', label: 'Entradas por puerta', initial,
    tabs: [['indicadores', 'Indicadores', null], ['dia', 'Por día', null], ['registro', 'Registro', null], ['config', 'Configuración', null]],
    onChange: key => { if (Object.keys(panels).length) show(key); else current = key; } }));
  await show(current);
}

// ---- Perfil de la cuenta (menú de la cuenta → Perfil; Koichi 2026-11-13) -----------------------------------------
// Quién es la cuenta con la que se entró y cambio de contraseña voluntario (el mismo POST /auth/password del primer ingreso).
async function profilePage() {
  const me = await api('GET', '/me');
  const content = $('page-content'); content.replaceChildren();
  const who = surface('Tu cuenta');
  const facts = el('dl', undefined, 'details');
  for (const [name, value] of [['Nombre', me.display_name || 'Sin nombre registrado'], ['Correo', me.email],
    ['Rol', me.platform ? 'Administración de la plataforma' : me.role?.name || 'Sin rol asignado'],
    ['Cliente', me.tenant?.branding?.display_name || me.tenant?.name || '—']]) {
    const row = el('div'); row.append(el('dt', name), el('dd', value)); facts.append(row);
  }
  who.append(facts);
  if (me.user_id) { const a = el('a', 'Ver tu ficha de persona'); a.href = `/miembro.php?id=${encodeURIComponent(me.user_id)}`; who.append(a); }

  const pass = surface('Cambiar contraseña');
  const form = el('form'); form.noValidate = true; form.className = 'profile-password';
  const field = (text, auto) => { const i = el('input'); i.type = 'password'; i.autocomplete = auto; i.required = true; return labeled(form, text, i); };
  const now = field('Contraseña actual', 'current-password');
  const next = field('Contraseña nueva (mínimo 12 caracteres)', 'new-password');
  const again = field('Repite la contraseña nueva', 'new-password');
  const error = el('p', undefined, 'error-text'); error.hidden = true; error.setAttribute('role', 'alert');
  const ok = el('p', undefined, 'help'); ok.setAttribute('role', 'status');
  const save = el('button', 'Cambiar contraseña', 'primary'); save.type = 'submit';
  form.append(error, save, ok); pass.append(form);
  const show = text => { error.textContent = text; error.hidden = !text; };
  form.addEventListener('submit', async ev => {
    ev.preventDefault(); show(''); ok.textContent = '';
    if (!now.value) { show('Escribe tu contraseña actual.'); now.focus(); return; }
    if (next.value.length < 12) { show('La contraseña nueva debe tener al menos 12 caracteres.'); next.focus(); return; }
    if (next.value !== again.value) { show('Las contraseñas nuevas no coinciden.'); again.focus(); return; }
    save.disabled = true;
    try {
      saveSession(await api('POST', '/auth/password', { body: { current_password: now.value, new_password: next.value } }));
      form.reset(); ok.textContent = 'Contraseña cambiada. Las demás sesiones de esta cuenta se cerraron.';
    } catch (e) {
      show(e.code === 'weak_password' ? 'La contraseña nueva debe ser distinta de la actual y de tu correo.' : e.code === 'invalid_credentials' ? 'La contraseña actual no es correcta.' : errorMessage(e));
    } finally { save.disabled = false; }
  });
  done();
}

// ---- Ausencias de RR. HH. -------------------------------------------------------------------------------------------
const ABSENCE_KINDS = { vacaciones: 'Vacaciones', licencia_remunerada: 'Licencia remunerada', licencia_no_remunerada: 'Licencia no remunerada', incapacidad: 'Incapacidad', permiso: 'Permiso', calamidad: 'Calamidad', otro: 'Otro' };
async function absencesPage() {
  const day = (offset) => new Date(Date.now() + offset * 864e5).toISOString().slice(0, 10);
  const [users, domains, sources] = await Promise.all([allPages('/users'), optional(api('GET', '/data-domains')), optional(api('GET', '/data-sources'))]);
  const ownerId = domains?.data?.find(d => d.domain === 'ausencias')?.source_id || null;
  const owner = ownerId ? (sources?.data?.find(x => x.id === ownerId)?.name || 'una fuente externa') : null;
  const who = new Map(users.map(u => [u.id, u.display_name]));
  let list = (await api('GET', `/absences?from=${day(-60)}&to=${day(180)}`)).data;
  const fmt = v => new Intl.DateTimeFormat('es-CO', { dateStyle: 'medium' }).format(new Date(v));
  const range = a => a.all_day ? `${fmt(a.starts_at)} → ${fmt(new Date(Date.parse(a.ends_at) - 1))}` : `${when(a.starts_at)} → ${when(a.ends_at)}`;
  // Desde el icono de notificaciones (?dia=AAAA-MM-DD): solo las ausencias aprobadas que tocan ese día de la empresa.
  let onDay = /^\d{4}-\d{2}-\d{2}$/.test(new URLSearchParams(location.search).get('dia') || '') ? new URLSearchParams(location.search).get('dia') : null;
  const localDay = v => new Intl.DateTimeFormat('en-CA', { timeZone: tenantZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(v));
  const touches = (a, d) => a.status === 'approved' && localDay(a.starts_at) <= d && localDay(Date.parse(a.ends_at) - 1) >= d;
  const render = () => {
    $('page-content').replaceChildren();
    const s = surface(onDay ? `Ausencias del ${fmt(`${onDay}T12:00:00`)}` : 'Ausencias (últimos 60 días y próximos 6 meses)');
    s.append(el('p', owner ? `Las ausencias llegan de ${owner}: se registran allá.` : 'Las horas cubiertas por una ausencia salen de la jornada esperada: no cuentan como tardanza ni bajan la productividad ni el focus. Sirven también las de unas horas (una cita médica).', owner ? 'notice' : 'help'));
    if (onDay) {
      const note = el('p', `Mostrando solo las ausencias aprobadas de ese día (${tenantZone}). `, 'notice'); const all = el('button', 'Ver todas', 'link-button'); all.type = 'button';
      all.addEventListener('click', () => { onDay = null; history.replaceState(null, '', location.pathname); render(); }); note.append(all); s.append(note);
    }
    const rows = onDay ? list.filter(a => touches(a, onDay)) : list;
    if (!rows.length) { empty(s, 'Sin ausencias', onDay ? 'Nadie tiene una ausencia aprobada ese día.' : owner ? 'Aún no han llegado ausencias.' : 'Registra vacaciones, incapacidades o permisos con "Registrar ausencia".'); return; }
    table(s, 'Ausencias', [['Persona', a => who.get(a.user_id) || '—'], ['Tipo', a => ABSENCE_KINDS[a.kind] || a.kind], ['Fechas', range],
      ['Estado', a => badge(a.status === 'approved' ? 'Aprobada' : 'Cancelada', a.status === 'approved' ? 'good' : '')],
      ['', a => {
        if (owner || a.status !== 'approved') return '';
        const b = el('button', 'Cancelar', 'link-button'); b.type = 'button';
        b.addEventListener('click', async () => {
          if (!await confirmBox({ title: 'Cancelar ausencia', message: '¿Cancelar esta ausencia? Esos días vuelven a contar como laborales.', okText: 'Cancelar ausencia', cancelText: 'Volver', danger: true })) return;
          try { const r = await api('PATCH', `/absences/${a.id}`, { body: { status: 'cancelled' }, ifMatch: a.version }); list = list.map(x => x.id === a.id ? r : x); render(); done(); } catch (e) { fail(e); }
        });
        return b;
      }]], rows, { filters: [['Tipo', a => ABSENCE_KINDS[a.kind] || a.kind], ['Estado', a => a.status === 'approved' ? 'Aprobada' : 'Cancelada']], stateKey: onDay ? null : 'Ausencias' });
  };
  const editor = () => {
    const { dialog, body, ok, show } = dialogShell('Registrar ausencia');
    const person = el('select'); person.append(new Option('Elige la persona…', ''));
    users.filter(u => u.status === 'active').sort((a, b) => a.display_name.localeCompare(b.display_name, 'es')).forEach(u => person.append(new Option(u.display_name, u.id)));
    labeled(body, 'Persona', person);
    const kind = el('select'); Object.entries(ABSENCE_KINDS).forEach(([v, t]) => kind.append(new Option(t, v))); labeled(body, 'Tipo', kind);
    const grid = el('div', undefined, 'form-grid'); body.append(grid);
    const from = labeled(grid, 'Desde (incluido)', el('input')); from.type = 'date'; from.value = day(0);
    const to = labeled(grid, 'Hasta (incluido)', el('input')); to.type = 'date'; to.value = day(0);
    const note = labeled(body, 'Nota (opcional)', el('input')); note.maxLength = 200;
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (!person.value || !from.value || !to.value || to.value < from.value) { show('Elige la persona y unas fechas válidas.'); return; }
      ok.disabled = true;
      // Dias completos en la zona horaria del navegador: del inicio de "desde" al inicio del dia siguiente a "hasta".
      const startsAt = new Date(`${from.value}T00:00:00`).toISOString();
      const end = new Date(`${to.value}T00:00:00`); end.setDate(end.getDate() + 1);
      try {
        const r = await api('POST', '/absences', { body: { user_id: person.value, kind: kind.value, starts_at: startsAt, ends_at: end.toISOString(), all_day: true, note: note.value.trim() || null } });
        list = [r, ...list]; dialog.close(); render(); done();
      } catch (e) { show(e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  const action = $('page-action'); action.textContent = 'Registrar ausencia'; action.hidden = !!owner; action.addEventListener('click', editor);
  render();
}

// ---- Clasificacion de aplicaciones y sitios ------------------------------------------------------------------------
// system (0056): Keeper y pantalla de bloqueo; fuera de todas las medidas. Solo la plataforma lo pone en la base.
const CATEGORY = { productive: ['Productiva', 'good'], neutral: ['Neutra', ''], unproductive: ['Poco productiva', 'bad'], unclassified: ['Sin clasificar', 'warn'], system: ['Sistema', ''], browser: ['Según el navegador', ''] };
async function classificationPage() {
  const org = (await optional(allPages('/organization'))) || [];
  const n = names(org);
  let data = await api('GET', '/app-classification');
  const appName = a => a.label || (a.key.startsWith('site:') ? `${a.key.slice(5)} (sitio web)` : a.key);
  // Página sin reconocer (2026-11-25): cuenta como su navegador y no se clasifica aparte.
  const effective = a => a.classifiable === false ? 'browser' : a.base_category === 'system' ? 'system' : a.company_category || a.base_category || 'unclassified';
  const platform = !!readSession()?.is_platform_admin;
  const render = () => {
    $('page-content').replaceChildren();
    const apps = data.apps;
    // Páginas por revisar (2026-11-24): null sin el permiso de ver títulos. Con sitio creado ya se reconocen en lo nuevo.
    const review = data.pages_review;
    if (review?.active_seconds) {
      const made = p => data.sites.find(x => p.name.toLocaleLowerCase('es').includes(x.pattern.toLocaleLowerCase('es')));
      const pending = review.pages.filter(p => !made(p)).length;
      const notice = el('p', `${pending === 1 ? '1 página' : `${pending} páginas`} por revisar, ${pct(review.browser_seconds ? 100 * review.active_seconds / review.browser_seconds : null)} del tiempo en navegador (7 días).`, 'notice'); notice.setAttribute('role', 'status'); $('page-content').append(notice);
      const s = surface('Páginas por revisar');
      s.append(el('p', `Páginas del navegador que ningún sitio reconoce: cuentan como su navegador. Se listan las que usan 3 o más personas; las demás (${review.others.names}) suman ${(review.others.active_seconds / 3600).toFixed(1)} h. Al crear el sitio se reconoce lo que entre desde ese momento.`, 'help'));
      table(s, 'Páginas por revisar', [['Página', p => p.name], ['Uso (7 días)', p => `${(p.active_seconds / 3600).toFixed(1)} h · ${p.people} personas`],
        ['Sitio', p => {
          const site = made(p); if (site) return `Sitio creado: ${site.name}`;
          const b = el('button', 'Crear sitio', 'link-button'); b.type = 'button'; b.setAttribute('aria-label', `Crear sitio ${p.name}`); b.addEventListener('click', () => siteEditor(p.name)); return b;
        }]], review.pages);
    }
    const used = apps.filter(a => a.active_seconds_30d > 0 && effective(a) !== 'system');
    const totalUse = used.reduce((s, a) => s + a.active_seconds_30d, 0);
    const unclassUse = used.filter(a => effective(a) === 'unclassified').reduce((s, a) => s + a.active_seconds_30d, 0);
    kpis([['Apps y sitios usados (30 días)', String(used.length)], ['Sin clasificar', String(used.filter(a => effective(a) === 'unclassified').length), 'Lo que no está clasificado cuenta como neutro: suma al focus, no a la productividad'],
      ['Tiempo sin clasificar', totalUse ? pct(100 * unclassUse / totalUse) : 'Sin uso', 'Más de 20 % = indicadores poco confiables'], ['Excepciones por área o cargo', String(apps.reduce((s, a) => s + a.overrides.length, 0))]]);
    const s = surface('Clasificación');
    s.append(el('p', 'Productividad = tiempo en apps productivas ÷ jornada esperada. Focus = tiempo en apps productivas, neutras (explorador, configuración) o sin clasificar ÷ jornada esperada. Poco productiva, sistema (Keeper y la pantalla de bloqueo), equipo sin uso o lejos del equipo en horario no suman al focus: eso es la distracción. La base la pone Keeper; la empresa la cambia aquí, y un área o cargo puede tener su excepción (por ejemplo, Facebook productivo para Mercadeo). Los cambios recalculan los últimos 30 días.', 'help'));
    table(s, 'Aplicaciones y sitios', [
      ['Aplicación o sitio', a => appName(a)],
      ['Uso (30 días)', a => a.active_seconds_30d ? `${(a.active_seconds_30d / 3600).toFixed(1)} h · ${a.people_30d} personas` : '—'],
      ['Base de Keeper', a => a.base_category ? CATEGORY[a.base_category][0] : '—'],
      ['En la empresa', a => {
        // Sistema es fijo para la empresa; la plataforma puede ponerlo (en su propia base).
        if (a.base_category === 'system' && !platform) return 'Sistema (fijo)';
        if (!a.classifiable) return 'Según el navegador (fijo)';
        const sel = el('select'); [['', `Usar la base${a.base_category ? ` (${CATEGORY[a.base_category][0]})` : ''}`], ['productive', 'Productiva'], ['neutral', 'Neutra'], ['unproductive', 'Poco productiva'], ...(platform ? [['system', 'Sistema']] : [])].forEach(([v, t]) => sel.append(new Option(t, v)));
        sel.value = a.company_category && a.company_category !== 'unclassified' ? a.company_category : '';
        sel.addEventListener('change', async () => { sel.disabled = true; try { data = await api('PUT', '/app-classification', { body: { key: a.key, category: sel.value || 'unclassified' } }); render(); done(); } catch (e) { fail(e); sel.disabled = false; } });
        return sel;
      }],
      ['Resultado', a => { const [t, tone] = CATEGORY[effective(a)]; return badge(t, tone); }],
      ['Excepciones', a => {
        if (effective(a) === 'system' || !a.classifiable) return '—';
        const box = el('div');
        a.overrides.forEach(o => {
          const line = el('div', `${o.area_id ? `Área ${n.get(o.area_id) || '—'}` : `Cargo ${n.get(o.position_id) || '—'}`}: ${CATEGORY[o.category][0]} `);
          const rm = el('button', 'quitar', 'link-button'); rm.type = 'button';
          rm.addEventListener('click', async () => { try { data = await api('DELETE', `/app-classification/overrides/${o.id}`); render(); done(); } catch (e) { fail(e); } });
          line.append(rm); box.append(line);
        });
        const add = el('button', 'Agregar excepción', 'link-button'); add.type = 'button'; add.addEventListener('click', () => exception(a)); box.append(add);
        return box;
      }]], apps, { filters: [['Resultado', a => CATEGORY[effective(a)][0]], ['Tipo', a => a.key.startsWith('site:') ? 'Sitio web' : 'Aplicación']] });
    const w = surface('Sitios reconocidos en el navegador');
    w.append(el('p', 'Keeper reconoce el sitio por el título de la ventana del navegador y guarda el nombre del sitio y el título (si el plan de la persona incluye «Sitios web visitados»). Una página que no se reconoce cuenta como su navegador. Funciona desde que se agrega; lo anterior no cambia.', 'help'));
    table(w, 'Sitios', [['Sitio', x => x.name], ['Se reconoce si el título contiene', x => x.pattern], ['Origen', x => x.origin === 'base' ? 'Base de Keeper' : 'Empresa']], data.sites);
    const addSite = el('button', 'Agregar sitio'); addSite.type = 'button'; addSite.addEventListener('click', () => siteEditor()); w.append(addSite);
  };
  const exception = a => {
    const { dialog, body, ok, show } = dialogShell(`Excepción para ${appName(a)}`);
    const kind = el('select'); kind.append(new Option('Para un área', 'area'), new Option('Para un cargo', 'position')); labeled(body, '¿Para quién?', kind);
    const unit = el('select'); const fill = () => { unit.replaceChildren(); org.filter(o => o.kind === kind.value && o.active).sort((x, y) => x.name.localeCompare(y.name, 'es')).forEach(o => unit.append(new Option(o.name, o.id))); };
    fill(); kind.addEventListener('change', fill); labeled(body, 'Área o cargo', unit);
    const cat = el('select'); [['productive', 'Productiva'], ['neutral', 'Neutra'], ['unproductive', 'Poco productiva']].forEach(([v, t]) => cat.append(new Option(t, v))); labeled(body, 'Para ellos es', cat);
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault(); if (!unit.value) { show('Elige el área o cargo.'); return; }
      ok.disabled = true;
      try { data = await api('POST', '/app-classification/overrides', { body: { key: a.key, category: cat.value, area_id: kind.value === 'area' ? unit.value : null, position_id: kind.value === 'position' ? unit.value : null } }); dialog.close(); render(); done(); }
      catch (e) { show(e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  const siteEditor = (name = '') => {
    const { dialog, body, ok, show } = dialogShell('Agregar sitio');
    const nm = labeled(body, 'Nombre del sitio', el('input'), 'Ej.: Sistema de casos'); nm.maxLength = 80;
    const pat = labeled(body, 'El título de la ventana contiene', el('input'), 'Ej.: Casos - AZC. Sin distinguir mayúsculas.'); pat.maxLength = 120;
    nm.value = name.slice(0, 80); pat.value = name;
    const cat = el('select'); [['productive', 'Productiva'], ['neutral', 'Neutra'], ['unproductive', 'Poco productiva']].forEach(([v, t]) => cat.append(new Option(t, v))); labeled(body, 'Clasificación', cat);
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault(); if (nm.value.trim().length < 1 || pat.value.trim().length < 2) { show('Escribe el nombre y el texto a reconocer.'); return; }
      ok.disabled = true;
      try { data = await api('POST', '/app-sites', { body: { name: nm.value.trim(), pattern: pat.value.trim(), category: cat.value } }); dialog.close(); render(); done(); }
      catch (e) { show(e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  render();
}

// ---- Reglas (politicas) ---------------------------------------------------------------------------------------------
// Lo que el agente sabe aplicar, cómo se describe y cómo se arma cada regla viven en policy-rules.js (lo comparte la
// pestaña «Reglas» de las fichas de persona y equipo). Gana lo más específico: equipo > persona > área > sede > empresa.
async function policiesPage() {
  const isSuper = !!readSession()?.is_platform_admin;
  const query = new URLSearchParams(location.search);
  const focus = isUuid(query.get('persona')) ? { type: 'user', id: query.get('persona') } : isUuid(query.get('equipo')) ? { type: 'device', id: query.get('equipo') } : null;
  const [org0, users, devices, schedules, me] = await Promise.all([optional(allPages('/organization')), optional(allPages('/users')), optional(allPages(`/tenants/${tenant}/devices`)),
    optional(allPages('/schedules')), isSuper ? null : loadAccess()]);
  let list = await allPages('/policies');
  mountLocationRule($('page-content'), { type: 'tenant', id: tenant });
  const org = org0 || [];
  const n = names(org); const who = new Map((users || []).map(u => [u.id, u.display_name])); const dev = new Map((devices || []).map(d => [d.id, d.hostname]));
  // + Nueva sede / + Nueva área en el destino (F11): el editor de Organización, sin cerrar la regla.
  const canUnits = !!org0 && (isSuper || !!me?.permissions?.some(p => p.code === 'organizacion.editar'));
  const targetName = p => p.target_type === 'tenant' ? 'Toda la empresa' : p.target_type === 'user' ? `Persona: ${who.get(p.target_id) || '—'}` : p.target_type === 'device' ? `Equipo: ${dev.get(p.target_id) || '—'}` : `${SCOPE_LABEL[p.target_type] ?? 'Firma'}: ${n.get(p.target_id) || '—'}`;
  const scheduleName = id => (schedules || []).find(s => s.id === id)?.name || 'un horario';
  const describe = r => describeRule(r, scheduleName);
  const render = () => {
    $('page-content').replaceChildren();
    const s = surface('Reglas de los equipos');
    s.append(el('p', 'Una regla dice qué se bloquea o se permite y a quién aplica. Si dos reglas chocan, gana la más específica: equipo, luego persona, área, sede y por último la empresa. Así se hacen excepciones: la empresa bloquea Facebook y una persona de Mercadeo lo tiene permitido.', 'help'));
    // «Ver en Reglas» desde la ficha de una persona o un equipo: solo las reglas que lo alcanzan (activas o no).
    if (focus) {
      const shownName = focus.type === 'user' ? who.get(focus.id) : dev.get(focus.id);
      const box = el('div', undefined, 'notice rules-focus'); box.setAttribute('role', 'status');
      box.append(el('p', `Mostrando las reglas que alcanzan a ${focus.type === 'user' ? 'la persona' : 'el equipo'} ${shownName || '(fuera de tu alcance)'}: las de la empresa, su sede, su área y las suyas.`));
      const all = el('a', 'Ver todas las reglas', 'link-button'); all.href = '/reglas.php';
      const back = el('a', `Volver a la ficha${shownName ? ` de ${shownName}` : ''}`, 'link-button'); back.href = focus.type === 'user' ? `/miembro.php?id=${encodeURIComponent(focus.id)}&tab=politicas` : `/equipo.php?id=${encodeURIComponent(focus.id)}&tab=reglas`;
      box.append(all, ' ', back); s.append(box);
    }
    const shown = focus ? list.filter(reacher(focus.type, focus.id)) : list;
    if (focus && !shown.length) { empty(s, 'Ninguna regla lo alcanza', 'Ni la empresa, ni su sede, ni su área ni una regla propia le bloquean o permiten nada.'); return; }
    if (!list.length) { empty(s, 'Aún no hay reglas', 'Puedes empezar a monitorear sin bloqueos y añadirlos después de probar el primer equipo. Crea la primera con "Crear regla".'); return; }
    table(s, 'Reglas', [['Nombre', p => p.name], ['Aplica a', targetName], ['Qué hace', p => { const ul = el('ul'); p.rules.forEach(r => ul.append(el('li', describe(r)))); return ul; }],
      ['Estado', p => badge(p.enabled ? 'Activa' : 'Inactiva', p.enabled ? 'good' : '')],
      ['', p => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => editor(p)); return b; }]], shown,
      { filters: [['Aplica a', p => SCOPE_LABEL[p.target_type] ?? 'Firma'], ['Estado', p => p.enabled ? 'Activa' : 'Inactiva']] });
  };
  const domains = parseDomains;
  // Alcance de un destino con los datos cargados (personas y equipos que la cuenta puede ver). null: no se puede contar.
  const activeUsers = (users || []).filter(u => u.status === 'active');
  const activeDevices = (devices || []).filter(d => d.status === 'active');
  const plural = (k, one, many) => `${k} ${k === 1 ? one : many}`;
  const reach = (type, id) => {
    if (type === 'device') return { people: null, devices: 1 };
    if (type === 'user') return { people: 1, devices: devices ? activeDevices.filter(d => d.user_id === id).length : null };
    const members = type === 'tenant' ? activeUsers : activeUsers.filter(u => u[`${type}_id`] === id);
    if (type !== 'tenant' && !users) return { people: null, devices: null };
    const ids = new Set(members.map(u => u.id));
    return { people: users ? members.length : null, devices: devices ? (type === 'tenant' ? activeDevices.length : activeDevices.filter(d => ids.has(d.user_id)).length) : null };
  };
  const reachText = (type, id) => {
    if (type === 'device') return 'un equipo';
    const r = reach(type, id); const parts = [];
    if (r.people !== null) parts.push(plural(r.people, 'persona activa', 'personas activas'));
    if (r.devices !== null) parts.push(plural(r.devices, 'equipo activo', 'equipos activos'));
    return parts.join(' y ');
  };
  const reachNote = (type, id) => {
    if (type === 'device') return '';
    const r = reach(type, id);
    if (r.people === null && r.devices === null) return 'No se puede calcular a cuántas personas y equipos alcanza: tu cuenta no puede ver las personas.';
    if (r.devices === null) return 'No se pueden contar los equipos: tu cuenta no puede verlos.';
    return 'Conteo con las personas y equipos que tu cuenta puede ver; el equipo de una persona sigue a su sede y área.';
  };
  // Otras reglas activas que alcanzan a alguien del mismo destino y quién gana si chocan (equipo > persona > área > sede > empresa).
  const LEVEL = { tenant: 0, site: 1, area: 2, user: 3, device: 4 };
  // ¿La regla x alcanza a alguien del destino (type, id)? La usan los choques del editor y el filtro ?persona= / ?equipo=.
  const reacher = (type, id) => {
    const user = type === 'user' ? (users || []).find(u => u.id === id) : type === 'device' ? (users || []).find(u => u.id === (devices || []).find(d => d.id === id)?.user_id) : null;
    const memberIds = type === 'site' || type === 'area' ? new Set(activeUsers.filter(u => u[`${type}_id`] === id).map(u => u.id)) : null;
    const devOwner = new Map((devices || []).map(d => [d.id, d.user_id]));
    return x => {
      if (x.target_type === type && x.target_id === id) return true;
      if (type === 'tenant' || x.target_type === 'tenant') return true;
      if (user) return (x.target_type === 'site' && x.target_id === user.site_id) || (x.target_type === 'area' && x.target_id === user.area_id) || (x.target_type === 'user' && x.target_id === user.id)
        || (type === 'user' && x.target_type === 'device' && devOwner.get(x.target_id) === user.id);
      if (memberIds) return (x.target_type === 'user' && memberIds.has(x.target_id)) || (x.target_type === 'device' && memberIds.has(devOwner.get(x.target_id)));
      return false;
    };
  };
  const related = (type, id, selfId) => list.filter(x => x.enabled && x.id !== selfId).filter(reacher(type, id))
    .map(x => ({ policy: x, rel: x.target_type === type && (x.target_id === id || type === 'tenant') ? 'same' : LEVEL[x.target_type] < LEVEL[type] ? 'broader' : 'narrower' }));
  const REL_TEXT = { same: 'mismo nivel: no pueden bloquear y permitir lo mismo', broader: 'más general: esta gana donde choquen', narrower: 'más específica: gana sobre esta donde choquen' };
  // Lo que hace una lista de entradas, una línea por sitio o control, para comparar con lo guardado.
  const itemize = rules => itemizeRules(rules, scheduleName);
  const STEPS = ['Qué controlar', 'A quién aplica', 'Cuándo y excepciones', 'Revisar el efecto'];
  // Editor por pasos (revisión UX M6): qué controlar → a quién → cuándo y excepciones → revisar el efecto antes de guardar.
  const editor = p => {
    const { dialog, form, body, ok, show } = dialogShell(p ? `Editar ${p.name}` : 'Crear regla');
    dialog.classList.add('wide-dialog', 'rule-editor');
    const errorBox = form.querySelector('.error-text'); errorBox.setAttribute('role', 'alert');
    const nav = el('ol', undefined, 'rule-steps'); nav.setAttribute('aria-label', 'Pasos de la regla'); body.append(nav);
    const panes = STEPS.map((t, i) => { const sec = el('section', undefined, 'rule-step'); sec.dataset.step = String(i + 1); sec.append(el('h3', `${i + 1}. ${t}`)); body.append(sec); return sec; });
    const stepButtons = STEPS.map((t, i) => { const li = el('li'); const b = el('button', undefined, 'rule-step-tab'); b.type = 'button'; b.append(el('span', String(i + 1), 'step-number'), ` ${t}`); li.append(b); nav.append(li); return b; });
    const [whatPane, whoPane, whenPane, reviewPane] = panes;
    const name = labeled(whatPane, 'Nombre', el('input'), 'Ej.: Bloqueos generales, Excepción Mercadeo'); name.maxLength = 120; name.value = p?.name || '';
    // Al crear no hay destino elegido: el alcance (incluida toda la empresa) se elige a conciencia.
    const scope = el('select'); if (!p) scope.append(new Option('Elige a quién aplica…', ''));
    Object.entries(SCOPE_LABEL).forEach(([v, t]) => scope.append(new Option(t, v))); scope.value = p?.target_type || ''; labeled(whoPane, '¿A quién aplica?', scope);
    const targetWrap = el('div', undefined, 'unit-field'); whoPane.append(targetWrap);
    const target = el('select'); labeled(targetWrap, 'Cuál', target);
    const targetHint = el('p', '', 'help'); targetWrap.append(targetHint);
    const addUnit = el('button', '', 'link-button'); addUnit.type = 'button'; targetWrap.append(addUnit);
    const whoSummary = el('div', undefined, 'notice rule-reach'); whoSummary.setAttribute('role', 'status'); whoPane.append(whoSummary);
    const destination = () => scope.value === 'tenant' ? 'Toda la empresa' : scope.value && target.value ? `${SCOPE_LABEL[scope.value]}: ${target.selectedOptions[0]?.textContent.replace(/ \(actual, no disponible en la lista\)$/, '') || '—'}` : '';
    const targetId = () => scope.value === 'tenant' ? tenant : target.value;
    const summarize = () => {
      whoSummary.replaceChildren();
      if (!destination()) { whoSummary.append(el('p', scope.value ? 'Elige cuál.' : 'Elige a quién aplica la regla.')); return; }
      const reachNow = reachText(scope.value, targetId());
      whoSummary.append(el('strong', destination()), el('p', reachNow ? `Alcanza a ${reachNow}.` : ''));
      const note = reachNote(scope.value, targetId()); if (note) whoSummary.append(el('small', note));
      if (scope.value === 'tenant') whoSummary.append(el('p', 'Es el alcance más amplio: vale para todas las personas y equipos del cliente, salvo donde una regla más específica diga otra cosa.'));
    };
    const fill = () => {
      target.replaceChildren(); targetWrap.hidden = scope.value === 'tenant' || !scope.value;
      const items = scope.value === 'site' || scope.value === 'area' ? org.filter(o => o.kind === scope.value && o.active).map(o => [o.id, o.name])
        : scope.value === 'user' ? (users || []).filter(u => u.status === 'active').map(u => [u.id, u.display_name])
        : scope.value === 'device' ? (devices || []).filter(d => d.status === 'active').map(d => [d.id, `${d.hostname} (${who.get(d.user_id) || 'sin persona'})`]) : [];
      items.sort((a, b) => a[1].localeCompare(b[1], 'es')).forEach(([v, t]) => target.append(new Option(t, v)));
      // El destino guardado se conserva aunque ya no esté en la lista (inactivo o fuera de alcance): guardar no lo cambia a escondidas.
      if (p && p.target_type === scope.value && p.target_type !== 'tenant') {
        if (![...target.options].some(o => o.value === p.target_id)) target.append(new Option(`${targetName(p).replace(/^[^:]+: /, '')} (actual, no disponible en la lista)`, p.target_id));
        target.value = p.target_id;
      }
      const unitKind = scope.value === 'site' || scope.value === 'area' ? scope.value : null;
      targetHint.textContent = unitKind && !items.length ? `Aún no hay ${unitKind === 'site' ? 'sedes' : 'áreas'} activas${canUnits ? `: créala con «${ORG_TABS.find(t => t.kind === unitKind).create}».` : '.'}` : '';
      targetHint.hidden = !targetHint.textContent;
      addUnit.hidden = !(unitKind && canUnits); if (unitKind) addUnit.textContent = ORG_TABS.find(t => t.kind === unitKind).create;
      summarize();
    };
    fill(); scope.addEventListener('change', fill); target.addEventListener('change', summarize);
    addUnit.addEventListener('click', () => openOrgCreate({ kind: scope.value, org, onCreated: created => {
      org.push(created); n.set(created.id, created.name); fill(); target.value = created.id; summarize(); target.focus();
    } }));
    const rules = p?.rules || [];
    const locked = p ? unsupportedRules(rules) : [];
    let read; let stepOf = () => 1;
    const whenText = el('p', 'Cuándo: mientras esté activa, la regla vale todo el tiempo. Las reglas por horario no se crean desde este editor.', 'help'); whenPane.append(whenText);
    if (locked.length) {
      // Regla con contenido que este editor no representa: se muestra y se conserva tal cual.
      const keep = el('div', undefined, 'notice policy-locked'); keep.setAttribute('role', 'note');
      keep.append(el('strong', 'El contenido de esta regla se conserva tal cual'),
        el('p', `Usa ${locked.join(', ')}, que este editor no muestra. Para no perder nada, aquí solo cambias el nombre, a quién aplica y si está activa.`));
      const ul = el('ul'); rules.forEach(r => ul.append(el('li', describe(r)))); keep.append(ul); whatPane.append(keep);
      if (rules.some(r => r.schedule_id)) whenText.textContent = 'Cuándo: esta regla usa horarios. Se conservan tal cual; aquí solo decides si está activa.';
      read = () => [null, rules];
    } else {
      // Campos y armado de la regla: policy-rules.js (los mismos que usan los botones de la ficha de persona y equipo).
      const current = ruleChoices(rules);
      whatPane.append(el('h4', 'Sitios web'));
      const block = labeled(whatPane, 'Bloquear estos sitios (uno por línea)', el('textarea'), 'Ej.: facebook.com, youtube.com. Bloquea también sus subdominios.');
      block.value = current.block.join('\n');
      const allow = labeled(whenPane, 'Permitir estos sitios (excepción a un bloqueo más general)', el('textarea'), 'Úsalo en reglas de persona, área o sede: quita el sitio del bloqueo de la empresa solo para ellos.');
      allow.value = current.allow.join('\n');
      whatPane.append(el('h4', 'Equipo'));
      const choice = kind => { const sel = el('select'); CHOICES[kind].forEach(([v, t]) => sel.append(new Option(t, v))); sel.value = current[kind]; labeled(whatPane, CHOICE_LABEL[kind], sel); return sel; };
      const download = choice('download');
      const install = choice('installation');
      const usb = choice('usb');
      // Paso de cada problema: un sitio mal escrito se corrige donde está escrito; el choque bloquear/permitir, en excepciones.
      stepOf = problem => problem === NOTHING ? 1 : problem.startsWith('Un mismo sitio') ? 3
        : domains(block.value).some(d => problem.startsWith(`"${d}"`)) ? 1 : 3;
      read = () => buildRules({ block: domains(block.value), allow: domains(allow.value), download: download.value, installation: install.value, usb: usb.value }, rules);
    }
    const enabled = el('input'); enabled.type = 'checkbox'; enabled.checked = p ? p.enabled : true;
    const el2 = el('label', undefined, 'check'); el2.append(enabled, ' Regla activa'); whenPane.append(el2);
    const others = el('div', undefined, 'rule-related'); whenPane.append(others);
    const showRelated = () => {
      others.replaceChildren();
      if (!destination()) { others.append(el('p', 'Elige a quién aplica (paso 2) para ver qué otras reglas lo alcanzan.', 'help')); return; }
      const rel = related(scope.value, targetId(), p?.id);
      others.append(el('h4', 'Otras reglas activas que también lo alcanzan'));
      if (!rel.length) others.append(el('p', 'Ninguna: esta regla sería la única.', 'help'));
      else { const ul = el('ul'); rel.forEach(({ policy, rel: kind }) => ul.append(el('li', `${policy.name} (${targetName(policy)}): ${REL_TEXT[kind]}.`))); others.append(ul); }
      if (!users && scope.value !== 'tenant') others.append(el('p', 'Tu cuenta no puede ver las personas: pueden faltar reglas de personas o equipos de este destino.', 'help'));
    };
    // Paso 4: el efecto en palabras, con el alcance calculado y, al editar, lo que cambia respecto a lo guardado.
    const review = out => {
      reviewPane.querySelectorAll(':scope > :not(h3)').forEach(x => x.remove());
      const box = el('div', undefined, 'rule-review'); reviewPane.append(box);
      const actions = out.map(describe);
      const reachNow = reachText(scope.value, targetId());
      box.append(el('p', `«${name.value.trim()}» ${actions.length === 1 ? actions[0].charAt(0).toLowerCase() + actions[0].slice(1) : 'hará esto'} en ${destination()}${reachNow ? ` (${reachNow})` : ''}.`, 'rule-sentence'));
      if (actions.length > 1) { const ul = el('ul'); actions.forEach(a => ul.append(el('li', a))); box.append(ul); }
      const note = reachNote(scope.value, targetId()); if (note) box.append(el('p', note, 'help'));
      if (locked.length) box.append(el('p', `Su contenido se conserva tal cual (${plural(rules.length, 'entrada', 'entradas')}): no se reescribe al guardar.`));
      const rel = related(scope.value, targetId(), p?.id);
      box.append(el('p', rel.length ? `Las demás reglas se mantienen. ${rel.length === 1 ? 'Otra regla activa también lo alcanza' : `Otras ${rel.length} reglas activas también lo alcanzan`}: ${rel.map(x => `${x.policy.name} (${REL_TEXT[x.rel].split(':')[0]})`).join(', ')}.` : 'Las demás reglas se mantienen; ninguna otra regla activa alcanza a este destino.'));
      box.append(el('p', enabled.checked ? 'Queda activa: los equipos la reciben en su próxima sincronización. Activa no significa aplicada: cada equipo aplica solo las funciones que el cliente contrató y que el plan de la persona incluye.' : 'Queda inactiva: se guarda, pero ningún equipo la aplica hasta activarla.', enabled.checked ? 'help' : 'notice'));
      if (p) {
        const before = itemize(p.rules), after = itemize(out);
        const changes = [];
        if (p.name !== name.value.trim()) changes.push(`Nombre: «${p.name}» → «${name.value.trim()}»`);
        if (p.target_type !== scope.value || (p.target_type !== 'tenant' && p.target_id !== targetId())) changes.push(`A quién aplica: ${targetName(p)} → ${destination()}`);
        after.filter(x => !before.includes(x)).forEach(x => changes.push(`Se agrega: ${x}`));
        before.filter(x => !after.includes(x)).forEach(x => changes.push(`Se quita: ${x}`));
        if (p.enabled !== enabled.checked) changes.push(enabled.checked ? 'Se activa' : 'Se desactiva');
        const c = el('div', undefined, 'rule-changes'); c.append(el('h4', 'Cambios respecto a lo guardado'));
        if (!changes.length) c.append(el('p', 'Sin cambios.', 'help')); else { const ul = el('ul'); changes.forEach(x => ul.append(el('li', x))); c.append(ul); }
        box.append(c);
      }
    };
    // Validación: el primer problema de los pasos hasta `upto`, como [paso, mensaje], o null. «La regla no hace nada» solo
    // se revisa al llegar a Revisar: una regla puede ser solo de excepciones (paso 3).
    const problemAt = upto => {
      const found = [];
      if (!name.value.trim()) found.push([1, 'Escribe el nombre.']);
      if (!scope.value || (scope.value !== 'tenant' && !target.value)) found.push([2, 'Elige a quién aplica.']);
      const [problem] = read();
      if (problem && (upto >= 3 || !problem.startsWith('La regla no hace nada'))) found.push([stepOf(problem), problem]);
      return found.filter(([at]) => at <= upto).sort((a, b) => a[0] - b[0])[0] || null;
    };
    let step = 1;
    const back = el('button', 'Atrás'); back.type = 'button'; ok.before(back);
    const go = to => {
      errorBox.hidden = true;
      if (to > step) {
        const bad = problemAt(to - 1);
        if (bad) { to = bad[0]; show(bad[1]); }
      }
      if (to === 3) showRelated();
      if (to === 4) { const [, out] = read(); review(out); }
      step = to;
      panes.forEach((x, i) => { x.hidden = i + 1 !== step; });
      stepButtons.forEach((b, i) => { if (i + 1 === step) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current'); b.parentElement.classList.toggle('done', i + 1 < step); });
      back.hidden = step === 1; ok.textContent = step === 4 ? (p ? 'Guardar cambios' : 'Crear regla') : 'Siguiente';
    };
    stepButtons.forEach((b, i) => b.addEventListener('click', () => { go(i + 1); panes[step - 1].querySelector('input, select, textarea')?.focus(); }));
    back.addEventListener('click', () => go(step - 1));
    go(1);
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (step < 4) { go(step + 1); return; }
      const bad = problemAt(3);
      if (bad) { go(bad[0]); show(bad[1]); return; }
      const [, out] = read();
      ok.disabled = true;
      const payload = { name: name.value.trim(), target_type: scope.value, target_id: targetId(), enabled: enabled.checked, rules: out };
      try {
        const saved = p ? await api('PATCH', `/policies/${p.id}`, { body: payload, ifMatch: p.version }) : await api('POST', '/policies', { body: payload });
        list = p ? list.map(x => x.id === p.id ? saved : x) : [...list, saved]; dialog.close(); render(); done();
      } catch (e) {
        show(policySaveError(e) || e);
        ok.disabled = false;
      }
    });
    dialog.showModal();
  };
  const action = $('page-action'); action.textContent = 'Crear regla'; action.hidden = false; action.addEventListener('click', () => editor(null));
  render();
}

// ---- Planes y paquetes (solo plataforma) ----------------------------------------------------------------------------
// Catálogo de funciones, paquetes (plantillas para vender) y planes por persona (docs/architecture/v4-clientes-funciones-accesos.md
// §2-3). Las funciones de cada cliente y su plan por defecto se eligen en Clientes → Funciones.
// Pestañas (revisión UX M7): el trabajo frecuente (planes y paquetes) va primero y la explicación queda en su pestaña.
const PLAN_TABS = [['como', 'Cómo funciona'], ['funciones', 'Funciones'], ['paquetes', 'Paquetes'], ['planes', 'Planes por persona']];
const PLAN_TAB_KEY = 'keeper.plans.tab';
async function plansPage() {
  const [catalogPage, packagePage, planPage] = await Promise.all([api('GET', '/features', { tenant: PLATFORM_TENANT }),
    api('GET', '/feature-packages', { tenant: PLATFORM_TENANT }), api('GET', '/person-plans', { tenant: PLATFORM_TENANT })]);
  const catalog = catalogPage.data;
  let packages = packagePage.data, personPlans = planPage.data;
  const featureName = code => catalog.find(f => f.code === code)?.name || code;
  const clientName = c => c.branding?.display_name || c.name;
  const clients = companies.filter(c => c.id !== PLATFORM_TENANT && !c.archived);
  const plural = (k, one, many) => `${k} ${k === 1 ? one : many}`;
  const counted = v => typeof v === 'number' && Number.isFinite(v);
  // Uso por cliente: personas de cada empresa en cada plan (plan efectivo: propio activo o el por defecto del cliente).
  // Un cliente cuyo uso no se pudo leer queda en `unread` y se muestra «No disponible», nunca como cero personas.
  const usage = new Map(); let unread = [];
  const loadUsage = async () => {
    const results = await Promise.all(clients.map(c => api('GET', `/tenants/${c.id}/plan-usage`, { tenant: c.id }).then(u => [c, u], () => [c, null])));
    usage.clear(); unread = [];
    for (const [c, u] of results) {
      if (!u) { unread.push(clientName(c)); continue; }
      for (const row of u.data || []) {
        if (!row.plan_id || !row.people) continue;
        if (!usage.has(row.plan_id)) usage.set(row.plan_id, []);
        usage.get(row.plan_id).push(`${clientName(c)}: ${row.people}`);
      }
    }
  };
  await loadUsage();
  const refresh = async () => { await loadUsage(); render(); done(); };
  let current = 'planes';
  try { const v = localStorage.getItem(PLAN_TAB_KEY); if (PLAN_TABS.some(([k]) => k === v)) current = v; } catch { /* sin almacenamiento */ }
  const asked = new URLSearchParams(location.search).get('tab'); if (PLAN_TABS.some(([k]) => k === asked)) current = asked;
  let tabButtons = [], panels = {};
  const choose = (key, focus = false) => {
    current = key;
    try { localStorage.setItem(PLAN_TAB_KEY, key); } catch { /* sin almacenamiento */ }
    tabButtons.forEach(b => { const on = b.dataset.key === key; b.setAttribute('aria-selected', String(on)); b.tabIndex = on ? 0 : -1; if (on && focus) b.focus(); });
    Object.entries(panels).forEach(([k, p]) => { p.hidden = k !== key; });
  };
  const render = () => {
    $('page-content').replaceChildren();
    const tabs = el('div', undefined, 'tabs plan-tabs'); tabs.setAttribute('role', 'tablist'); tabs.setAttribute('aria-label', 'Planes y paquetes');
    const counts = { funciones: catalog.length, paquetes: packages.length, planes: personPlans.length };
    tabButtons = PLAN_TABS.map(([k, label]) => {
      const b = el('button', label); b.type = 'button'; b.id = `plans-tab-${k}`; b.dataset.key = k;
      b.setAttribute('role', 'tab'); b.setAttribute('aria-controls', `plans-panel-${k}`);
      if (k in counts) b.append(' ', el('span', String(counts[k]), 'tab-count'));
      b.addEventListener('click', () => choose(k));
      b.addEventListener('keydown', e => {
        const i = PLAN_TABS.findIndex(([x]) => x === k);
        const to = e.key === 'ArrowRight' ? (i + 1) % PLAN_TABS.length : e.key === 'ArrowLeft' ? (i + PLAN_TABS.length - 1) % PLAN_TABS.length : e.key === 'Home' ? 0 : e.key === 'End' ? PLAN_TABS.length - 1 : -1;
        if (to >= 0) { e.preventDefault(); choose(PLAN_TABS[to][0], true); }
      });
      tabs.append(b); return b;
    });
    $('page-content').append(tabs);
    panels = Object.fromEntries(PLAN_TABS.map(([k]) => { const p = el('div', undefined, 'plan-panel'); p.id = `plans-panel-${k}`; p.setAttribute('role', 'tabpanel'); p.setAttribute('aria-labelledby', `plans-tab-${k}`); $('page-content').append(p); return [k, p]; }));
    renderHow(panels.como); renderCatalog(panels.funciones); renderPackages(panels.paquetes); renderPersonPlans(panels.planes);
    choose(current);
  };
  const renderHow = parent => {
    const s = surface('Cómo funciona', parent);
    const chain = el('div', undefined, 'portal-path');
    ['Funciones (catálogo)', 'Paquete', 'Funciones del cliente', 'Plan de cada persona', 'Lo que recibe la persona'].forEach((t, i) => { if (i) chain.append('→'); chain.append(el('span', t)); });
    s.append(chain);
    const ul = el('ul');
    ['Funciones: todo lo que Keeper sabe hacer. Unas son por persona (se aplican a cada persona) y otras del cliente (valen para todo el cliente).',
      'Paquete: una plantilla para vender. Al dar de alta o editar un cliente marca sus funciones de una vez; cambiar un paquete no cambia a los clientes que ya lo usan.',
      'Funciones del cliente: lo que compró (paquete + ajustes de la venta). Se eligen en Clientes → Funciones.',
      'Plan de cada persona: qué funciones de persona recibe. Cada cliente tiene un plan por defecto; una persona puede tener uno propio (en su ficha de Personas).',
      'Lo que recibe la persona = funciones del cliente ∩ su plan. Si el cliente no compró una función, ningún plan la da.']
      .forEach(t => ul.append(el('li', t, 'help')));
    s.append(ul);
    s.append(el('p', 'Ejemplo: el cliente compró Bloqueo de USB y Actividad; su plan por defecto da solo Actividad. Sus personas reciben Actividad; una persona con un plan propio que incluya Bloqueo de USB recibe las dos.', 'notice'));
  };
  // Funciones de un plan o paquete: el número y, al abrir, cada una con su nivel y si está pendiente de implementación.
  const featureList = codes => {
    const d = el('div', undefined, 'feature-detail');
    if (!codes.length) { d.append(el('strong', '0'), el('small', 'Sin funciones')); return d; }
    const det = el('details'); det.append(el('summary', `${plural(codes.length, 'función', 'funciones')}`));
    const ul = el('ul');
    [...codes].sort((a, b) => featureName(a).localeCompare(featureName(b), 'es')).forEach(c => {
      const f = catalog.find(x => x.code === c); const li = el('li', undefined, f?.pending ? 'pending' : ''); li.append(el('span', f?.pending ? `${featureName(c)} (pendiente de implementación)` : featureName(c)), ' ', badge(f?.level === 'client' ? 'Cliente' : f ? 'Persona' : 'Desconocida', f?.level === 'person' ? 'info' : ''));
      ul.append(li);
    });
    det.append(ul); d.append(det); return d;
  };
  const renderCatalog = parent => {
    const s = surface('Catálogo de funciones', parent);
    s.append(el('p', `Las ${catalog.length} funciones de Keeper. Las de persona son las que se eligen en los planes; las del cliente solo dependen de lo que compró.`, 'help'));
    table(s, 'Funciones', [
      ['Función', f => { const d = el('div'); d.append(el('strong', f.name)); if (f.pending) d.append(' ', badge(PENDING_LABEL, 'warn'), el('small', 'Se puede contratar, pero todavía no se aplica en los equipos ni en el panel.')); return d; }],
      ['Nivel', f => badge(f.level === 'person' ? 'Persona' : 'Cliente', f.level === 'person' ? 'info' : '')],
      ['Grupo', f => f.group], ['Qué hace', f => f.description || '—']], catalog,
    { filters: [['Nivel', f => f.level === 'person' ? 'Persona' : 'Cliente'], ['Grupo', f => f.group], ['Estado', f => f.pending ? PENDING_LABEL : 'Disponible']] });
  };
  const editButton = fn => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', fn); return b; };
  // Diferencias de funciones entre lo guardado y lo marcado (se agregan / se quitan / se conservan).
  const diff = (before, after) => ({ added: after.filter(f => !before.includes(f)), removed: before.filter(f => !after.includes(f)), kept: after.filter(f => before.includes(f)) });
  const nameList = codes => [...codes].sort((a, b) => featureName(a).localeCompare(featureName(b), 'es')).map(c => catalog.find(f => f.code === c)?.pending ? `${featureName(c)} (pendiente de implementación)` : featureName(c)).join(', ');
  // Revisión dentro del diálogo antes de guardar: el primer envío muestra el resumen; el segundo guarda. Cualquier
  // cambio en el formulario vuelve a pedir revisión.
  const reviewStep = (form, ok, body, label) => {
    const box = el('div', undefined, 'notice change-review'); box.setAttribute('role', 'status'); box.hidden = true; body.append(box);
    let reviewed = false;
    ok.textContent = label;
    const reset = () => { if (!reviewed) return; reviewed = false; box.hidden = true; ok.textContent = label; };
    form.addEventListener('input', reset); form.addEventListener('change', reset);
    return {
      get reviewed() { return reviewed; },
      show(lines) {
        box.replaceChildren(el('strong', 'Revisa el cambio antes de guardar'));
        const ul = el('ul'); lines.filter(Boolean).forEach(([text, tone]) => ul.append(el('li', text, tone || ''))); box.append(ul);
        box.hidden = false; reviewed = true; ok.textContent = 'Confirmar y guardar';
        box.scrollIntoView?.({ block: 'nearest' });
      },
    };
  };
  const changeLines = d => [
    d.added.length ? [`Se agregan (${d.added.length}): ${nameList(d.added)}.`, 'review-add'] : null,
    d.removed.length ? [`Se quitan (${d.removed.length}): ${nameList(d.removed)}.`, 'review-remove'] : null,
    [d.kept.length ? `Se conservan ${plural(d.kept.length, 'función', 'funciones')}.` : 'No se conserva ninguna función.'],
  ];
  const usageText = id => {
    const parts = usage.get(id) || [];
    return [parts.length ? parts.join(' · ') : '', unread.length ? `No disponible: ${unread.join(', ')}` : ''].filter(Boolean).join(' · ');
  };
  const renderPackages = parent => {
    const s = surface('Paquetes de funciones', parent);
    s.append(el('p', 'Atajos para vender: un paquete marca funciones de una vez. Cambiar un paquete no cambia a los clientes que ya lo usan.', 'help'));
    const add = el('button', 'Crear paquete'); add.type = 'button'; add.addEventListener('click', () => packageEditor(null)); s.append(add);
    if (!packages.length) { s.append(el('p', 'Aún no hay paquetes.', 'help')); return; }
    table(s, 'Paquetes', [['Paquete', p => p.name], ['Funciones', p => featureList(p.features)], ['Clientes', p => counted(p.tenants) ? String(p.tenants) : 'No disponible'], ['', p => editButton(() => packageEditor(p))]], packages);
  };
  const packageEditor = p => {
    const { dialog, form, body, ok, show } = dialogShell(p ? `Editar ${p.name}` : 'Crear paquete');
    dialog.classList.add('wide-dialog');
    const name = labeled(body, 'Nombre', el('input')); name.maxLength = 80; name.value = p?.name || '';
    const boxes = featureChecks(catalog, body, p?.features || []);
    const review = reviewStep(form, ok, body, p ? 'Revisar cambios' : 'Revisar y crear');
    form.addEventListener('submit', async ev => {
      ev.preventDefault(); if (!name.value.trim()) { show('Escribe el nombre.'); return; }
      const next = boxes.filter(b => b.checked).map(b => b.value);
      const d = diff(p?.features || [], next);
      if (!review.reviewed && (!p || d.added.length || d.removed.length)) {
        review.show([...changeLines(d),
          [p ? `No cambia a los clientes actuales${counted(p.tenants) ? ` (${plural(p.tenants, 'cliente lo usa', 'clientes lo usan')})` : ' (el número de clientes que lo usan no está disponible)'}: sus funciones siguen iguales. Solo se aplica al dar de alta o editar un cliente con este paquete.` : 'Es un paquete nuevo: no cambia a ningún cliente hasta que se elija al dar de alta o editar uno.'],
          d.added.some(c => catalog.find(f => f.code === c)?.pending) ? ['Las funciones pendientes de implementación se pueden vender, pero todavía no se aplican.', 'review-warn'] : null]);
        return;
      }
      ok.disabled = true;
      const payload = { name: name.value.trim(), features: next };
      try {
        if (p) await api('PATCH', `/feature-packages/${p.id}`, { tenant: PLATFORM_TENANT, body: payload, ifMatch: p.version }); else await api('POST', '/feature-packages', { tenant: PLATFORM_TENANT, body: payload });
        packages = (await api('GET', '/feature-packages', { tenant: PLATFORM_TENANT })).data; dialog.close(); render(); done();
      } catch (e) { show(e.problem?.detail === 'duplicate_name' ? 'Ya hay un paquete con ese nombre.' : e.status === 412 ? 'Alguien más cambió el paquete: recarga la página.' : e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  const renderPersonPlans = parent => {
    const s = surface('Planes por persona', parent);
    s.append(el('p', 'Qué funciones de persona recibe cada persona. Cada cliente elige un plan por defecto y las personas pueden tener uno propio. No hay cupos: el conteo de personas por plan sirve para facturar.', 'help'));
    if (unread.length) s.append(el('p', `No se pudo leer el uso por cliente de ${unread.join(', ')}: ahí se muestra «No disponible», no cero personas.`, 'notice'));
    const add = el('button', 'Crear plan'); add.type = 'button'; add.addEventListener('click', () => personPlanEditor(null)); s.append(add);
    if (!personPlans.length) { s.append(el('p', 'Aún no hay planes por persona.', 'help')); return; }
    table(s, 'Planes por persona', [['Plan', x => { const d = el('div'); d.append(el('strong', x.name)); if (!x.active) d.append(' ', badge('Inactivo', '')); if (x.badge_label) d.append(el('small', x.badge_label)); return d; }],
      ['Funciones', x => featureList(x.features)], ['Personas', x => counted(x.people) ? String(x.people) : 'No disponible'],
      ['Por cliente', x => usageText(x.id) || 'Ningún cliente'], ['', x => editButton(() => personPlanEditor(x))]], personPlans);
  };
  const personPlanEditor = p => {
    const { dialog, form, body, ok, show } = dialogShell(p ? `Editar ${p.name}` : 'Crear plan por persona');
    dialog.classList.add('wide-dialog');
    const name = labeled(body, 'Nombre', el('input')); name.maxLength = 80; name.value = p?.name || '';
    const badgeLabel = labeled(body, 'Etiqueta', el('input'), 'El texto corto que se muestra junto a la persona.'); badgeLabel.maxLength = 40; badgeLabel.value = p?.badge_label || '';
    body.append(el('p', 'Marca las funciones de persona que da este plan. Cada persona recibe solo las que además compró su cliente.', 'help'));
    const boxes = featureChecks(catalog, body, p?.features || [], { personOnly: true });
    const [activeBox] = checks(body, [['active', 'Plan activo']], !p || p.active ? ['active'] : []);
    const review = reviewStep(form, ok, body, p ? 'Revisar cambios' : 'Revisar y crear');
    form.addEventListener('submit', async ev => {
      ev.preventDefault(); if (!name.value.trim()) { show('Escribe el nombre.'); return; }
      const nextFeatures = boxes.filter(b => b.checked).map(b => b.value);
      const d = diff(p?.features || [], nextFeatures);
      const turnsOff = p && p.active && !activeBox.checked, turnsOn = p && !p.active && activeBox.checked;
      if (!review.reviewed && (!p || d.added.length || d.removed.length || turnsOff || turnsOn)) {
        const where = p ? usageText(p.id) : '';
        const people = !p ? 'Es un plan nuevo: nadie lo usa todavía.'
          : counted(p.people) ? `Afecta a ${plural(p.people, 'persona activa', 'personas activas')} que hoy tienen este plan (propio o por defecto de su cliente)${where ? `: ${where}` : ''}.`
          : `No disponible: no se pudo leer cuántas personas usan este plan${where ? ` (${where})` : ''}.`;
        review.show([...changeLines(d), [people, p && p.people > 0 && (d.removed.length || turnsOff) ? 'review-remove' : ''],
          p && p.people > 0 && d.removed.length ? ['Sus equipos dejan de aplicar lo que se quita en la próxima compilación.'] : null,
          turnsOff ? ['Al desactivarlo, quien lo tiene como plan propio pasa al plan por defecto de su cliente; en los clientes donde es el plan por defecto, las personas sin plan propio quedan sin plan y sus equipos no reciben controles de persona.', 'review-remove'] : null,
          turnsOn ? ['Al activarlo, quienes lo tienen asignado vuelven a recibir sus funciones.'] : null,
          ['Cada persona recibe solo las funciones que además compró su cliente.']]);
        return;
      }
      ok.disabled = true;
      const payload = { name: name.value.trim(), badge_label: badgeLabel.value.trim(), features: nextFeatures, active: activeBox.checked };
      try {
        if (p) await api('PATCH', `/person-plans/${p.id}`, { tenant: PLATFORM_TENANT, body: payload, ifMatch: p.version }); else await api('POST', '/person-plans', { tenant: PLATFORM_TENANT, body: payload });
        personPlans = (await api('GET', '/person-plans', { tenant: PLATFORM_TENANT })).data; dialog.close(); await refresh();
      } catch (e) { show(e.problem?.detail === 'duplicate_name' ? 'Ya hay un plan con ese nombre.' : e.status === 412 ? 'Alguien más cambió el plan: recarga la página.' : e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  render();
}

// ---- Auditoria ------------------------------------------------------------------------------------------------------
// Todas las acciones auditables (operaciones del contrato y eventos automaticos), en palabras. auditAction() tiene
// un respaldo que traduce verbo + objeto, para que una accion nueva nunca salga en ingles tecnico.
const AUDIT_ACTIONS = {
  setDeviceLost: 'Cambió el estado de pérdida del equipo', setSiteLocation: 'Configuró reconocimiento de sede',
  'location.out_of_hours_read': 'Consultó ubicación fuera de horario', 'screenshot.viewed': 'Abrió un pantallazo', 'location.lost_opened': 'Marcó equipo perdido o robado',
  'location.lost_closed': 'Cerró caso de pérdida', 'location.site_updated': 'Configuró reconocimiento de sede',
  putScheduleSettings: 'Cambió el margen de puntualidad y horario predeterminado', refreshUserSource: 'Actualizó una persona desde su origen', setUserPortalAccess: 'Cambió el acceso al Portal',
  reviewDualJobAlert: 'Marcar alerta revisada',
  reviewSuspiciousDetection: 'Marcó revisada una detección de app sospechosa', markNotificationsSeen: 'Abrió las notificaciones',
  setTenantUnlockPin: 'Cambió el PIN de desbloqueo local',
  revealTenantUnlockPin: 'Consultó el PIN de desbloqueo local',
  'unlock_pin.changed': 'Cambió el PIN de desbloqueo local',
  'unlock_pin.revealed': 'Consultó el PIN de desbloqueo local',
  'device.local_unlock_reported': 'Reportó un desbloqueo local con PIN',
  setTenantWindowsSecurity: 'Cambió Smart App Control de los equipos', 'windows_security.changed': 'Cambió Smart App Control de los equipos',
  'admin.login': 'Inició sesión en el panel', 'admin.logout': 'Cerró sesión', 'admin.reauthenticated': 'Confirmó su contraseña', 'admin.password_changed': 'Cambió su contraseña',
  'portal.login': 'Inició sesión en el Portal', 'portal.logout': 'Cerró sesión en el Portal', 'portal.password_changed': 'Cambió su contraseña desde el Portal', 'portal.refresh_reused': 'Se cerró una sesión del Portal por reutilizar su token',
  portalLogin: 'Inició sesión en el Portal', portalRefresh: 'Renovó su sesión del Portal', portalLogout: 'Cerró sesión en el Portal', portalChangePassword: 'Cambió su contraseña desde el Portal',
  createPortalOrigin: 'Autorizó una dirección del Portal', deletePortalOrigin: 'Quitó una dirección del Portal',
  adminLogin: 'Inició sesión en el panel', adminLogout: 'Cerró sesión', adminReauth: 'Confirmó su contraseña', changeAdminPassword: 'Cambió su contraseña',
  'device.enrolled': 'Equipo registrado', 'device.created': 'Equipo creado', 'device.login': 'El equipo se conectó', 'device.session_renewed': 'El equipo renovó su sesión',
  'device.status_changed': 'Cambió el estado del equipo', 'device.key_recovered': 'Se recuperó la llave de un equipo',
  'security.reported': 'El equipo reportó su seguridad', 'policy.compiled': 'Se recalculó la política de un equipo', 'policy.changed': 'Cambió la política de un equipo',
  'policy.conflict': 'Conflicto entre reglas', 'command.result': 'El equipo respondió un comando', 'command.completed': 'El equipo terminó un comando',
  'hardening.settings.set': 'Cambió la seguridad de cuentas de Windows', 'hardening.command.harden': 'Endureció un equipo', 'hardening.command.unharden': 'Revirtió el endurecimiento',
  'hardening.password.reveal': 'Vio la contraseña de administrador local',
  'migration.authorization_issued': 'Autorizó una migración desde K3', 'migration.escrow_persisted': 'Guardó la llave de migración', 'migration.escrow_recovered': 'Recuperó la llave de migración',
  'migration.escrow_verified': 'Verificó la llave de migración', 'migration.phase_reported': 'El equipo reportó su avance de migración',
  approveEnrollmentRequest: 'Aprobó un equipo nuevo', rejectEnrollmentRequest: 'Rechazó un equipo nuevo', requestEnrollment: 'Un equipo pidió registrarse', createEnrollment: 'Autorizó un equipo',
  createEnrollmentKey: 'Creó una clave de registro de equipos', downloadInstaller: 'Descargó el instalador con clave nueva', revokeEnrollmentKey: 'Revocó una clave de registro', putEnrollmentSettings: 'Cambió los ajustes de registro de equipos',
  createExpectedDevice: 'Agregó un equipo esperado', importExpectedDevices: 'Importó equipos esperados', externalImportExpectedDevices: 'Otro sistema cargó equipos esperados', cancelExpectedDevice: 'Canceló un equipo esperado',
  assignDevice: 'Asignó un equipo a una persona', transferDevice: 'Transfirió un equipo', patchDevice: 'Editó un equipo', createDeviceCommand: 'Envió un comando a un equipo', cancelDeviceCommand: 'Canceló un comando de un equipo',
  createHardeningCommand: 'Envió un endurecimiento a un equipo', setTenantHardening: 'Cambió la seguridad de cuentas de Windows', revealTenantHardening: 'Vio la contraseña de administrador local',
  reportHardening: 'El equipo reportó su endurecimiento', reportSecurity: 'El equipo reportó su seguridad', uploadScreenshot: 'El equipo subió un pantallazo', reportCommandResult: 'El equipo respondió un comando',
  deviceLogin: 'El equipo se conectó', deviceChallenge: 'El equipo pidió conectarse', syncDevice: 'El equipo se sincronizó', ingestEpisodes: 'El equipo envió actividad', ingestLogs: 'El equipo envió registros',
  createCheckIn: 'Se registró una entrada', externalCheckInsBatch: 'El sistema de puertas envió entradas',
  createUser: 'Creó una persona', patchUser: 'Editó una persona', batchUpdateUsers: 'Editó personas en lote',setUserAccess: 'Cambió el acceso de una persona', setSubscription: 'Cambió el plan de una persona',
  createPanelAccount: 'Creó una cuenta del panel', patchPanelAccount: 'Cambió una cuenta del panel', resetPanelAccountPassword: 'Restableció una contraseña',
  createRole: 'Creó un rol', patchRole: 'Editó un rol', patchPermission: 'Editó un permiso', setRbacGate: 'Cambió quién gestiona los roles del cliente',
  createRoleRule: 'Creó una asignación automática', patchRoleRule: 'Editó una asignación automática', putMonitoringExclusions: 'Cambió los cargos que no se monitorean',
  createOrgUnit: 'Creó una unidad', patchOrgUnit: 'Editó una unidad', deleteOrgUnit: 'Eliminó una unidad', createSchedule: 'Creó un horario', putSchedule: 'Editó un horario',
  createHoliday: 'Agregó un festivo', createHolidayCalendar: 'Creó un calendario de festivos', putHolidayCalendar: 'Editó un calendario de festivos', assignHolidayCalendar: 'Asignó un calendario de festivos a personas', putHoliday: 'Editó un festivo', deleteHoliday: 'Quitó un festivo', createHolidaySociety: 'Creó una sociedad', putHolidaySociety: 'Editó una sociedad', deleteHolidaySociety: 'Quitó una sociedad',
  createAbsence: 'Registró una ausencia', patchAbsence: 'Editó una ausencia', createPowerSchedule: 'Creó un apagado programado', patchPowerSchedule: 'Editó un apagado programado', deletePowerSchedule: 'Eliminó un apagado programado', createDoor: 'Registró una puerta', patchDoor: 'Editó una puerta',
  createPolicy: 'Creó una regla de equipos', patchPolicy: 'Editó una regla de equipos', createTier: 'Creó un plan', patchTier: 'Editó un plan',
  createSuspiciousApp: 'Agregó una app a vigilar', putSuspiciousApp: 'Editó una app vigilada', deleteSuspiciousApp: 'Dejó de vigilar una app', putInstallCoverage: 'Editó la cobertura de una persona',
  putAppClassification: 'Clasificó una aplicación', createAppClassificationOverride: 'Creó una excepción de clasificación', deleteAppClassificationOverride: 'Quitó una excepción de clasificación', createAppSite: 'Agregó un sitio reconocible',
  createTenant: 'Dio de alta un cliente', provisionTenant: 'Dio de alta un cliente con su primer administrador (asistente)', createFeaturePackage: 'Creó un paquete de funciones', patchFeaturePackage: 'Editó un paquete de funciones', createPersonPlan: 'Creó un plan por persona', patchPersonPlan: 'Editó un plan por persona', setUserPlan: 'Cambió el plan de una persona', putTenantFeatures: 'Cambió las funciones contratadas de un cliente',patchTenant: 'Editó un cliente', purgeTenant: 'Eliminó un cliente definitivamente', uploadTenantLogo: 'Cambió el logo del cliente', putPanelSettings: 'Cambió los ajustes del panel',
  createCompanyGroup: 'Creó un grupo empresarial', patchCompanyGroup: 'Editó un grupo empresarial', deleteCompanyGroup: 'Eliminó un grupo empresarial',
  createDataSource: 'Conectó una fuente de datos', patchDataSource: 'Editó una fuente de datos', deleteDataSource: 'Eliminó una fuente de datos', putDataDomains: 'Cambió quién manda en cada dato', runDataSource: 'Sincronizó una fuente',
  approveSyncRun: 'Aprobó una sincronización bloqueada', resolveSyncItem: 'Resolvió un pendiente de sincronización', resolveMatchedSyncItems: 'Vinculó un pendiente de nombres iguales en lote',
  createIntegration: 'Creó una integración', revokeIntegration: 'Revocó una integración', rotateIntegration: 'Cambió la clave de una integración', issueExternalToken: 'Una integración pidió acceso',
  createWebhook: 'Creó un aviso automático (webhook)', deleteWebhook: 'Quitó un aviso automático (webhook)',
  registerRelease: 'Registró una versión del agente', deployRelease: 'Desplegó una versión del agente',
  registerRelocation: 'Registró una mudanza de servidor', setRelocationEnforcement: 'Cambió el modo mudado de una mudanza de servidor',
  'relocation.registered': 'Registró una mudanza de servidor', 'relocation.enforced': 'Activó el modo mudado (los equipos deben irse al servidor nuevo)', 'relocation.released': 'Quitó el modo mudado',
  issueMigrationAuthorization: 'Autorizó una migración desde K3', validateMigrationAuthorization: 'Validó una autorización de migración', setDeviceMigration: 'Cambió la migración de un equipo',
  persistDeviceEscrow: 'Guardó la llave de migración', recoverDeviceEscrow: 'Recuperó la llave de migración', verifyDeviceEscrow: 'Verificó la llave de migración',
  // Puesta en marcha guardada (piloto, revisiones y cierre): etiquetas de onboarding.js.
  ...ONBOARDING_AUDIT,
};
const AUDIT_VERBS = { create: 'Creó', put: 'Editó', patch: 'Editó', delete: 'Quitó', set: 'Cambió', approve: 'Aprobó', reject: 'Rechazó', revoke: 'Revocó', register: 'Registró', deploy: 'Desplegó', upload: 'Subió', run: 'Ejecutó', resolve: 'Resolvió', import: 'Importó' };
const auditAction = a => AUDIT_ACTIONS[a] || (() => {
  const m = String(a).match(/^([a-z]+)([A-Z].*)$/);
  return m && AUDIT_VERBS[m[1]] ? `${AUDIT_VERBS[m[1]]} ${m[2].replace(/([A-Z])/g, ' $1').trim().toLowerCase()}` : String(a).replace(/[._]/g, ' ');
})();
const AUDIT_FIELDS = {
  name: 'nombre', display_name: 'nombre', email: 'correo', document: 'cédula', timezone: 'zona horaria', branding: 'marca', permissions: 'permisos', scope: 'alcance', active: 'activo',
  enabled: 'activa', status: 'estado', days: 'días', start_local: 'hora de entrada', end_local: 'hora de salida', lunch_start_local: 'inicio de almuerzo', lunch_end_local: 'fin de almuerzo',
  day_hours: 'horas por día', firm_id: 'firma', site_id: 'sede', area_id: 'área', position_id: 'cargo', schedule_id: 'horario', reports_to_user_id: 'jefe', monitoring_override: 'monitoreo',
  access: 'acceso', kind: 'tipo', user_id: 'persona', group_id: 'grupo', group_access: 'accesos en el grupo', password: 'contraseña', session: 'sesión', reauthentication: 'confirmación de contraseña',
  rules: 'reglas', target_type: 'a quién aplica', target_id: 'a quién aplica', entitlements: 'módulos', badge_label: 'descripción', category: 'clasificación', key: 'aplicación', label: 'etiqueta',
  pattern: 'texto a reconocer', app_pattern: 'texto a vigilar', description: 'descripción', day: 'fecha', society_ids: 'sociedades', counts_for_presence: 'cuenta para presencia', source_ref: 'referencia',
  base_url: 'dirección', company: 'empresa en la fuente', token: 'clave', mode: 'modo', interval_minutes: 'frecuencia', domains: 'dominios', approve: 'decisión', rows: 'filas', parent_id: 'depende de',
  note: 'nota', starts_at: 'desde', ends_at: 'hasta', all_day: 'día completo', install_coverage_heartbeat_days: 'días sin conexión', raw_days: 'retención del detalle', aggregate_months: 'retención de resúmenes',
  log_days: 'retención de registros', retention_enforce: 'aplicar la retención', archived: 'archivada', country_code: 'país', company_id: 'empresa interna', holiday_calendar_id: 'calendario de festivos', calendar_id: 'calendario', is_default: 'por defecto', user_ids: 'personas', tenant_ids: 'clientes', position_ids: 'cargos', condition_kind: 'condición', confirm_sensitive: 'confirmación', assignable_by_rule: 'asignable por regla',
  shared_password: 'contraseña compartida', admin_name: 'usuario administrador', action: 'acción', reason: 'motivo', ring: 'anillo', percentage: 'porcentaje', version: 'versión',
  sequence: 'secuencia', from_base: 'servidor de origen', to_base: 'servidor de destino', tenants: 'empresas', exclude_devices: 'equipos excluidos', enforced_at: 'modo mudado',
};
const auditFields = list => (list || []).map(f => AUDIT_FIELDS[f] || String(f).replace(/^branding\./, 'marca: ').replace(/_/g, ' ')).filter((v, i, a) => a.indexOf(v) === i).join(', ');
const ACTOR = { admin: 'Persona', device: 'Equipo', integration: 'Integración', system: 'Keeper' };
async function auditPage() {
  const day = o => new Date(Date.now() + o * 864e5).toISOString().slice(0, 10);
  const bar = el('form', undefined, 'toolbar'); $('page-content').append(bar);
  const from = labeled(bar, 'Desde', el('input')); from.type = 'date'; from.value = day(-7);
  const to = labeled(bar, 'Hasta (incluido)', el('input')); to.type = 'date'; to.value = day(0);
  const who = el('select'); [['admin', 'Solo acciones de personas'], ['', 'Todo (incluye lo automático de los equipos)']].forEach(([v, t]) => who.append(new Option(t, v))); labeled(bar, 'Mostrar', who);
  const go = el('button', 'Consultar', 'primary'); go.type = 'submit'; bar.append(go);
  const out = el('div'); $('page-content').append(out);
  const load = async () => {
    out.replaceChildren(el('p', 'Consultando…', 'help'));
    const next = new Date(`${to.value}T00:00:00`); next.setDate(next.getDate() + 1);
    const qs = new URLSearchParams({ from: from.value, to: next.toISOString().slice(0, 10) }); if (who.value) qs.set('actor_type', who.value);
    const rows = await allPages(`/audit?${qs}`);
    out.replaceChildren();
    const s = surface(`Qué pasó (${rows.length})`, out);
    if (!rows.length) { empty(s, 'Sin registros', 'No hay acciones en ese período.'); return; }
    table(s, 'Auditoría', [['Cuándo', r => when(r.at)], ['Quién', r => { const d = el('div'); d.append(el('strong', r.actor_name || '—'), el('small', ACTOR[r.actor_type] || r.actor_type)); return d; }],
      ['Qué hizo', r => auditAction(r.action)], ['Sobre qué', r => r.resource_name || '—'],
      ['Resultado', r => badge(r.outcome === 'allowed' ? 'Hecho' : r.outcome === 'denied' ? 'Denegado' : 'Falló', r.outcome === 'allowed' ? 'good' : 'bad')],
      ['Qué cambió', r => auditFields(r.changed_fields) || '—']], rows,
      { filters: [['Quién', r => r.actor_name || '—'], ['Qué hizo', r => auditAction(r.action)]] });
  };
  bar.addEventListener('submit', ev => { ev.preventDefault(); load().then(done, fail); });
  await load();
}

// ---- Logs de los equipos --------------------------------------------------------------------------------------------
const LOG_CODES = {
  local_unlock: 'Equipo desbloqueado con el PIN local',
  smart_app_control_disabled: 'Smart App Control desactivado (aplica al reiniciar)', smart_app_control_disable_failed: 'No se pudo desactivar Smart App Control',
  update_launch_failed: 'Windows no dejó arrancar el instalador de la actualización', update_apply_stalled: 'La actualización no terminó; se reintentará',
  relocated: 'El equipo se mudó a este servidor (orden firmada); el detalle es el servidor nuevo', relocation_failed: 'No se pudo usar el servidor nuevo; sigue en el actual y reintenta cada 15 min (el motivo va en Detalle)',
  relocation_rejected: 'El equipo ignoró una orden de mudanza que no cumple las reglas (firma, destino, empresa o vigencia; el motivo va en Detalle)', device_relocated: 'El servidor anterior avisó que este equipo ya se mudó',
  legacy_k3_running: 'Keeper 3 (K3) está abierto en el equipo', legacy_k3_autostart: 'Keeper 3 (K3) arranca al iniciar sesión', legacy_k3_gone: 'Keeper 3 (K3) ya no corre ni arranca',
  simulated_input: 'Entrada simulada: Windows registra uso sin teclado ni ratón físicos (jiggler o control remoto); cuenta como inactivo', simulated_input_end: 'Terminó la entrada simulada', session_log_rejected: 'El agente descartó un aviso no permitido de la sesión del usuario (el código va en Error)', outbox_item_rejected: 'Un dato del equipo fue rechazado y apartado (el servidor no lo aceptó; queda guardado en el equipo y el resto se sigue enviando; el campo y la regla van en Detalle)', physical_input_unavailable: 'No se pudo leer el teclado/ratón físico; la actividad se mide como antes (puede contar entrada simulada)',
  capture_gap: 'El equipo estuvo suspendido o sin medir unos segundos (normal al dormir o bloquear)', applied: 'Regla aplicada en el equipo', degraded: 'Algún control no está funcionando del todo',
  package_verified: 'Versión nueva descargada y verificada', update_applying: 'Instalando versión nueva', first_login: 'Primer inicio de sesión del día',
  time_resynced: 'Hora de Windows corregida con el servidor de hora (los segundos corregidos van en Detalle)',
  time_settings_applied: 'Hora automática activada en el equipo (lo ajustado va en Detalle; los agentes anteriores a 4.0.28 también activaban la zona automática)',
  time_settings_restored: 'Alguien desactivó la hora automática; el agente la volvió a poner (lo repuesto va en Detalle). Desde 4.0.28 la zona horaria es libre',
  time_change_locked: 'Cambio manual de la hora bloqueado: solo Windows y Keeper pueden cambiarla (la zona horaria sigue libre)',
  time_change_unlocked: 'Cambio manual de la hora desbloqueado: los administradores del equipo vuelven a poder cambiarla',
  time_change_lock_failed: 'No se pudo bloquear o desbloquear el cambio manual de la hora (el motivo va en Detalle)',
  time_resync_failed: 'No se pudo corregir la hora de Windows (sin acceso al servidor de hora o desfase demasiado grande); se reintenta cada 15 min',
  time_settings_failed: 'No se pudo dejar la hora automática en el equipo (el paso que falló va en Detalle)',
  time_set_from_server: 'El servidor de hora no corrigió el reloj: el agente puso la hora del equipo con la del servidor de Keeper (los segundos corregidos van en Detalle)',
  time_set_from_server_failed: 'No se pudo poner la hora del equipo con la del servidor de Keeper (el motivo va en Detalle)',
  restore_point_created: 'Punto de restauración creado', failed: 'Falló', unsupported_rule: 'El equipo no soporta una regla', conflicting_rules: 'Reglas en conflicto',
};
async function logsPage() {
  const devices = (await optional(allPages(`/tenants/${tenant}/devices`))) || [];
  const day = o => new Date(Date.now() + o * 864e5).toISOString().slice(0, 10);
  const bar = el('form', undefined, 'toolbar'); $('page-content').append(bar);
  const dev = el('select'); dev.append(new Option('Todos los equipos', '')); devices.sort((a, b) => a.hostname.localeCompare(b.hostname)).forEach(d => dev.append(new Option(d.hostname, d.id))); labeled(bar, 'Equipo', dev);
  const level = el('select'); [['', 'Todos'], ['error', 'Errores'], ['warn', 'Advertencias'], ['info', 'Información']].forEach(([v, t]) => level.append(new Option(t, v))); labeled(bar, 'Nivel', level);
  const comp = el('select'); comp.append(new Option('Todos', '')); Object.entries(LOG_COMPONENTS).forEach(([v, t]) => comp.append(new Option(t, v))); labeled(bar, 'Parte del agente', comp);
  const since = labeled(bar, 'Desde', el('input')); since.type = 'date'; since.value = day(-7);
  const go = el('button', 'Consultar', 'primary'); go.type = 'submit'; bar.append(go);
  const out = el('div'); $('page-content').append(out);
  let rows = [], offset = 0, more = false;
  const fetchPage = async () => {
    const qs = new URLSearchParams({ limit: 100, offset }); if (dev.value) qs.set('device_id', dev.value); if (level.value) qs.set('level', level.value); if (comp.value) qs.set('component', comp.value); if (since.value) qs.set('since', since.value);
    const r = await api('GET', `/audit/client-logs?${qs}`); rows = [...rows, ...r.data]; more = r.next_offset !== null; offset = r.next_offset ?? offset;
  };
  const render = () => {
    out.replaceChildren();
    const s = surface(`Registros técnicos de los equipos (${rows.length}${more ? '+' : ''})`, out);
    s.append(el('p', 'Lo que reporta el agente de cada equipo. Los errores y advertencias son lo que conviene revisar; lo informativo es el día a día normal.', 'help'));
    if (!rows.length) { empty(s, 'Sin registros', 'No hay registros con esos filtros.'); return; }
    table(s, 'Logs', [['Cuándo', r => when(r.at)], ['Equipo', r => r.hostname], ['Nivel', r => badge(r.level === 'error' ? 'Error' : r.level === 'warn' ? 'Advertencia' : 'Info', r.level === 'error' ? 'bad' : r.level === 'warn' ? 'warn' : '')],
      ['Parte', r => LOG_COMPONENTS[r.component] || r.component], ['Qué pasó', r => LOG_CODES[r.code] || r.code], ['Detalle', r => codeNode(r.error_code)]], rows,
      { filters: [['Equipo', r => r.hostname], ['Parte', r => LOG_COMPONENTS[r.component] || r.component]] });
    if (more) { const b = el('button', 'Cargar 100 más'); b.type = 'button'; b.addEventListener('click', async () => { b.disabled = true; try { await fetchPage(); render(); } catch (e) { fail(e); } }); s.append(b); }
  };
  bar.addEventListener('submit', async ev => { ev.preventDefault(); rows = []; offset = 0; try { await fetchPage(); render(); done(); } catch (e) { fail(e); } });
  await fetchPage(); render();
}

// ---- Salud del servidor ---------------------------------------------------------------------------------------------
async function healthPage() {
  const h = await api('GET', '/tenants/server-health');
  // Trabajos programados: si alguno falló o está atrasado el aviso va primero, antes de cualquier otra cosa.
  const jobStates = { ok: ['Bien', 'good'], running: ['En curso', 'info'], failed: ['Falló', 'bad'], stale: ['Atrasado', 'bad'], never: ['Sin correr', 'bad'] };
  const bogota = v => v ? new Intl.DateTimeFormat('es-CO', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/Bogota' }).format(new Date(v)) + ' (hora de Bogotá)' : 'Nunca';
  const jobs = h.jobs || [], jobProblems = jobs.filter(j => ['failed', 'stale', 'never'].includes(j.status));
  const jobLine = j => j.status === 'failed' ? `${j.label}: falló` : j.status === 'never' ? `${j.label}: aún no se ha ejecutado` : `${j.label}: sin ejecutarse bien hace más de ${j.stale_after_minutes >= 120 ? Math.round(j.stale_after_minutes / 60) + ' horas' : j.stale_after_minutes + ' minutos'}`;
  if (jobProblems.length) {
    const alert = el('div', undefined, 'error-text'); alert.setAttribute('role', 'alert');
    alert.append(el('strong', jobProblems.length === 1 ? 'Un trabajo programado necesita atención' : `${jobProblems.length} trabajos programados necesitan atención`));
    for (const j of jobProblems) alert.append(el('p', jobLine(j) + (j.error_message ? ` · ${j.error_message}` : '')));
    $('page-content').append(alert);
  }
  if (jobs.length) {
    const js = surface('Trabajos programados');
    const jg = el('div', undefined, 'three'); js.append(jg);
    for (const j of jobs) {
      const [text, tone] = jobStates[j.status] || [j.status, 'warn'];
      const card = surface(j.label, jg); card.append(badge(text, tone), el('p', `Última corrida: ${bogota(j.last_started_at)}`));
      if (j.last_success_at && j.status !== 'ok') card.append(el('p', `Último éxito: ${bogota(j.last_success_at)}`));
      if (j.status === 'failed') card.append(el('p', `${j.error_class || 'Error'}${j.error_message ? `: ${j.error_message}` : ''}`, 'error-message'));
      card.append(el('p', `Corre ${j.schedule}. Se marca atrasado si pasa más de ${j.stale_after_minutes >= 120 ? Math.round(j.stale_after_minutes / 60) + ' horas' : j.stale_after_minutes + ' minutos'} sin terminar bien.`, 'help'));
    }
  }
  const calculation = surface('Estado del cálculo');
  calculation.append(el('p', `Estado: ${{ ok: 'Correcto', running: 'En curso', failed: 'Falló', never: 'Sin ejecución' }[h.cron_status] || h.cron_status} · Última ejecución: ${when(h.cron_last_run)}`));
  if (h.cron_last_error) calculation.append(el('p', h.cron_last_error, 'error-message'));
  const age = v => v ? (Date.now() - Date.parse(v)) / 60000 : Infinity;
  const checksList = [
    ['Cálculo de productividad', h.cron_status === 'ok' && age(h.cron_last_success) < 30, h.cron_last_success ? `Último cálculo correcto: ${when(h.cron_last_success)}` : 'Nunca se ha ejecutado', 'Corre cada 10 minutos. Si se detiene, los reportes dejan de actualizarse.'],
    ['Días por recalcular', h.pending_rollup_days < 40, `${h.pending_rollup_days} días en cola`, 'Se vacía sola; si crece sin parar, el cálculo no da abasto.'],
    ['Equipos reportando', age(h.last_sync) < 15, h.last_sync ? `Último contacto: ${when(h.last_sync)}` : 'Ningún equipo ha reportado', 'Si pasan más de 15 minutos sin contacto de ningún equipo, revisa la red o el servidor.'],
    ['Datos de actividad', age(h.last_ingest) < 60, h.last_ingest ? `Últimos datos: ${when(h.last_ingest)}` : 'Sin datos', 'Ventanas y aplicaciones que llegan de los equipos.'],
    ['Comandos pendientes', h.pending_commands < 50, `${h.pending_commands} comandos esperando a su equipo`, 'Bloquear, reiniciar o endurecer: se entregan cuando el equipo se conecta.'],
    ['Reglas por recalcular', h.pending_policy_compiles === 0, h.pending_policy_compiles ? 'Hay cambios de reglas sin aplicar' : 'Todo aplicado', 'Se aplican en segundos tras cada cambio.'],
  ];
  const ok = checksList.filter(c => c[1]).length;
  kpis([['Estado general', ok === checksList.length ? 'Todo bien' : `${checksList.length - ok} por revisar`], ['Versión del cálculo', h.calculation_version], ['Base de datos', h.database_version], ['Plataforma', h.version]]);
  const s = surface('Revisión');
  const grid = el('div', undefined, 'three'); s.append(grid);
  for (const [name, good, detail, help] of checksList) {
    const card = surface(name, grid); card.append(badge(good ? 'Bien' : 'Revisar', good ? 'good' : 'warn'), el('p', detail), el('p', help, 'help'));
  }
}

// ---- Portal: direcciones autorizadas --------------------------------------------------------------------------------
// El Portal (app aparte) usa /portal/v1 desde el navegador: solo estas direcciones reciben CORS, exactas y sin comodines.
async function portalOriginsPage() {
  let origins = (await api('GET', '/admin/portal-origins', { tenant: PLATFORM_TENANT })).data;
  const s = surface('Direcciones autorizadas');
  s.append(el('p', 'El Portal es la aplicación web donde supervisores y gerentes ven a su gente. El navegador solo le deja leer los datos de Keeper si su dirección está en esta lista. Agrega cada dirección exacta: la del Portal y, si hace falta, la de vista previa.', 'help'));
  const form = el('form', undefined, 'toolbar'); form.noValidate = true;
  const input = labeled(form, 'Dirección', el('input'), 'Ejemplo: https://portal.azclegal.com — con https://, sin ruta, sin barra final y sin *. Para pruebas locales vale http://localhost:5173.');
  input.name = 'origin'; input.autocomplete = 'off'; input.maxLength = 255; input.placeholder = 'https://portal.empresa.com';
  const add = el('button', 'Agregar dirección', 'primary'); add.type = 'submit'; form.append(add);
  const problem = el('p', undefined, 'error-message'); problem.hidden = true; problem.setAttribute('role', 'alert');
  const list = el('div');
  s.append(form, problem, list);
  const say = text => { problem.textContent = text || ''; problem.hidden = !text; };
  const render = () => {
    list.replaceChildren();
    if (!origins.length) { empty(list, 'Sin direcciones', 'Nadie puede usar el Portal desde el navegador hasta que agregues su dirección.'); return; }
    const ul = el('ul', undefined, 'plain-list');
    for (const o of origins) {
      const li = el('li'); li.append(el('code', o.origin), ' ');
      const rm = el('button', 'Quitar'); rm.type = 'button';
      rm.addEventListener('click', async () => {
        if (!window.confirm(`¿Quitar ${o.origin}? El Portal en esa dirección deja de poder leer datos de inmediato.`)) return;
        rm.disabled = true;
        try { await api('DELETE', `/admin/portal-origins/${o.id}`, { tenant: PLATFORM_TENANT }); origins = origins.filter(x => x.id !== o.id); render(); $('page-status').textContent = `${o.origin} quitada.`; }
        catch (e) { rm.disabled = false; say(errorMessage(e)); }
      });
      li.append(rm); ul.append(li);
    }
    list.append(ul);
  };
  form.addEventListener('submit', async ev => {
    ev.preventDefault(); say('');
    const value = input.value.trim().replace(/\/+$/, '');
    if (!value) { say('Escribe la dirección completa, por ejemplo https://portal.empresa.com.'); return; }
    add.disabled = true;
    try {
      const o = await api('POST', '/admin/portal-origins', { tenant: PLATFORM_TENANT, body: { origin: value } });
      origins = [...origins, o].sort((a, b) => a.origin.localeCompare(b.origin)); input.value = ''; render(); $('page-status').textContent = `${o.origin} autorizada.`;
    } catch (e) {
      say(e.status === 422 ? 'Dirección no válida: usa https://dominio (o http://localhost), sin ruta, sin barra final y sin *.' : e.status === 409 ? 'Esa dirección ya está autorizada.' : errorMessage(e));
    } finally { add.disabled = false; }
  });
  render();
}

// ---- Ajustes del panel ----------------------------------------------------------------------------------------------
// Última revisión nocturna de retención (config/retention-cron.php), en palabras: qué se borraría o qué se borró.
const plural = (n, one, many) => `${new Intl.NumberFormat('es-CO').format(n)} ${n === 1 ? one : many}`;
function retentionFound(run) {
  const parts = [];
  if (run.raw_rows) parts.push(`${plural(run.raw_days, 'día', 'días')} de actividad (${plural(run.raw_rows, 'registro', 'registros')})`);
  if (run.aggregate_rows) parts.push(`${plural(run.aggregate_days, 'día', 'días')} de resúmenes (${plural(run.aggregate_rows, 'registro', 'registros')})`);
  if (run.log_rows) parts.push(plural(run.log_rows, 'registro técnico', 'registros técnicos'));
  return parts.length > 1 ? `${parts.slice(0, -1).join(', ')} y ${parts.at(-1)}` : parts[0] || '';
}
function retentionRunText(run) {
  if (!run) return 'Última revisión: todavía ninguna. Se revisa cada noche.';
  const at = when(run.started_at); const found = retentionFound(run);
  const pending = run.complete ? '' : ' Quedó una parte pendiente; sigue la próxima noche.';
  const one = /^1 /.test(found) && !/, | y /.test(found);
  if (run.failed) return `Última revisión (${at}): no se pudo terminar; se intenta de nuevo la próxima noche.`;
  if (run.mode === 'dry_run') return found ? `Última revisión (${at}): ${one ? 'se borraría' : 'se borrarían'} ${found}. No se borró nada porque la retención no está aplicada.` : `Última revisión (${at}): no hay nada más viejo que estos plazos.`;
  return found ? `Última revisión (${at}): ${one ? 'se borró' : 'se borraron'} ${found}.${pending}` : `Última revisión (${at}): no había nada que borrar.${pending}`;
}
async function settingsPage() {
  const cfg = await api('GET', '/tenants/panel-settings');
  const s = surface('Conservación de datos y avisos');
  const form = el('form'); form.noValidate = true; s.append(form);
  // Revisión UX AJU-1: el aviso de Cobertura y la conservación de datos se ven por separado; reducir un plazo de
  // conservación no se guarda sin ver antes el efecto (Antes → Después).
  const group = (title, help) => { const fs = el('fieldset', undefined, 'perm-group settings-group'); fs.append(el('legend', title)); if (help) fs.append(el('p', help, 'help')); const g = el('div', undefined, 'form-grid'); fs.append(g); form.append(fs); return g; };
  const fields = [];
  const num = (grid, key, label, unit, value, min, max, help) => {
    const i = labeled(grid, label, el('input'), help); i.type = 'number'; i.min = min; i.max = max; i.value = value ?? ''; i.name = key;
    fields.push({ key, input: i, label, unit, before: value, min, max }); return i;
  };
  const alerts = group('Aviso de Cobertura', 'Solo cambia cuándo se avisa; no borra nada.');
  const heartbeat = num(alerts, 'install_coverage_heartbeat_days', 'Días sin conexión para alertar en Cobertura', 'días', cfg.install_coverage_heartbeat_days, 1, 90, 'Un equipo que no reporta en estos días aparece como "sin conexión reciente".');
  const keep = group('Conservación de datos', 'Cuánto tiempo se guarda cada tipo de dato. Reducir un plazo deja fuera del panel lo que quede más atrás.');
  const raw = num(keep, 'raw_days', 'Días que se guarda el detalle (ventanas, apps)', 'días', cfg.raw_days, 30, 3650, 'Después se borra el detalle y quedan solo los resúmenes.');
  const agg = num(keep, 'aggregate_months', 'Meses que se guardan los resúmenes', 'meses', cfg.aggregate_months, 1, 120, 'Productividad, presencia y reportes por día.');
  const logs = num(keep, 'log_days', 'Días que se guardan los registros técnicos', 'días', cfg.log_days, 1, 365, 'Lo que se ve en Logs de los equipos.');
  const retention = ['raw_days', 'aggregate_months', 'log_days'];
  // Retención aplicada (decisión del dueño 2026-10-07): apagada por defecto. Apagada, cada noche solo se cuenta lo que se
  // borraría; encendida, se borra de verdad. Encenderla pide confirmación y la contraseña del panel (403 reauth_required).
  const hasEnforce = typeof cfg.retention_enforce === 'boolean';
  let enforceBefore = cfg.retention_enforce === true;
  const enforce = el('input'); enforce.type = 'checkbox'; enforce.name = 'retention_enforce'; enforce.checked = enforceBefore;
  const lastRun = el('p', retentionRunText(cfg.retention_last_run), 'help retention-last-run'); lastRun.setAttribute('aria-live', 'polite');
  if (hasEnforce) {
    const box = el('label', undefined, 'check'); box.append(enforce, ' Aplicar la retención: borra de verdad los datos más viejos que estos plazos');
    keep.parentNode.append(box, el('p', 'Apagada, no se borra nada: cada noche solo se revisa cuánto se borraría. Encendida, cada noche se borra lo que quede fuera de los plazos (nunca lo de los días en que todavía pueden llegar datos atrasados de los equipos) y no se puede recuperar.', 'help'), lastRun);
  }
  const enforceChanged = () => hasEnforce && enforce.checked !== enforceBefore;
  // Lo que cambia respecto a lo guardado, siempre visible antes de guardar.
  const review = el('div', undefined, 'change-review settings-review'); review.setAttribute('aria-live', 'polite'); form.append(review);
  const changes = () => fields.filter(f => f.input.value !== '' && Number(f.input.value) !== Number(f.before));
  const drawReview = () => {
    const list = changes(); review.replaceChildren(); review.hidden = !list.length && !enforceChanged();
    if (review.hidden) return;
    review.append(el('strong', 'Cambios sin guardar'));
    const ul = el('ul');
    list.forEach(f => { const down = retention.includes(f.key) && Number(f.input.value) < Number(f.before); ul.append(el('li', `${f.label}: ${f.before} → ${f.input.value} ${f.unit}${down ? ' (reduce lo que se conserva)' : ''}`, down ? 'review-remove' : 'review-add')); });
    if (enforceChanged()) ul.append(enforce.checked ? el('li', 'Aplicar la retención: no → sí (cada noche borra de verdad lo que quede fuera de los plazos)', 'review-remove') : el('li', 'Aplicar la retención: sí → no (deja de borrar; solo revisa)', 'review-add'));
    review.append(ul);
  };
  form.addEventListener('input', drawReview); form.addEventListener('change', drawReview); drawReview();
  const save = el('button', 'Guardar ajustes', 'primary'); save.type = 'submit'; form.append(save);
  // Éxito como estado y error como alerta: un fallo no se lee como mensaje informativo (revisión UX AJU-2).
  const msg = el('p', '', 'help'); msg.setAttribute('role', 'status');
  const bad = el('p', '', 'error-text'); bad.setAttribute('role', 'alert'); bad.hidden = true; bad.id = 'settings-error'; form.append(msg, bad);
  // El error queda asociado al campo que lo causó (aria-invalid + aria-describedby) y ese campo recibe el foco.
  const clearInvalid = () => [...fields.map(f => f.input), enforce].forEach(i => { i.removeAttribute('aria-invalid'); i.removeAttribute('aria-describedby'); });
  const failOn = (text, input) => {
    bad.textContent = text; bad.hidden = false; msg.textContent = '';
    if (input) { input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-describedby', bad.id); input.focus(); }
  };
  form.addEventListener('submit', async ev => {
    ev.preventDefault(); msg.textContent = ''; bad.hidden = true; clearInvalid();
    const wrong = fields.find(f => f.input.value === '' || !Number.isInteger(Number(f.input.value)) || Number(f.input.value) < f.min || Number(f.input.value) > f.max);
    if (wrong) { failOn(`${wrong.label}: escribe un número entero entre ${wrong.min} y ${wrong.max}.`, wrong.input); return; }
    const reduced = changes().filter(f => retention.includes(f.key) && Number(f.input.value) < Number(f.before));
    const reducedLines = reduced.map(f => `${f.label}: antes ${f.before} ${f.unit}, después ${f.input.value} ${f.unit}.`);
    const enabling = hasEnforce && enforce.checked && !enforceBefore;
    // Mismo diálogo de confirmación (dialogs.js) para reducir plazos y para aplicar la retención; aplicarla lo incluye.
    if (enabling) {
      const run = cfg.retention_last_run; const found = run && !run.failed && run.mode === 'dry_run' ? retentionFound(run) : '';
      if (!await confirmBox({ title: 'Aplicar la retención', message: 'Desde esta noche se borrará de verdad lo que quede fuera de estos plazos:',
        details: [`Detalle de actividad (ventanas, apps): lo de hace más de ${raw.value} días.`, `Resúmenes: lo de hace más de ${agg.value} meses.`, `Registros técnicos: lo de hace más de ${logs.value} días.`,
          ...reducedLines, found ? `La última revisión (${when(run.started_at)}, con los plazos de entonces) encontró para borrar ${found}.` : null,
          'Lo borrado no se puede recuperar: ni apagando la retención ni ampliando los plazos.'],
        okText: 'Aplicar y guardar', danger: true })) return;
    } else if (reduced.length && !await confirmBox({ title: 'Reducir la conservación de datos', message: 'Vas a reducir cuánto tiempo se conservan estos datos:',
      details: [...reducedLines, !hasEnforce ? 'Desde que guardes, lo que quede fuera del nuevo plazo deja de verse en el panel y queda sujeto al borrado por retención. No cuentes con recuperarlo al volver a ampliar el plazo.'
        : enforce.checked ? 'Desde que guardes, lo que quede fuera del nuevo plazo deja de verse en el panel y se borra de verdad en la revisión de esta noche. No se puede recuperar al volver a ampliar el plazo.'
          : 'Desde que guardes, lo que quede fuera del nuevo plazo deja de verse en el panel. Como la retención no está aplicada, todavía no se borra: si vuelves a ampliar el plazo, vuelve a verse.'],
      okText: 'Reducir y guardar', danger: true })) return;
    save.disabled = true;
    try {
      const body = { install_coverage_heartbeat_days: Number(heartbeat.value), raw_days: Number(raw.value), aggregate_months: Number(agg.value), log_days: Number(logs.value), ...(hasEnforce ? { retention_enforce: enforce.checked } : {}) };
      const saved = await withReauth(() => api('PUT', '/tenants/panel-settings', { body }), 'Para aplicar la retención (borrar de verdad los datos viejos), confirma la contraseña con la que entras al panel.');
      if (saved === canceled) { failOn('No se guardó: para aplicar la retención hay que confirmar tu contraseña.', enforce); return; }
      fields.forEach(f => { f.before = Number(f.input.value); });
      if (hasEnforce) { enforceBefore = enforce.checked; if (saved && 'retention_last_run' in saved) { cfg.retention_last_run = saved.retention_last_run; lastRun.textContent = retentionRunText(saved.retention_last_run); } }
      drawReview();
      msg.textContent = 'Ajustes guardados.'; done();
    }
    catch (e) {
      if (e.problem?.detail === 'raw_days_below_late_arrival') failOn('El detalle no puede guardarse menos días que el plazo en que llegan datos atrasados de los equipos (30).', raw);
      else failOn(errorMessage(e), null);
    }
    finally { save.disabled = false; }
  });
  // R8: las tres tarjetas de Windows van bajo un encabezado «Seguridad de los equipos» (decisión Q6: será entrada propia
  // del cliente; la pantalla Resumen de protección es otra tarea). Cada tarjeta aparece solo si la cuenta puede usarla.
  const platform = !!readSession()?.is_platform_admin;
  const access = await loadAccess();
  // Cuenta de IT para endurecer equipos: ajuste de todo el cliente (permiso de endurecimiento con alcance cliente y
  // funcion contratada). Sin el, la tarjeta no aparece.
  const hardening = canConfigureHardening(await loadHardeningAccess()) ? await loadHardeningSettings(tenant) : null;
  const withPin = canConfigureUnlockPin(access), withSac = canConfigureWindowsSecurity(access);
  if (hardening || withPin || withSac) {
    const security = el('section', undefined, 'settings-security'); security.id = 'seguridad-de-los-equipos';
    security.setAttribute('aria-labelledby', 'seguridad-de-los-equipos-title');
    const title = el('h2', 'Seguridad de los equipos'); title.id = 'seguridad-de-los-equipos-title';
    security.append(title, el('p', 'Lo que Keeper deja configurado en Windows en todos los equipos de este cliente: la cuenta de administrador de IT, el PIN para desbloquear sin conexión y Smart App Control.', 'help'));
    $('page-content').append(security);
    const card = text => { const c = surface(text, security); const h = c.querySelector('h2'); h.replaceWith(el('h3', h.textContent)); return c; };
    if (hardening) {
      const settings = hardening;
      const hs = card('Seguridad de cuentas de Windows');
      const state = el('p'); hs.append(badge(settings.configured ? 'Configurada' : 'Sin configurar', settings.configured ? 'good' : 'warn'), state);
      state.textContent = hardeningSummary(settings);
      hs.append(el('p', 'La cuenta de IT es la administradora que queda en cada equipo endurecido. Sin su contraseña no se puede endurecer ningún equipo.', 'help'));
      const hmsg = el('p', '', 'help'); hmsg.setAttribute('role', 'status');
      const open = el('button', settings.configured ? 'Cambiar cuenta de IT' : 'Configurar cuenta de IT', settings.configured ? undefined : 'primary'); open.type = 'button';
      open.addEventListener('click', () => openHardeningSettings(tenant, { onSaved: saved => { state.textContent = hardeningSummary(saved); hs.querySelector('.badge').replaceWith(badge('Configurada', 'good')); open.textContent = 'Cambiar cuenta de IT'; open.className = ''; hmsg.textContent = 'Guardado.'; done(); } }));
      const actions = el('div', undefined, 'actions'); actions.append(open); hs.append(actions, hmsg);
    }
    if (withPin) await mountUnlockPin(card('PIN de desbloqueo local'), tenant);
    if (withSac) await mountWindowsSecurity(card('Smart App Control'), tenant);
  }
  // Atajos según el acceso de la cuenta (misma regla que el menú, nav-access.js): no se ofrece lo que daría «Sin permiso».
  // Clientes (marca) y Qué vendemos son de la plataforma. Si el acceso no se pudo leer se muestran y decide la API.
  const shortcuts = [['Horarios', '/horarios.php', 'schedules'], ['Festivos', '/festivos.php', 'holidays'], ['Clasificación de apps', '/clasificacion.php', 'classification'],
    ['Fuentes de datos (AZC One)', '/fuentes.php', 'sources']].filter(([, , key]) => !access || allowed(access, key));
  if (platform) { shortcuts.unshift(['Marca, logo y colores (Clientes)', '/empresas.php']); shortcuts.push(['Qué vendemos', '/planes.php']); }
  // Puesta en marcha: solo para quien puede verla (misma regla que el menú); sin acceso legible no se ofrece.
  if (access && canSeeOnboarding(access)) shortcuts.push(['Revisar configuración inicial', '/puesta-en-marcha.php']);
  const more = surface('Otros ajustes');
  if (shortcuts.length) {
    const ul = el('ul');
    shortcuts.forEach(([t, href]) => { const li = el('li'); const a = el('a', t); a.href = href; li.append(a); ul.append(li); });
    more.append(ul);
  } else more.append(el('p', 'Tu cuenta no tiene acceso a otras pantallas de ajustes.', 'help'));
  if (!platform) more.append(el('p', 'Marca, logo y colores: los gestiona la plataforma. Pide el cambio al administrador de AZC Keeper.', 'help'));
}

// ---- Festivos -------------------------------------------------------------------------------------------------------
// Festivos por calendario (uno por país o los que se quieran). Cada persona usa el calendario que se le asigne; si no
// tiene, el del país de su sede; si su sede no tiene país, el calendario por defecto (mismo orden que el servidor).
async function holidaysPage() {
  const [domains, sources] = await Promise.all([optional(api('GET', '/data-domains')), optional(api('GET', '/data-sources'))]);
  const ownerId = domains?.data?.find(d => d.domain === 'festivos')?.source_id || null;
  const owner = ownerId ? (sources?.data?.find(x => x.id === ownerId)?.name || 'una fuente externa') : null;
  const pageAll = async path => { const out = []; let next = 0; while (next !== null) { const r = await api('GET', `${path}${path.includes('?') ? '&' : '?'}limit=100&offset=${next}`); out.push(...r.data); next = r.next_offset; } return out; };
  let [calendars, list, users, org] = await Promise.all([pageAll('/schedules/holiday-calendars'), pageAll('/schedules/holidays'), optional(allPages('/users')), optional(allPages('/organization'))]);
  const n = names(org || []);
  const cname = id => calendars.find(c => c.id === id)?.name || 'Sin calendario';
  const fmt = d => new Intl.DateTimeFormat('es-CO', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(`${d}T00:00:00Z`));
  const today = new Date().toISOString().slice(0, 10);
  const siteCountry = u => org?.find(o => o.id === u.site_id)?.country_code || null;
  const effective = u => {
    const active = calendars.filter(c => c.active);
    const own = active.find(c => c.id === u.holiday_calendar_id); if (own) return [own, 'asignado'];
    const country = siteCountry(u);
    const byCountry = country && active.filter(c => c.country_code === country).sort((a, b) => (b.is_default - a.is_default) || a.name.localeCompare(b.name, 'es'))[0];
    if (byCountry) return [byCountry, 'por el país de su sede'];
    const fallback = active.find(c => c.is_default); return fallback ? [fallback, 'por defecto'] : [null, 'sin festivos'];
  };
  const reload = async () => { [calendars, list, users] = await Promise.all([pageAll('/schedules/holiday-calendars'), pageAll('/schedules/holidays'), optional(allPages('/users'))]); render(); done(); };
  const link = (text, fn) => { const b = el('button', text, 'link-button'); b.type = 'button'; b.addEventListener('click', fn); return b; };
  const usersOf = x => users ? users.filter(u => u.status === 'active' && effective(u)[0]?.id === x.id).length : null;
  // Revisión UX M9 / CAL-1: los festivos se ven de un calendario y un año a la vez (elegidos al entrar: el calendario
  // por defecto y el año actual) y los calendarios con sus asignaciones van en otra pestaña.
  let pickedCalendar = null, pickedYear = today.slice(0, 4);
  const currentCalendar = () => calendars.find(c => c.id === pickedCalendar)
    || calendars.find(c => c.is_default && c.active) || calendars.find(c => c.active) || calendars[0] || null;
  const render = (tab = null) => {
    $('page-content').replaceChildren();
    $('page-action').textContent = calendars.length ? 'Agregar festivo' : 'Crear calendario';
    const upcoming = list.filter(h => h.day >= today).sort((a, b) => a.day.localeCompare(b.day));
    kpis([['Calendarios', String(calendars.filter(c => c.active).length)], ['Festivos este año', String(list.filter(h => h.day.startsWith(today.slice(0, 4))).length)],
      ['Próximo festivo', upcoming[0] ? upcoming[0].name : 'Ninguno', upcoming[0] ? `${fmt(upcoming[0].day)} · ${cname(upcoming[0].calendar_id)}` : '']]);
    if (!calendars.length) {
      const c = surface('Calendarios');
      c.append(el('p', 'Cada persona usa el calendario que se le asigne (o en su ficha de Personas). Si no tiene uno, usa el del país de su sede; si su sede no tiene país, el calendario por defecto. En un festivo la persona no tiene jornada: no cuenta como ausencia ni tardanza.', 'help'));
      if (owner) c.append(el('p', `Los festivos llegan de ${owner}.`, 'notice'));
      empty(c, 'Sin calendarios', owner ? `Los calendarios llegan de ${owner}.` : 'Crea un calendario y después agrega sus festivos. Lo normal es uno por país (Colombia, Estados Unidos, Honduras…).');
      if (!owner) { const add = el('button', 'Crear calendario', 'primary'); add.type = 'button'; add.addEventListener('click', () => calendarEditor(null)); c.querySelector('.empty').append(add); }
      return;
    }
    const { panels } = tabSet($('page-content'), { id: 'holidays', label: 'Festivos y calendarios', initial: tab,
      tabs: [['festivos', 'Festivos', null], ['calendarios', 'Calendarios y asignaciones', calendars.length]] });
    renderDays(panels.festivos); renderCalendars(panels.calendarios);
  };
  const renderDays = parent => {
    const cal = currentCalendar(); pickedCalendar = cal.id;
    const s = surface('Festivos', parent);
    if (owner) s.append(el('p', `Los festivos llegan de ${owner}: aquí solo se consultan.`, 'notice'));
    const bar = el('div', undefined, 'toolbar calendar-pick'); s.append(bar);
    const calSel = el('select'); calendars.forEach(c => calSel.append(new Option(c.active ? c.name : `${c.name} (inactivo)`, c.id))); calSel.value = cal.id; labeled(bar, 'Calendario', calSel);
    const own = list.filter(h => h.calendar_id === cal.id);
    const years = [...new Set([today.slice(0, 4), String(Number(today.slice(0, 4)) + 1), ...own.map(h => h.day.slice(0, 4))])].sort();
    if (!years.includes(pickedYear)) pickedYear = today.slice(0, 4);
    const yearSel = el('select'); years.forEach(y => yearSel.append(new Option(y, y))); yearSel.value = pickedYear; labeled(bar, 'Año', yearSel);
    calSel.addEventListener('change', () => { pickedCalendar = calSel.value; render('festivos'); $('holidays-panel-festivos').querySelector('select')?.focus(); });
    yearSel.addEventListener('change', () => { pickedYear = yearSel.value; render('festivos'); $('holidays-panel-festivos').querySelectorAll('select')[1]?.focus(); });
    // Qué es este calendario y a quién aplica, antes de agregar nada.
    const facts = el('p', undefined, 'calendar-facts');
    const n2 = usersOf(cal);
    facts.append(el('strong', cal.name), ` · ${cal.country_code ? `por país de sede: ${countryName(cal.country_code)}` : 'especial: se asigna a mano'}`,
      cal.is_default ? ' · por defecto' : '', cal.active ? '' : ' · inactivo (no se aplica)', n2 === null ? '' : ` · lo usan ${n2 === 1 ? '1 persona activa' : `${n2} personas activas`}`);
    s.append(facts);
    const next = own.filter(h => h.day >= today).sort((a, b) => a.day.localeCompare(b.day))[0];
    s.append(el('p', next ? `Próximo festivo en ${cal.name}: ${next.name}, ${fmt(next.day)}.` : `${cal.name} no tiene festivos próximos.`, 'help'));
    if (!owner && cal.active) {
      const tools = el('div', undefined, 'actions no-margin'); tools.append(link(`+ Agregar festivo en ${cal.name}`, () => editor(null, cal.id))); s.append(tools);
    }
    const rows = own.filter(h => h.day.startsWith(pickedYear)).sort((a, b) => a.day.localeCompare(b.day));
    if (!rows.length) { empty(s, 'Sin festivos', `${cal.name} no tiene festivos en ${pickedYear}.${owner || !cal.active ? '' : ' Agrégalos con «Agregar festivo».'}`); return; }
    table(s, `Festivos de ${cal.name} en ${pickedYear}`, [['Fecha', h => h.day], ['Día', h => fmt(h.day)], ['Festivo', h => h.name],
      ['', h => {
        if (owner) return '';
        const box = el('div', undefined, 'actions no-margin');
        box.append(link('Editar', () => editor(h)), link('Quitar', async () => {
          if (!await confirmBox({ title: 'Quitar festivo', message: `¿Quitar ${h.name} (${cname(h.calendar_id)})?`, details: [`${fmt(h.day)} vuelve a ser día laboral para quienes usan ${cname(h.calendar_id)}.`], okText: 'Quitar festivo', danger: true })) return;
          try { await api('DELETE', `/schedules/holidays/${h.id}`); list = list.filter(x => x.id !== h.id); render('festivos'); announce(`Festivo «${h.name}» quitado.`); } catch (er) { fail(er); }
        }));
        return box;
      }]], rows, { stateKey: 'Festivos', defaultSort: { name: 'Fecha', dir: 1 } });
  };
  const renderCalendars = parent => {
    const c = surface('Calendarios', parent);
    c.append(el('p', 'Cada persona usa el calendario que se le asigne aquí (o en su ficha de Personas). Si no tiene uno, usa el del país de su sede; si su sede no tiene país, el calendario por defecto. En un festivo la persona no tiene jornada: no cuenta como ausencia ni tardanza.', 'help'));
    if (owner) c.append(el('p', `Los festivos llegan de ${owner}.`, 'notice'));
    else { const tools = el('div', undefined, 'actions no-margin'); const add = el('button', 'Crear calendario'); add.type = 'button'; add.addEventListener('click', () => calendarEditor(null)); tools.append(add); c.append(tools); }
    table(c, 'Calendarios', [['Calendario', x => x.name], ['Cómo se aplica', x => x.country_code ? `${countryName(x.country_code)} · por país de sede` : 'Especial · asignado'], ['Festivos', x => String(x.holidays)],
      ['Personas que lo usan', x => { const k = usersOf(x); return k === null ? '—' : String(k); }], ['Asignadas a mano', x => String(x.people)],
      ['Estado', x => { const d = el('div'); d.append(badge(x.active ? 'Activo' : 'Inactivo', x.active ? 'good' : '')); if (x.is_default) d.append(' ', badge('Por defecto', 'info')); return d; }],
      ['Acciones', x => { if (owner) return ''; const box = el('div', undefined, 'actions no-margin'); box.append(link('Editar', () => calendarEditor(x))); if (x.active) box.append(link('Agregar festivo', () => editor(null, x.id))); if (users && x.active) box.append(link('Asignar a personas', () => assign(x))); return box; }]], calendars);
  };
  const editor = (h, presetCalendar) => {
    if (!calendars.length) { calendarEditor(null); return; }
    const { dialog, body, ok, show } = dialogShell(h ? `Editar ${h.name}` : 'Agregar festivo');
    const name = labeled(body, 'Nombre', el('input')); name.maxLength = 160; name.value = h?.name || '';
    const dayIn = labeled(body, 'Fecha', el('input')); dayIn.type = 'date'; dayIn.value = h?.day || '';
    const cal = el('select'); calendars.filter(x => x.active || x.id === h?.calendar_id).forEach(x => cal.append(new Option(x.name, x.id)));
    cal.value = h?.calendar_id || presetCalendar || currentCalendar()?.id || calendars.find(x => x.is_default && x.active)?.id || cal.options[0]?.value || '';
    if (!cal.value) cal.value = cal.options[0]?.value || '';
    labeled(body, 'Calendario', cal, 'El festivo aplica a las personas que usan este calendario.');
    ok.textContent = h ? 'Guardar festivo' : 'Agregar festivo';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (!name.value.trim()) { show('Escribe el nombre y la fecha.', name); return; }
      if (!dayIn.value) { show('Escribe el nombre y la fecha.', dayIn); return; }
      ok.disabled = true;
      const payload = { name: name.value.trim(), day: dayIn.value, calendar_id: cal.value, society_ids: [] };
      try {
        h ? await api('PUT', `/schedules/holidays/${h.id}`, { body: payload }) : await api('POST', '/schedules/holidays', { body: payload });
        dialog.close(); pickedCalendar = cal.value; pickedYear = dayIn.value.slice(0, 4);
        await reload(); announce(h ? `Festivo «${payload.name}» guardado.` : `Festivo «${payload.name}» agregado a ${cname(cal.value)}.`);
      }
      catch (e) { show(e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  const calendarEditor = x => {
    const { dialog, body, ok, show } = dialogShell(x ? `Editar ${x.name}` : 'Crear calendario');
    const name = labeled(body, 'Nombre', el('input')); name.maxLength = 120; name.value = x?.name || '';
    const country = labeled(body, 'País', countrySelect(x ? x.country_code : 'CO', 'Ninguno (calendario especial)'), 'Las personas sin calendario propio usan el del país de su sede.');
    const [isDefault] = checks(body, [['default', 'Calendario por defecto', 'Lo usan quienes no tienen calendario propio ni sede con país.']], x?.is_default ? ['default'] : []);
    const state = el('select'); state.append(new Option('Activo', '1'), new Option('Inactivo (no se aplica)', '0')); state.value = x && !x.active ? '0' : '1'; labeled(body, 'Estado', state);
    ok.textContent = x ? 'Guardar calendario' : 'Crear calendario';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault(); if (!name.value.trim()) { show('Escribe el nombre.', name); return; }
      if (isDefault.checked && state.value === '0') { show('El calendario por defecto debe estar activo.', state); return; }
      ok.disabled = true;
      const payload = { name: name.value.trim(), country_code: country.value || null, is_default: isDefault.checked, active: state.value === '1' };
      try {
        const saved = x ? await api('PUT', `/schedules/holiday-calendars/${x.id}`, { body: payload }) : await api('POST', '/schedules/holiday-calendars', { body: payload });
        dialog.close(); if (!x && saved?.id) pickedCalendar = saved.id;
        await reload(); announce(x ? `Calendario «${payload.name}» guardado.` : `Calendario «${payload.name}» creado.`);
      }
      catch (e) { show(e.problem?.detail === 'duplicate_name' ? 'Ya hay un calendario con ese nombre.' : e, name); ok.disabled = false; }
    });
    dialog.showModal();
  };
  // Asignar en grupo, como los horarios: se filtra por empresa, país, sede o área y se marcan las personas.
  // Revisión UX M9 / CAL-2: lo marcado fuera de los filtros se cuenta aparte y nada se aplica sin revisar antes quién
  // cambia. El endpoint solo asigna a las personas enviadas: desmarcar no quita el calendario (eso es «Volver a
  // automático», persona por persona, con el resultado de cada una).
  const assign = x => {
    const { dialog, body, ok, show } = dialogShell(`Asignar "${x.name}" a personas`);
    dialog.classList.add('wide-dialog');
    // Al cerrar después de cambiar algo se recarga la página y luego se anuncia el resultado (reload pinta «Actualizado»).
    let changed = false, message = null;
    dialog.addEventListener('close', () => { if (changed) reload().then(() => { if (message) announce(message); }).catch(fail); });
    const pickArea = el('div'); const reviewArea = el('div', undefined, 'assign-review'); reviewArea.hidden = true; body.append(pickArea, reviewArea);
    pickArea.append(el('p', 'Filtra y marca a quiénes aplica este calendario. Reemplaza el que tenían asignado. Desmarcar a quien ya lo tiene no se lo quita: para eso, márcala y usa «Volver a automático».', 'help'));
    const bar = el('div', undefined, 'form-grid'); pickArea.append(bar);
    const active = (users || []).filter(u => u.status === 'active').sort((a, b) => a.display_name.localeCompare(b.display_name, 'es')).map(u => ({ ...u }));
    const pick = (label, values) => { const sel = el('select'); sel.append(new Option('Todas', '')); values.forEach(([v, t]) => sel.append(new Option(t, v))); labeled(bar, label, sel); return sel; };
    const unitsOf = kind => (org || []).filter(o => o.kind === kind && o.active).sort((a, b) => a.name.localeCompare(b.name, 'es')).map(o => [o.id, o.name]);
    const fCompany = pick('Empresa', unitsOf('company'));
    const fCountry = pick('País', [...new Set(active.map(siteCountry).filter(Boolean))].map(c => [c, countryName(c)]));
    const siteCity = u => org?.find(o => o.id === u.site_id)?.city || null;
    const fCity = pick('Ciudad', [...new Set(active.map(siteCity).filter(Boolean))].sort((a, b) => a.localeCompare(b, 'es')).map(c => [c, c]));
    const fSite = pick('Sede', unitsOf('site')); const fArea = pick('Área', unitsOf('area'));
    const search = labeled(bar, 'Buscar nombre', el('input')); search.type = 'search';
    const marks = el('div', undefined, 'actions no-margin'); const all = el('button', 'Marcar las mostradas'); all.type = 'button'; const none = el('button', 'Desmarcar todas'); none.type = 'button'; marks.append(all, none); pickArea.append(marks);
    const status = el('p', '', 'help assign-count'); status.setAttribute('role', 'status'); pickArea.append(status);
    const box = el('div', undefined, 'check-list'); pickArea.append(box);
    const chosen = new Set(active.filter(u => u.holiday_calendar_id === x.id).map(u => u.id));
    const shown = () => active.filter(u => (!fCompany.value || u.company_id === fCompany.value) && (!fCountry.value || siteCountry(u) === fCountry.value) && (!fCity.value || siteCity(u) === fCity.value) && (!fSite.value || u.site_id === fSite.value) && (!fArea.value || u.area_id === fArea.value)
      && (!search.value.trim() || fold(u.display_name).includes(fold(search.value))));
    const today2 = u => { const [cal, why] = effective(u); return `${cal ? cal.name : 'sin festivos'} (${why})`; };
    const draw = () => {
      box.replaceChildren(); const rows = shown();
      for (const u of rows) {
        const l = el('label', undefined, 'check'); const c = el('input'); c.type = 'checkbox'; c.checked = chosen.has(u.id);
        c.addEventListener('change', () => { c.checked ? chosen.add(u.id) : chosen.delete(u.id); count(); });
        l.append(c, ` ${u.display_name}`, el('small', `${[n.get(u.company_id), n.get(u.site_id)].filter(Boolean).join(' · ') || 'Sin empresa ni sede'} — hoy: ${today2(u)}${u.holiday_calendar_id === x.id ? ' · ya lo tiene asignado' : ''}`)); box.append(l);
      }
      if (!rows.length) box.append(el('p', 'Nadie coincide con los filtros.', 'help'));
      count();
    };
    const count = () => {
      const visible = shown().filter(u => chosen.has(u.id)).length;
      status.textContent = `${chosen.size} ${chosen.size === 1 ? 'seleccionada' : 'seleccionadas'}: ${visible} ${visible === 1 ? 'visible' : 'visibles'} y ${chosen.size - visible} fuera de estos filtros · ${shown().length} mostradas.`;
      ok.disabled = !chosen.size;
    };
    [fCompany, fCountry, fCity, fSite, fArea].forEach(f => f.addEventListener('change', draw)); search.addEventListener('input', draw);
    all.addEventListener('click', () => { shown().forEach(u => chosen.add(u.id)); draw(); });
    none.addEventListener('click', () => { chosen.clear(); draw(); });
    const reset = el('button', 'Volver a automático'); reset.type = 'button'; ok.before(reset);
    const back = el('button', 'Volver a la selección'); back.type = 'button'; back.hidden = true; ok.before(back);
    let reviewing = false, changes = [];
    const showPick = () => { reviewing = false; pickArea.hidden = false; reviewArea.hidden = true; back.hidden = true; reset.hidden = false; ok.textContent = 'Revisar asignación'; count(); search.focus(); };
    const showReview = () => {
      reviewing = true;
      const picked = active.filter(u => chosen.has(u.id));
      changes = picked.filter(u => u.holiday_calendar_id !== x.id);
      const same = picked.length - changes.length; const outside = picked.length - shown().filter(u => chosen.has(u.id)).length;
      reviewArea.replaceChildren(el('h3', 'Revisa antes de asignar'));
      reviewArea.append(el('p', changes.length ? `${changes.length === 1 ? '1 persona pasará' : `${changes.length} personas pasarán`} a usar ${x.name}:` : `Nadie cambia: todas las seleccionadas ya tienen ${x.name} asignado.`, 'assign-sentence'));
      if (changes.length) {
        const ul = el('ul'); changes.slice(0, 50).forEach(u => ul.append(el('li', `${u.display_name} — hoy: ${today2(u)}`)));
        if (changes.length > 50) ul.append(el('li', `y ${changes.length - 50} más`)); reviewArea.append(ul);
      }
      if (same) reviewArea.append(el('p', `${same === 1 ? '1 ya lo tenía asignado' : `${same} ya lo tenían asignado`}: no cambian.`, 'help'));
      if (outside) reviewArea.append(el('p', `${outside === 1 ? '1 de las seleccionadas no se ve' : `${outside} de las seleccionadas no se ven`} con los filtros actuales: también ${outside === 1 ? 'se incluye' : 'se incluyen'}.`, 'notice'));
      reviewArea.append(el('p', 'Quien no está en la lista conserva su calendario actual.', 'help'));
      pickArea.hidden = true; reviewArea.hidden = false; back.hidden = false; reset.hidden = true;
      ok.textContent = changes.length === 1 ? 'Asignar a 1 persona' : `Asignar a ${changes.length} personas`; ok.disabled = !changes.length;
      (changes.length ? ok : back).focus();
    };
    back.addEventListener('click', showPick);
    reset.addEventListener('click', async () => {
      const target = active.filter(u => chosen.has(u.id) && u.holiday_calendar_id);
      if (!target.length) { show('Ninguna de las marcadas tiene calendario propio.'); return; }
      const sample = target.slice(0, 10).map(u => `${u.display_name} (hoy: ${cname(u.holiday_calendar_id)})`).join(', ') + (target.length > 10 ? ` y ${target.length - 10} más` : '');
      if (!await confirmBox({ title: 'Volver a automático', message: `¿Quitar el calendario propio a ${target.length} personas? Usarán el del país de su sede.`, details: [sample], okText: 'Volver a automático' })) return;
      reset.disabled = ok.disabled = true;
      // Una petición por persona: se informa cuántas quedaron y cuáles no, sin repetir las que ya se hicieron.
      const failed = [];
      for (const u of target) {
        try { const saved = await patient(() => api('PATCH', `/users/${u.id}`, { body: { holiday_calendar_id: null }, ifMatch: u.version })); Object.assign(u, saved || { holiday_calendar_id: null }); changed = true; }
        catch (e) { failed.push(`${u.display_name} (${e.status === 412 ? 'alguien la modificó: recarga la página' : errorMessage(e)})`); }
      }
      if (!failed.length) { message = `${target.length === 1 ? '1 persona volvió' : `${target.length} personas volvieron`} al calendario automático.`; dialog.close(); return; }
      message = `Volvieron a automático ${target.length - failed.length} de ${target.length}.`;
      show(`Volvieron a automático ${target.length - failed.length} de ${target.length}. No se pudo con: ${failed.join('; ')}.`);
      reset.disabled = false; draw();
    });
    ok.textContent = 'Revisar asignación';
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault(); if (!chosen.size) return;
      if (!reviewing) { showReview(); return; }
      if (!changes.length) return;
      ok.disabled = back.disabled = true;
      try {
        await api('POST', `/schedules/holiday-calendars/${x.id}/people`, { body: { user_ids: changes.map(u => u.id) } });
        changed = true; message = `«${x.name}» asignado a ${changes.length === 1 ? '1 persona' : `${changes.length} personas`}.`; dialog.close();
      }
      catch (e) { show(e); ok.disabled = back.disabled = false; }
    });
    draw(); dialog.showModal();
  };
  // Sin calendarios la acción principal es crear uno (un festivo siempre pertenece a un calendario).
  const action = $('page-action'); action.hidden = !!owner; action.addEventListener('click', () => calendars.length ? editor(null, currentCalendar()?.id) : calendarEditor(null));
  render();
}

// ---- Apps sospechosas -----------------------------------------------------------------------------------------------
const SUSPICIOUS_CATEGORY = { remote_desktop: ['Escritorio remoto', 'Controlar otro computador (AnyDesk, TeamViewer…)'], foreign_vpn: ['VPN externa', 'Conectarse a la red de otra empresa'], foreign_workspace: ['Espacio de trabajo externo', 'Herramientas de trabajo de otra empresa'], vm: ['Máquina virtual', 'Otro computador dentro del equipo'] };
async function suspiciousPage() {
  const day = o => new Date(Date.now() + o * 864e5).toISOString().slice(0, 10);
  const pageAll = async path => { const out = []; let next = 0; while (next !== null) { const r = await api('GET', `${path}${path.includes('?') ? '&' : '?'}limit=100&offset=${next}`); out.push(...r.data); next = r.next_offset; } return out; };
  const devices = (await optional(allPages(`/tenants/${tenant}/devices`))) || []; const host = new Map(devices.map(d => [d.id, d.hostname]));
  // El catálogo exige alcance de todo el cliente; con alcance parcial (p. ej. una sede) se ven y revisan solo las detecciones.
  const catalog0 = await optional(pageAll('/policies/suspicious-apps'));
  let catalog = catalog0 || [];
  let detections = await pageAll(`/reports/suspicious-apps?from=${day(-29)}&to=${day(1)}`);
  const access = await loadAccess();
  const canReview = !!(access?.platform || access?.permissions?.some(p => p.code === 'cumplimiento.editar'));
  // Desde el icono de notificaciones (?reviewed=0): la tabla arranca en «Pendiente» y no pisa el filtro guardado.
  const pendingOnly = new URLSearchParams(location.search).get('reviewed') === '0';
  const status = d => d.reviewed ? 'Revisada' : 'Pendiente';
  const render = () => {
    $('page-content').replaceChildren();
    const people = new Set(detections.map(d => d.user_id));
    kpis([['Sin revisar', String(detections.filter(d => !d.reviewed).length), `de ${detections.length} detecciones en 30 días`], ['Personas', String(people.size)], ['Horas en estas apps', (detections.reduce((s, d) => s + d.active_seconds, 0) / 3600).toFixed(1)], ...(catalog0 ? [['Apps vigiladas', String(catalog.filter(c => c.active).length)]] : [])]);
    const s = surface('Detecciones de los últimos 30 días');
    s.append(el('p', 'Uso de aplicaciones que pueden indicar trabajo para otra empresa o acceso a otro computador. Una detección es una señal para revisar, no una prueba.', 'help'));
    const review = d => {
      if (d.reviewed) return '';
      const b = el('button', 'Marcar revisada', 'link-button'); b.type = 'button';
      b.addEventListener('click', async () => {
        b.disabled = true;
        try { await api('PATCH', `/reports/suspicious-apps/${d.id}`, { body: { reviewed: true } }); detections = detections.map(x => x.id === d.id ? { ...x, reviewed: true } : x); render(); announce(`Detección de ${d.display_name} marcada revisada.`); }
        catch (e) { fail(e); b.disabled = false; }
      });
      return b;
    };
    if (!detections.length) empty(s, 'Sin detecciones', 'Nadie usó apps de la lista en los últimos 30 días.');
    else table(s, 'Detecciones', [['Día', d => d.day], ['Persona', d => d.display_name], ['Equipo', d => host.get(d.device_id) || '—'], ['Aplicación', d => d.process_name], ['Tiempo', d => `${Math.round(d.active_seconds / 60)} min`],
      ['Horario', d => d.first_activity ? `${new Date(d.first_activity).toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit' })} – ${new Date(d.last_activity).toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit' })}` : '—'],
      ['Estado', d => badge(status(d), d.reviewed ? 'good' : 'warn')], ...(canReview ? [['Acciones', review]] : [])], detections,
      { filters: [['Persona', d => d.display_name], ['Aplicación', d => d.process_name], ['Estado', status, pendingOnly ? 'Pendiente' : undefined]], stateKey: pendingOnly ? null : 'Detecciones' });
    if (!catalog0) return;
    const c = surface('Apps que se vigilan');
    c.append(el('p', 'Si el nombre del programa o el título de su ventana contiene el texto, se registra como detección.', 'help'));
    table(c, 'Catálogo', [['Contiene', a => a.app_pattern], ['Tipo', a => SUSPICIOUS_CATEGORY[a.category]?.[0] || a.category], ['Descripción', a => a.description || '—'], ['Estado', a => badge(a.active ? 'Vigilada' : 'Pausada', a.active ? 'good' : '')],
      ['', a => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => editor(a)); return b; }]], catalog);
    const add = el('button', 'Agregar app a vigilar'); add.type = 'button'; add.addEventListener('click', () => editor(null)); c.append(add);
  };
  const editor = a => {
    const { dialog, body, ok, show } = dialogShell(a ? `Editar ${a.app_pattern}` : 'Agregar app a vigilar');
    const pat = labeled(body, 'El programa o título contiene', el('input'), 'Ej.: anydesk, teamviewer, VirtualBox'); pat.maxLength = 160; pat.value = a?.app_pattern || '';
    const cat = el('select'); Object.entries(SUSPICIOUS_CATEGORY).forEach(([v, [t, d]]) => cat.append(new Option(`${t} — ${d}`, v))); cat.value = a?.category || 'remote_desktop'; labeled(body, 'Tipo', cat);
    const desc = labeled(body, 'Descripción (opcional)', el('input')); desc.maxLength = 255; desc.value = a?.description || '';
    const act = el('input'); act.type = 'checkbox'; act.checked = a ? a.active : true; const al = el('label', undefined, 'check'); al.append(act, ' Vigilar'); body.append(al);
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault(); if (!pat.value.trim()) { show('Escribe el texto a vigilar.'); return; }
      ok.disabled = true;
      const b = { app_pattern: pat.value.trim(), category: cat.value, description: desc.value.trim(), active: act.checked };
      try { const saved = a ? await api('PUT', `/policies/suspicious-apps/${a.id}`, { body: b }) : await api('POST', '/policies/suspicious-apps', { body: b }); catalog = a ? catalog.map(x => x.id === a.id ? saved : x) : [...catalog, saved]; dialog.close(); render(); done(); }
      catch (e) { show(e); ok.disabled = false; }
    });
    dialog.showModal();
  };
  render();
}

// ---- Roles y permisos -------------------------------------------------------------------------------------------
// Pestañas accesibles (tablist con flechas, Inicio y Fin) para separar tareas de una pantalla. tabs: [[clave, texto,
// conteo|null]]. La pestaña elegida se recuerda por pantalla y cliente (solo comodidad: si no hay almacenamiento, la
// primera). Devuelve { panels, choose }.
function tabSet(parent, { id, label, tabs, initial = null, onChange = null }) {
  const store = `keeper.tab.${page}.${tenant || '-'}.${id}`;
  let saved = null; try { saved = localStorage.getItem(store); } catch { /* sin almacenamiento */ }
  const bar = el('div', undefined, 'tabs page-tabs'); bar.setAttribute('role', 'tablist'); bar.setAttribute('aria-label', label); parent.append(bar);
  const buttons = tabs.map(([k, text, count]) => {
    const b = el('button', text); b.type = 'button'; b.id = `${id}-tab-${k}`; b.dataset.key = k;
    b.setAttribute('role', 'tab'); b.setAttribute('aria-controls', `${id}-panel-${k}`);
    if (count !== null && count !== undefined) b.append(' ', el('span', String(count), 'tab-count'));
    bar.append(b); return b;
  });
  const panels = Object.fromEntries(tabs.map(([k]) => { const p = el('div', undefined, 'tab-panel'); p.id = `${id}-panel-${k}`; p.setAttribute('role', 'tabpanel'); p.setAttribute('aria-labelledby', `${id}-tab-${k}`); parent.append(p); return [k, p]; }));
  const choose = (key, focus = false) => {
    buttons.forEach(b => { const on = b.dataset.key === key; b.setAttribute('aria-selected', String(on)); b.tabIndex = on ? 0 : -1; if (on && focus) b.focus(); });
    Object.entries(panels).forEach(([k, p]) => { p.hidden = k !== key; });
    try { localStorage.setItem(store, key); } catch { /* sin almacenamiento */ }
    onChange?.(key);
  };
  buttons.forEach((b, i) => {
    b.addEventListener('click', () => choose(b.dataset.key));
    b.addEventListener('keydown', e => {
      const to = e.key === 'ArrowRight' ? (i + 1) % buttons.length : e.key === 'ArrowLeft' ? (i + buttons.length - 1) % buttons.length : e.key === 'Home' ? 0 : e.key === 'End' ? buttons.length - 1 : -1;
      if (to >= 0) { e.preventDefault(); choose(buttons[to].dataset.key, true); }
    });
  });
  const keys = tabs.map(([k]) => k);
  choose(keys.includes(initial) ? initial : keys.includes(saved) ? saved : keys[0]);
  return { panels, choose };
}

async function rolesPage() {
  const session = readSession();
  const [roles, permissions, org] = await Promise.all([allPages('/roles'), allPages('/permissions'), optional(allPages('/organization'))]);
  const n = names(org || []); let list = roles;
  const visible = permissions.filter(p => session?.is_platform_admin || !p.platform_only);
  const labelOf = new Map(permissions.map(p => [p.code, p.label]));
  // ---- Asignacion automatica (reglas cargo/jefatura -> rol) ----
  let rules = (await optional(api('GET', '/role-rules')))?.data ?? null;
  // Revisión UX M8 / ACC-3: Roles y Asignación automática por cargo en pestañas propias, para no confundirlas con
  // reglas de equipos ni sugerir que una persona acumula roles.
  const render = (tab = null) => {
    $('page-content').replaceChildren();
    const { panels } = tabSet($('page-content'), { id: 'roles', label: 'Roles y asignación automática', initial: tab,
      tabs: [['roles', 'Roles', list.length], ...(rules === null ? [] : [['auto', 'Asignación automática por cargo', rules.length]])] });
    const s = surface('Roles de la empresa', panels.roles);
    s.append(el('p', 'Un rol es un conjunto de permisos. Qué datos ve cada persona (su alcance) se elige en su ficha de Personas o en Cuentas del panel. Cada persona tiene un solo rol.', 'help'));
    table(s, 'Roles', [['Rol', r => r.assignable_by_rule ? `${r.name} · automático` : r.name],
      ['Permisos', r => { const d = el('details'); d.append(el('summary', `${r.permissions.length} permisos`)); const ul = el('ul'); r.permissions.forEach(c => ul.append(el('li', labelOf.get(c) || c))); d.append(ul); return d; }],
      ['Estado', r => badge(r.active ? 'Activo' : 'Inactivo', r.active ? 'good' : '')], ['Acciones', r => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => editor(r)); return b; }]], list);
    if (panels.auto) renderRules(panels.auto);
  };
  const CONDITIONS = [['position', 'Tiene el cargo…'], ['manages', 'Es jefe (alguien le reporta)'], ['position_in_area', 'Tiene el cargo… en el área…']];
  const unitName = id => n.get(id) || '—';
  const ruleText = x => x.condition_kind === 'manages' ? 'Es jefe de alguien' : x.condition_kind === 'position' ? `Cargo: ${unitName(x.position_id)}` : `Cargo: ${unitName(x.position_id)} en ${unitName(x.area_id)}`;
  // RoleRules::apply: solo a quien no tiene un acceso dado a mano; con varias coincidencias gana la asignación más
  // antigua; al dejar de cumplirla vuelve el rol por defecto con el mismo alcance.
  const renderRules = parent => {
    const s = surface('Asignación automática por cargo', parent);
    s.append(el('p', 'Cuando el cargo o la jefatura de una persona cambia (aquí o desde AZC One), estas asignaciones le ponen su rol solas a quien no tiene un acceso dado a mano. Si cumple varias, se usa la más antigua; si deja de cumplirla, vuelve al rol por defecto. Solo usan roles marcados como "se puede dar automáticamente". La regla propone el rol; el alcance de cada persona no cambia.', 'help'));
    s.append(el('p', 'No son reglas de equipos: no bloquean sitios ni aplicaciones, solo deciden el rol del panel.', 'help'));
    const add = el('button', 'Nueva asignación automática'); add.type = 'button'; add.addEventListener('click', () => ruleEditor(null)); s.append(add);
    if (!rules.length) { s.append(el('p', 'Aún no hay asignaciones automáticas.', 'help')); return; }
    table(s, 'Asignaciones automáticas', [['Regla', x => x.name], ['Cuándo', ruleText], ['Da el rol', x => list.find(r => r.id === x.role_id)?.name || '—'], ['Personas hoy', x => String(x.matches)],
      ['Estado', x => badge(x.active ? 'Activa' : 'Inactiva', x.active ? 'good' : '')],
      ['', x => { const b = el('button', 'Editar', 'link-button'); b.type = 'button'; b.addEventListener('click', () => ruleEditor(x)); return b; }]], rules);
  };
  const ruleEditor = x => {
    const { dialog, body, ok, show } = dialogShell(x ? `Editar ${x.name}` : 'Nueva asignación automática');
    const nm = labeled(body, 'Nombre', el('input')); nm.maxLength = 120; nm.value = x?.name || '';
    const cond = el('select'); CONDITIONS.forEach(([v, t]) => cond.append(new Option(t, v))); cond.value = x?.condition_kind || 'position'; labeled(body, 'Cuándo aplica', cond);
    const pos = el('select'); (org || []).filter(o => o.kind === 'position' && o.active).sort((a, b) => a.name.localeCompare(b.name, 'es')).forEach(o => pos.append(new Option(o.name, o.id)));
    const posL = labeled(body, 'Cargo', pos); pos.value = x?.position_id || pos.value;
    const area = el('select'); (org || []).filter(o => o.kind === 'area' && o.active).sort((a, b) => a.name.localeCompare(b.name, 'es')).forEach(o => area.append(new Option(o.name, o.id)));
    const areaL = labeled(body, 'Área', area); area.value = x?.area_id || area.value;
    const role = el('select'); list.filter(r => r.active && r.assignable_by_rule).forEach(r => role.append(new Option(r.name, r.id))); role.value = x?.role_id || role.value;
    labeled(body, 'Da el rol', role, list.some(r => r.assignable_by_rule) ? 'Solo aparecen los roles marcados "se puede dar automáticamente".' : 'Primero marca un rol como "se puede dar automáticamente".');
    const act = el('input'); act.type = 'checkbox'; act.checked = x ? x.active : true; const actL = el('label', undefined, 'check'); actL.append(act, ' Asignación activa'); body.append(actL);
    ok.textContent = x ? 'Guardar asignación' : 'Crear asignación';
    const sync = () => { posL.hidden = cond.value === 'manages'; areaL.hidden = cond.value !== 'position_in_area'; };
    cond.addEventListener('change', sync); sync();
    const send = async confirmSensitive => {
      const payload = { name: nm.value.trim(), condition_kind: cond.value, position_id: cond.value === 'manages' ? null : pos.value || null, area_id: cond.value === 'position_in_area' ? area.value || null : null, role_id: role.value, active: act.checked };
      if (confirmSensitive) payload.confirm_sensitive = true;
      return x ? api('PATCH', `/role-rules/${x.id}`, { body: payload, ifMatch: x.version }) : api('POST', '/role-rules', { body: payload });
    };
    dialog.querySelector('form').addEventListener('submit', async ev => {
      ev.preventDefault();
      if (!nm.value.trim()) { show('Escribe el nombre y elige el rol.', nm); return; }
      if (!role.value) { show('Escribe el nombre y elige el rol.', role); return; }
      ok.disabled = true;
      try { await send(false); }
      catch (e) {
        // Confirmación sensible devuelta por el backend (más de 10 personas con permisos de administración).
        if (e.problem?.detail === 'confirm_sensitive' && await confirmBox({ title: 'Permisos de administración', message: 'Esta regla da permisos de administración a más de 10 personas. ¿Seguro?', okText: 'Guardar de todos modos', danger: true })) {
          try { await send(true); } catch (e2) { show(e2); ok.disabled = false; return; }
        } else { show(e.problem?.detail === 'role_not_assignable' ? 'Ese rol no está marcado como "se puede dar automáticamente".' : e.problem?.detail === 'condition_incomplete' ? 'Elige el cargo (y el área, si aplica).' : e.problem?.detail === 'confirm_sensitive' ? 'No se guardó: falta confirmar.' : e); ok.disabled = false; return; }
      }
      rules = (await api('GET', '/role-rules')).data; dialog.close(); render('auto'); announce(x ? 'Asignación automática guardada.' : 'Asignación automática creada.');
    });
    dialog.showModal();
  };
  const editor = role => openRoleEditor(role, { permissions: visible, onSaved: saved => { list = role ? list.map(r => r.id === role.id ? saved : r) : [...list, saved]; render('roles'); announce(role ? `Rol «${saved.name}» guardado.` : `Rol «${saved.name}» creado.`); } });
  const action = $('page-action'); action.textContent = 'Crear rol'; action.hidden = false; action.addEventListener('click', () => editor(null));
  render();
}
// Editor único de roles (fase 4, F11): Roles y el «+ Nuevo rol» del editor de acceso. permissions: catálogo ya filtrado;
// si falta se lee de la empresa `company` (superadmin creando para otro cliente). onSaved recibe el rol guardado.
async function openRoleEditor(role, { company = null, permissions = null, onSaved, note = null } = {}) {
  const opts = company ? { tenant: company } : {};
  const catalog = permissions || (await allPages('/permissions', company)).filter(p => readSession()?.is_platform_admin || !p.platform_only);
  const { dialog, body, ok, show } = dialogShell(role ? `Editar ${role.name}` : 'Crear rol');
  dialog.classList.add('wide-dialog');
  if (note) body.append(el('p', note, 'help'));
  const name = labeled(body, 'Nombre del rol', el('input')); name.maxLength = 120; name.value = role?.name || ''; ok.textContent = role ? 'Guardar rol' : 'Crear rol';
  body.append(el('h3', 'Permisos'));
  // Un superadmin que crea un rol para un cliente ve los permisos de plataforma aparte, plegados.
  const split = !!readSession()?.is_platform_admin && catalog.some(p => p.platform_only);
  const groupsOf = list => { const g = new Map(); list.forEach(p => { if (!g.has(p.resource)) g.set(p.resource, []); g.get(p.resource).push(p); }); return [...g.entries()].sort((a, b) => (moduleNames[a[0]] || a[0]).localeCompare(moduleNames[b[0]] || b[0], 'es')); };
  const all = [];
  const drawGroups = (parent, list) => groupsOf(list).forEach(([resource, perms]) => {
    const fs = el('fieldset', undefined, 'perm-group'); fs.append(el('legend', moduleNames[resource] || resource)); parent.append(fs);
    all.push(...checks(fs, perms.map(p => [p.code, p.label, p.platform_only ? 'Solo plataforma' : null]), role?.permissions || []));
  });
  drawGroups(body, split ? catalog.filter(p => !p.platform_only) : catalog);
  if (split) {
    const platformBox = el('details', undefined, 'more-options'); platformBox.id = 'role-platform-perms'; platformBox.append(el('summary', 'Permisos solo de plataforma')); platformBox.open = catalog.some(p => p.platform_only && role?.permissions?.includes(p.code));
    body.append(platformBox); drawGroups(platformBox, catalog.filter(p => p.platform_only));
  }
  const active = el('input'); active.type = 'checkbox'; active.checked = role ? role.active : true;
  const al = el('label', undefined, 'check'); al.append(active, ' Rol activo'); body.append(al);
  const auto = el('input'); auto.type = 'checkbox'; auto.checked = !!role?.assignable_by_rule;
  const autol = el('label', undefined, 'check'); autol.append(auto, ' Se puede dar automáticamente (por cargo o jefatura, en "Asignación automática")'); body.append(autol);
  dialog.querySelector('form').addEventListener('submit', async ev => {
    ev.preventDefault();
    if (!name.value.trim()) { show('Escribe el nombre del rol.', name); return; }
    ok.disabled = true;
    const payload = { name: name.value.trim(), permissions: all.filter(b => b.checked).map(b => b.value), active: active.checked, assignable_by_rule: auto.checked };
    try {
      const saved = role ? await api('PATCH', `/roles/${role.id}`, { ...opts, body: payload, ifMatch: role.version }) : await api('POST', '/roles', { ...opts, body: payload });
      dialog.close(); onSaved?.(saved);
    } catch (e) {
      // errorMessage ya traduce delegation_exceeds_own_access, scope_denied y feature_not_contracted (§7).
      show(e.code === 'tenant_rbac_disabled' ? 'Este cliente no tiene la función «El cliente gestiona sus roles y cuentas»: pídesela a la plataforma.' : e);
      ok.disabled = false;
    }
  });
  dialog.showModal(); name.focus();
}

async function start() {
  const session = readSession();
  if (!session) { goToLogin(); return; }
  $('now').textContent = new Intl.DateTimeFormat('es-CO', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date());
  $('logout').addEventListener('click', async () => { try { await refreshCsrf(); await api('POST', '/auth/logout'); } finally { goToLogin(); } });
  if ($('platform-group')) $('platform-group').hidden = !session.is_platform_admin;
  // Una cuenta de empresa siempre trabaja en su empresa. Superadmin: Cuentas, Empresas y Planes son globales (empresa duena);
  // las pantallas de una empresa usan la elegida en el selector (por defecto la primera empresa cliente).
  const globalPage = ['tenants', 'plans', 'portal-origins'].includes(page);
  // Clientes entre los que la cuenta puede cambiar y con cuál trabaja (menú de la cuenta, abajo del menú lateral).
  let choices = [], working = null;
  try {
    if (session.is_platform_admin) {
      companies = sortCompanies(await allPages('/tenants', PLATFORM_TENANT));
      // Sin clientes, las pantallas de cliente caerian en la de plataforma (y se crearian personas ahi): a Clientes.
      if (!globalPage && !companies.some(c => c.id !== PLATFORM_TENANT)) { location.replace('/empresas.php?sin-empresas=1'); return; }
      const selected = chosenClient();
      tenant = globalPage ? PLATFORM_TENANT : (companies.some(c => c.id === selected) ? selected : companies.find(c => c.id !== PLATFORM_TENANT)?.id || PLATFORM_TENANT);
      // En las pantallas globales (Clientes, Qué vendemos…) se trabaja sobre la dueña, pero el menú muestra el cliente elegido.
      choices = asChoices(companies); working = companies.some(c => c.id === selected) ? selected : tenant;
    } else if (session.group?.tenants?.length > 1) {
      // Cuenta de grupo: selector con las empresas de su grupo (la API valida cada una).
      const selected = chosenClient();
      tenant = session.group.tenants.some(c => c.id === selected) ? selected : session.tenant_id;
      choices = asChoices(session.group.tenants); working = tenant;
    } else { tenant = session.tenant_id; working = tenant; }
    if ($('group-group')) $('group-group').hidden = !(session.group?.tenants?.length > 1);
  } catch (e) { fail(e); return; }
  if (!isUuid(tenant)) { fail(new Error('La sesión no tiene un cliente válido: vuelve a iniciar sesión.')); return; }
  setTenant(tenant);
  applyNavAccess(); // menu segun los permisos de la cuenta en esta empresa
  mountAccount({ clients: choices, tenant: working, onSwitch: leaveOtherClient }); // menú de la cuenta: cambiar cliente, perfil, configuración
  followClientChange(leaveOtherClient);
  mountNotifications(tenant); // icono de la barra: pendientes de revisar y jornada de hoy
  returnBand(); // llegó desde un paso de Puesta en marcha (?pm=N): «Volver al progreso»
  if (globalPage && session.is_platform_admin) { $('tenant-name').textContent = ownerName(); $('tenant-name').nextElementSibling.textContent = 'Administración de la plataforma'; }
  else { try { const t = await api('GET', `/tenants/${tenant}`); $('tenant-name').textContent = t.branding?.display_name || t.name; if (t.timezone) tenantZone = t.timezone; } catch { /* el nombre es decorativo */ } }
  try {
    if (page === 'sites') await sites();
    else if (page === 'organization') await organization();
    else if (page === 'assignments') await assignments();
    else if (page === 'accounts') await accounts();
    else if (page === 'roles') await rolesPage();
    else if (page === 'users') await people();
    else if (page === 'member') await personPage();
    else if (page === 'schedules') await schedulesPage();
    else if (page === 'sources') await sourcesPage();
    else if (page === 'group') await groupPage();
    else if (page === 'doors') await doorsPage();
    else if (page === 'profile') await profilePage();
    else if (page === 'absences') await absencesPage();
    else if (page === 'classification') await classificationPage();
    else if (page === 'policies') await policiesPage();
    else if (page === 'protection') await protectionPage({ tenant, content: $('page-content'), status: $('page-status') });
    else if (page === 'power-schedules') await powerSchedulesPage({ tenant, content: $('page-content'), status: $('page-status'), action: $('page-action') });
    else if (page === 'audit') await auditPage();
    else if (page === 'client-logs') await logsPage();
    else if (page === 'server-health') await healthPage();
    else if (page === 'panel-settings') await settingsPage();
    else if (page === 'holidays') await holidaysPage();
    else if (page === 'suspicious-apps') await suspiciousPage();
    else if (page === 'onboarding') await onboardingPage({ tenant, content: $('page-content'), status: $('page-status') });
    else if (page === 'tenants') { if (!session.is_platform_admin) throw Object.assign(new Error('Solo plataforma'), { status: 403 }); await tenantsPage(); }
    else if (page === 'plans') { if (!session.is_platform_admin) throw Object.assign(new Error('Solo plataforma'), { status: 403 }); await plansPage(); }
    else if (page === 'integrations') { if (!session.is_platform_admin) throw Object.assign(new Error('Solo plataforma'), { status: 403 }); await mountIntegrations({ tenant, content: $('page-content'), status: $('page-status'), action: $('page-action') }); }
    else if (page === 'portal-origins') { if (!session.is_platform_admin) throw Object.assign(new Error('Solo plataforma'), { status: 403 }); await portalOriginsPage(); }
    done();
  } catch (e) {
    if (e.status === 403) { $('page-content').replaceChildren(); empty($('page-content'), 'Sin permiso', 'Tu cuenta no tiene acceso a esta sección. Pide a un administrador el permiso correspondiente.'); $('page-status').textContent = ''; }
    else fail(e);
  }
}
start();
