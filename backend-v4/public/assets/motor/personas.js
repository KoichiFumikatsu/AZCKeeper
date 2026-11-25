// Personas: empresas, buscador y lista con el estado de cada quien. Los números vienen hechos de la API.
import { errorMessage } from '/assets/api.js';
import { html, pintar, cargando, error, vacio, hm, pct, num, hace, mini, correr, fechaDia } from '/assets/motor/piezas.js';
import * as datos from '/assets/motor/datos.js';

export const ESTADO = { sending: ['bien', 'Envía datos'], silent: ['calla', 'Su equipo no envía'], no_device: ['sinequipo', 'Sin equipo'] };
const vista = { state: '', q: '' };

const endurecido = p => {
  if (!p.device) return '';
  const h = p.hardening;
  if (h?.state === 'hardened') return mini('ok', 'Endurecido');
  if (h?.state === 'recovery_required') return mini('falla', 'Requiere recuperación');
  if (h?.state === 'pending') return mini('aviso', `En el paso ${h.last_step ?? '?'}`);
  return mini('espera', 'Sin endurecer');
};
const FUERA = 'after_hours';
const pendiente = p => p.state === 'no_device' ? 'Instalar Keeper o marcar que no se monitorea'
  : p.state === 'silent' ? (Date.now() - Date.parse(p.device.last_seen_at || 0) > 86400000 ? 'Revisar el equipo' : 'Hoy no se ha conectado') : '';
/** Lo que hay que revisar y, aparte, el aviso de ayer fuera de horario. */
function revisar(p) {
  const base = pendiente(p), fuera = p.after_hours.marked ? mini('aviso', html`Ayer, ${hm(p.after_hours.seconds)} fuera de horario`) : '';
  return base && fuera ? html`${base}<br>${fuera}` : base || fuera || html`<span class="tenue">Nada</span>`;
}
const fila = (p, todas) => html`<li><a class="persona" href="#/p/${p.tenant_id}/${p.id}">
  <span><strong>${p.display_name}</strong><small>${todas ? `${p.tenant_name}. ` : ''}${p.device ? `${p.device.hostname}, agente ${p.device.agent_version}` : 'Sin equipo'}</small></span>
  <span><span class="estado ${ESTADO[p.state][0]}">${ESTADO[p.state][1]}</span></span>
  <span><em>En uso hoy: </em>${p.today.reported ? html`${hm(p.today.active_seconds)}<small>Productividad ${pct(p.today.productivity_percent)}</small>` : html`<span class="tenue">Sin datos</span>`}</span>
  <span><em>Último dato: </em>${p.device ? hace(p.device.last_seen_at) : 'nunca'}</span><span>${endurecido(p)}</span><span>${revisar(p)}</span></a></li>`;

/** El último día con jornada, hasta 5 atrás: un festivo o un domingo no se muestran como 0 %. */
async function ultimoDia(empresa, vigente) {
  for (let n = 1; n <= 5 && vigente(); n++) {
    const dia = correr(empresa.today, -n), r = await datos.resumenDia(empresa.id, dia, correr(dia, 1));
    if (r.person_days_expected > 0) return { dia, r };
  }
  return null;
}

export function abrir(main, filtro, { empresas, empresaDe, titulo, elegir }) {
  let version = 0, cerrada = false, espera = 0, filas = [], siguiente = null, cuentas = null, fallidas = [];
  const empresa = empresaDe(filtro.tenant_id), todas = !empresa;
  titulo(empresa ? empresa.name : 'Personas');
  pintar(main, html`<h1>${empresa ? empresa.name : 'Busca a una persona'}</h1>
    <div class="barra grande"><label>Nombre de la persona o del equipo<input id="q" type="search" autocomplete="off" maxlength="120" value="${vista.q}"></label>
      <div class="origenes" role="group" aria-label="Filtrar por estado" id="estados"></div></div>
    <div id="cifras"></div><div id="lista" aria-live="polite">${cargando('Buscando personas…')}</div><div id="empresas"></div>`);
  const $ = s => main.querySelector(s);

  function pintarEstados() {
    const foco = document.activeElement?.dataset?.estado;
    const chips = [['', 'Todas', cuentas?.total], ...Object.entries(ESTADO).map(([k, [, t]]) => [k, t, cuentas?.[k]]), [FUERA, 'Fuera de horario ayer', cuentas?.after_hours]];
    pintar($('#estados'), html`${chips.map(([k, t, n]) => html`<button type="button" data-estado="${k}" aria-pressed="${vista.state === k ? 'true' : 'false'}">${t} <b>${n === undefined ? '' : num(n)}</b></button>`)}`);
    if (foco !== undefined) main.querySelector(`[data-estado="${foco}"]`).focus();
  }
  function pintarLista() {
    const aviso = fallidas.length ? html`<ul class="fallas avisos"><li class="aviso"><div><h3>No se pudo leer ${fallidas.map(f => f.name).join(', ')}</h3><p>Las demás empresas sí se muestran.</p></div></li></ul>` : '';
    pintar($('#lista'), html`${aviso}${filas.length
      ? html`<div class="encabezado personas" aria-hidden="true"><span>Persona y equipo</span><span>Estado hoy</span><span>En uso hoy</span><span>Último dato</span><span>Endurecimiento</span><span>Qué revisar</span></div>
        <ul class="equipos">${filas.map(p => fila(p, todas))}</ul>${siguiente ? html`<p class="mas"><button type="button" id="mas">Cargar más</button></p>` : ''}`
      : vacio('Nadie coincide', 'Revisa el nombre o el filtro.', html`<button type="button" id="limpiar">Quitar filtros</button>`)}`);
  }
  async function buscar(sigue = false) {
    const esta = ++version;
    if (!sigue) pintar($('#lista'), cargando('Buscando personas…'));
    try {
      const r = await datos.personas({ ...filtro, state: vista.state === FUERA ? '' : vista.state, after_hours: vista.state === FUERA ? 'true' : '', q: vista.q.trim(), cursor: sigue ? siguiente : '' });
      if (cerrada || esta !== version) return;
      filas = sigue ? [...filas, ...r.data] : r.data; siguiente = r.next_cursor; cuentas = r.counts; fallidas = r.failed;
      pintarEstados(); pintarLista();
    } catch (e) {
      if (cerrada || esta !== version) return;
      pintar($('#lista'), error(`Keeper no respondió. ${errorMessage(e)} Los equipos siguen enviando; esto solo afecta a esta pantalla.`, 'buscar'));
    }
  }
  async function cifras() {
    const una = empresa || (empresas.filter(e => e.devices > 0).length === 1 ? empresas.find(e => e.devices > 0) : null);
    if (!una) return;
    pintar($('#cifras'), cargando('Leyendo el último día…'));
    let d = null;
    try { d = await ultimoDia(una, () => !cerrada); }
    catch (e) { if (!cerrada) pintar($('#cifras'), error(`No se pudo leer el último día. ${errorMessage(e)}`, 'cifras')); return; }
    if (cerrada) return;
    const sin = d ? d.r.person_days_expected - d.r.person_days_reported : 0;
    pintar($('#cifras'), html`<dl class="cifras tres">${d ? html`<div><dt>Productividad de quienes se conectaron, ${fechaDia(d.dia)}</dt><dd>${pct(d.r.productivity_percent)}</dd><small>${num(d.r.person_days_reported)} de ${num(d.r.person_days_expected)} personas</small></div>
      <div><dt>Sin datos ese día</dt><dd>${pct(d.r.no_data_percent)}</dd><small>${num(sin)} de ${num(d.r.person_days_expected)}, fuera del promedio</small></div>` : html`<div><dt>Últimos 5 días</dt><dd>${pct(null)}</dd><small>Sin días laborables</small></div>`}
      <div><dt>Hoy</dt><dd>${num(una.sending_today)} de ${num(una.people)}</dd><small>enviaron datos</small></div></dl>${todas ? html`<p class="ayuda">Estas cifras son de ${una.name}.</p>` : filtro.firm_id ? html`<p class="ayuda">Estas cifras son de toda la empresa. La firma solo filtra la lista.</p>` : ''}`);
  }
  function tablaEmpresas() {
    if (empresa) return;
    pintar($('#empresas'), html`<section class="grupo"><h2>Empresas <span class="cuenta">${empresas.length}</span></h2><div class="tabla" tabindex="0" role="region" aria-label="Empresas"><table class="corta"><thead><tr><th>Empresa</th><th>Personas</th><th>Equipos</th><th>Enviaron hoy</th><th>Detalle</th><th><span class="skip">Acción</span></th></tr></thead>
      <tbody>${empresas.map(e => html`<tr><th scope="row">${e.name}</th><td>${num(e.people)}</td><td>${num(e.devices)}</td><td>${num(e.sending_today)}</td><td class="tenue">${num(e.companies)} empresas internas, ${num(e.firms.length)} firmas</td><td><button type="button" data-empresa="${e.id}">Ver solo ${e.name}</button></td></tr>`)}</tbody></table></div></section>`);
  }

  const teclear = e => { if (e.target.id !== 'q') return; vista.q = e.target.value; clearTimeout(espera); espera = setTimeout(() => buscar(), 250); };
  const clic = e => {
    const estado = e.target.closest('[data-estado]'), otra = e.target.closest('[data-empresa]'), re = e.target.closest('[data-reintentar]');
    if (estado) { vista.state = estado.dataset.estado; pintarEstados(); buscar(); }
    else if (otra) { elegir(otra.dataset.empresa); scrollTo(0, 0); document.getElementById('empresa').focus(); }
    else if (e.target.id === 'mas') { e.target.disabled = true; buscar(true); }
    else if (e.target.id === 'limpiar') { vista.state = vista.q = ''; filtro.firm_id = ''; elegir(filtro.tenant_id); }
    else if (re) { if (re.dataset.reintentar === 'cifras') cifras(); else buscar(); }
  };
  main.addEventListener('input', teclear); main.addEventListener('click', clic);
  pintarEstados(); tablaEmpresas(); buscar(); cifras();
  return { cerrar() { cerrada = true; version++; clearTimeout(espera); main.removeEventListener('input', teclear); main.removeEventListener('click', clic); } };
}
