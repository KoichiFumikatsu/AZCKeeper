// Equipos: cuántos están conectados, los que esperan una decisión y qué revisar en cada uno.
import { errorMessage } from '/assets/api.js';
import { html, pintar, cargando, error, vacio, num, hace, mini, tabla } from '/assets/motor/piezas.js';
import * as datos from '/assets/motor/datos.js';
import * as t from '/assets/motor/textos.js';

export const CONTACTO = { online: ['bien', 'Conectado'], recent: ['apagado', 'Apagado o sin red'], silent: ['calla', 'No envía'] };
const APROBAR = 'aprobar', vista = { filtro: '', q: '' };
// Placa a nombre de Windows, igual que el servidor (DeviceIntake::computerName): ACT_0015 queda ACT-0015.
const nombreWindows = placa => { const n = String(placa || '').toUpperCase().replace(/[^A-Z0-9-]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 15); return /^(?![0-9]+$)[A-Z0-9-]{1,15}$/.test(n) ? n : null; };

/** Lo propio del equipo. Lo que le pasa a más de la mitad de la empresa se ve en Módulos y en la ficha del equipo. */
function revisar(d) {
  const propias = d.failures.filter(f => !f.common).map(f => f.reason === 'release_rolled_back' ? 'Devuelto de versión' : f.name);
  const avisos = [];
  if (d.lost_at) avisos.push(mini('falla', 'Perdido'));
  if (d.state === 'silent') avisos.push(html`${d.last_seen_at ? `Sin conectar desde ${hace(d.last_seen_at)}` : 'Nunca se ha conectado'}`);
  if (propias.length) avisos.push(html`${propias.slice(0, 2).join(', ')}${propias.length > 2 ? ` y ${propias.length - 2} más` : ''}`);
  if (d.release_ring === 'pausado') avisos.push('Versión pausada');
  return avisos.length ? html`${avisos.map((a, i) => html`${i ? html`<br>` : ''}${a}`)}` : html`<span class="tenue">Nada</span>`;
}

export function abrir(main, filtro, { empresaDe, titulo }) {
  let version = 0, cerrada = false, espera = 0, filas = [], siguiente = null, r = null, sol = null, mas = null, abierta = null, aviso = '';
  const todas = !filtro.tenant_id, $ = s => main.querySelector(s);
  titulo(empresaDe(filtro.tenant_id) ? `Equipos de ${empresaDe(filtro.tenant_id).name}` : 'Equipos');
  pintar(main, html`<div id="cabeza"><h1>Equipos</h1></div>
    <div class="barra grande"><label>Nombre del equipo, placa o persona<input id="q" type="search" autocomplete="off" maxlength="120" value="${vista.q}"></label>
      <div class="origenes" role="group" aria-label="Filtrar equipos" id="chips"></div></div>
    <div id="aprobar"></div><div id="lista" aria-live="polite">${cargando('Buscando equipos…')}</div>`);

  function cabeza() {
    const c = r.counts, v = r.versions.map(x => `${num(x.devices)} en ${x.version}`), versiones = v.length > 1 ? `${v.slice(0, -1).join(', ')} y ${v.at(-1)}` : v[0];
    pintar($('#cabeza'), html`<h1>${num(c.online)} de ${num(c.total)} equipos están conectados</h1><p class="entrada">${num(c.day)} se conectaron en las últimas 24 horas y ${num(c.silent)} llevan ${num(r.silent_days)} días o más sin hacerlo.${v.length ? ` Versiones del agente: ${versiones}.` : ''}${r.calculated_at ? ` Fallas calculadas ${hace(r.calculated_at)}.` : ''}</p>`);
  }
  function chips() {
    const foco = document.activeElement?.dataset?.filtro, c = r.counts;
    const lista = [['', 'Todos', c.total], ...(c.pending_requests === null ? [] : [[APROBAR, 'Por aprobar', c.pending_requests]]), ['rolled_back', 'Devueltos de versión', c.rolled_back], ['silent', `Sin conectar ${r.silent_days} días`, c.silent],
      ...(c.lost || vista.filtro === 'lost' ? [['lost', 'Perdidos', c.lost]] : []), ...(c.paused || vista.filtro === 'paused' ? [['paused', 'Pausados', c.paused]] : [])];
    pintar($('#chips'), html`${lista.map(([k, texto, n]) => html`<button type="button" data-filtro="${k}" aria-pressed="${vista.filtro === k ? 'true' : 'false'}">${texto} <b>${num(n)}</b></button>`)}`);
    if (foco !== undefined) main.querySelector(`[data-filtro="${foco}"]`)?.focus();
  }
  function lista() {
    if (vista.filtro === APROBAR) { pintar($('#lista'), ''); return; }
    const fallo = r.failed.length ? html`<ul class="fallas avisos"><li class="aviso"><div><h3>No se pudo leer ${r.failed.map(f => f.name).join(', ')}</h3><p>Las demás empresas sí se muestran.</p></div></li></ul>` : '';
    pintar($('#lista'), html`${fallo}${filas.length ? html`<section class="grupo"><h2>Equipos</h2>${tabla('Equipos', 'pila', ['Equipo', 'Persona', 'Estado', 'Agente', 'Último contacto', 'Qué revisar'], filas.map(d => html`<tr><th scope="row"><a href="#/e/${d.tenant_id}/${d.id}">${d.hostname}</a><small>${d.asset_code || 'Sin placa'}</small></th>
        <td data-col="Persona"><a href="#/p/${d.tenant_id}/${d.user.id}">${d.user.name}</a><small>${[todas ? d.tenant_name : null, d.firm?.name].filter(Boolean).join(', ')}</small></td><td><span class="estado ${CONTACTO[d.state][0]}">${CONTACTO[d.state][1]}</span></td><td data-col="Agente">${d.agent_version}</td><td data-col="Último contacto">${hace(d.last_seen_at)}</td><td data-col="Qué revisar">${revisar(d)}</td></tr>`))}
        ${siguiente ? html`<p class="mas"><button type="button" id="mas">Cargar más</button></p>` : ''}</section>` : vacio('Ningún equipo coincide', 'Cambia la búsqueda o el filtro.', html`<button type="button" id="limpiar">Quitar filtros</button>`)}`);
  }
  async function buscar(sigue = false, callada = false) {
    const esta = ++version;
    if (vista.filtro !== APROBAR && !sigue && !callada) pintar($('#lista'), cargando('Buscando equipos…'));
    try {
      const x = await datos.equipos({ ...filtro, filter: vista.filtro === APROBAR ? '' : vista.filtro, q: vista.q.trim(), cursor: sigue ? siguiente : '' });
      if (cerrada || esta !== version) return;
      filas = sigue ? [...filas, ...x.data] : x.data; siguiente = x.next_cursor; r = x;
      cabeza(); chips(); lista();
      if (!sigue && !callada) solicitudes();
    } catch (e) {
      if (cerrada || esta !== version) return;
      pintar($('#lista'), error(`Keeper no respondió. ${errorMessage(e)} Los equipos siguen enviando; esto solo afecta a esta pantalla.`, 'buscar'));
    }
  }

  // ---- Por aprobar ----------------------------------------------------------------------------------------------------
  async function solicitudes(otraVez = false) {
    const visible = r.counts.pending_requests !== null && ['', APROBAR].includes(vista.filtro) && !vista.q.trim();
    if (!visible) { abierta = null; pintar($('#aprobar'), ''); return; }
    if (sol && !otraVez) { pintarSolicitudes(); return; }
    if (!sol) pintar($('#aprobar'), cargando('Leyendo los equipos por aprobar…'));
    try { const x = await datos.solicitudes({ tenant_id: filtro.tenant_id }); if (cerrada) return; sol = x.data; mas = x.next_cursor; pintarSolicitudes(); }
    catch (e) { if (!cerrada) pintar($('#aprobar'), error(`No se pudieron leer los equipos por aprobar. ${errorMessage(e)}`, 'solicitudes')); }
  }
  const decision = s => abierta.modo === 'rechazar'
    ? html`<div class="guardar grave"><p>¿Rechazar el alta de <b>${s.hostname}</b>? El equipo no quedará en Keeper.</p><button type="button" data-hacer="rechazar" class="peligroso">Rechazar el equipo</button><button type="button" data-hacer="cancelar">Cancelar</button><p class="tenue" role="alert" data-error></p></div>`
    : html`<form class="forma" novalidate data-aprobar>${s.suggested_user_name ? html`<p class="ancho">A nombre de <b>${s.suggested_user_name}</b>${s.recovers ? '. Es el mismo equipo de antes: se recupera y no se crea otro' : s.moves_device ? `. ${s.same_device.hostname} pasa de ${s.same_device.user.name} a ${s.suggested_user_name} con su historial; no se crea otro` : ''}.</p>` : ''}${s.same_device && !s.recovers && !s.moves_device ? html`<p class="ancho">${mini('aviso', html`Ese número de serie es de ${s.same_device.hostname}, de ${s.same_device.user.name}. Si lo apruebas quedarían dos equipos activos.`)}</p>` : ''}
        ${s.claimed_document ? html`<p class="ancho">Cédula que escribió: <b>${s.claimed_document}</b></p>` : ''}
        <label>${s.suggested_user_name ? 'Otra persona: cédula o correo' : 'Cédula o correo de la persona'}<input name="person" maxlength="254" autocomplete="off"></label><label>Placa, si tiene<input name="asset" maxlength="40" autocomplete="off" value="${s.asset_code || ''}"></label>
        <p class="ancho" data-nombre></p><label class="linea" data-reinicio hidden><input type="checkbox" name="restart"> Reiniciar con aviso de 5 minutos para cambiarle el nombre ya</label>
        <span class="par"><button type="submit" class="primario">Aprobar el equipo</button><button type="button" data-hacer="cancelar">Cancelar</button></span><p class="ancho" role="alert" data-error></p></form>`;
  function pintarSolicitudes() {
    const fila = s => { const [porque, hacer] = t.alerta(s); return html`<tr data-sol="${s.id}"><th scope="row">${s.hostname}<small>Agente ${s.agent_version}${todas ? `. ${s.tenant_name}` : ''}</small></th><td data-col="Pide asignarse a">${s.suggested_user_name || 'Sin nombre'}</td><td>${porque}<small>${s.same_device ? `${s.recovers && s.same_device.hostname !== s.hostname ? `Antes se llamaba ${s.same_device.hostname} y es` : `Está inscrito como ${s.same_device.hostname},`} de ${s.same_device.user.name}. Último contacto: ${hace(s.same_device.last_seen_at)}. ${s.recovers && s.match_kind === 'document' ? 'Suele pasar al reinstalar Windows o cambiar el disco. ' : ''}` : ''}Espera desde ${hace(s.created_at)}; volvió a pedirlo ${hace(s.last_seen_at)}</small></td><td data-col="Qué hacer">${hacer}</td>
      <td><span class="par"><button type="button" data-modo="aprobar" aria-expanded="${abierta?.id === s.id && abierta.modo === 'aprobar' ? 'true' : 'false'}">Aprobar</button><button type="button" data-modo="rechazar" aria-expanded="${abierta?.id === s.id && abierta.modo === 'rechazar' ? 'true' : 'false'}">Rechazar</button></span></td></tr>${abierta?.id === s.id ? html`<tr data-decide="${s.id}"><td colspan="5">${decision(s)}</td></tr>` : ''}`; };
    pintar($('#aprobar'), html`<section class="grupo"><h2>Por aprobar <span class="cuenta">${num(sol.length)}${mas ? ' o más' : ''}</span></h2><p class="ayuda">Equipos que instalaron Keeper y esperan una decisión. Primero el que más espera.</p>${aviso ? html`<p class="nota" role="status" tabindex="-1">${aviso}</p>` : ''}
      ${sol.length ? tabla('Equipos por aprobar', 'pila', ['Equipo', 'Pide asignarse a', 'Por qué está detenido', 'Qué hacer', 'Decisión'], sol.map(fila)) : html`<p class="nada">No queda ninguno por aprobar.</p>`}<p class="nota">El instalador, las llaves y los equipos esperados siguen en <a href="/alta.php">el panel actual</a>.</p></section>`);
  }
  function abrirDecision(id, modo) {
    abierta = abierta?.id === id && abierta.modo === modo ? null : { id, modo }; pintarSolicitudes();
    if (!abierta) { main.querySelector(`[data-sol="${id}"] [data-modo="${modo}"]`)?.focus(); return; }
    const caja = main.querySelector(`[data-decide="${id}"]`); (caja.querySelector('input[name=person]') || caja.querySelector('button')).focus(); placa();
  }
  function placa() {
    const f = main.querySelector('[data-aprobar]'); if (!f) return;
    const s = sol.find(x => x.id === abierta.id), valor = f.asset.value.trim(), nombre = nombreWindows(valor), puede = !!nombre && t.desde(s.agent_version, '4.0.17');
    f.querySelector('[data-nombre]').textContent = !valor ? '' : nombre ? `El equipo pasará a llamarse ${nombre} en su próximo reinicio${puede ? ', o antes si marcas la casilla' : ''}.` : 'Esta placa no sirve como nombre de Windows: no se cambiará el nombre.';
    f.querySelector('[data-reinicio]').hidden = !puede; if (!puede) f.restart.checked = false;
  }
  async function decidir(s, modo, f) {
    const caja = main.querySelector(`[data-decide="${s.id}"]`), dice = texto => { caja.querySelector('[data-error]').textContent = texto; }, boton = caja.querySelector(modo === 'aprobar' ? 'button[type=submit]' : '[data-hacer=rechazar]');
    if (boton.disabled) return;
    if (modo === 'aprobar') {
      const falta = !f.person.value.trim() && !s.suggested_user_id; f.person.setAttribute('aria-invalid', String(falta));
      if (falta) { dice('Escribe la cédula o el correo de la persona.'); f.person.focus(); return; }
    }
    boton.disabled = true; dice('');
    try {
      if (modo === 'aprobar') await datos.aprobar(s.tenant_id, s.id, { person: f.person.value.trim() || null, asset_code: f.asset.value.trim() || null, ...(f.restart.checked ? { restart_with_notice: true } : {}) });
      else await datos.rechazar(s.tenant_id, s.id);
      if (cerrada) return;
      aviso = modo === 'aprobar' ? `${s.hostname} aprobado. Falta que el equipo se conecte: suele tardar unos minutos.` : `${s.hostname} rechazado.`;
      abierta = null; await solicitudes(true); if (cerrada) return; buscar(false, true); $('#aprobar [role=status]')?.focus({ preventScroll: true });
    } catch (e) {
      if (cerrada) return;
      if (e.status === 409 && !e.problem?.detail) { aviso = `Otra persona ya decidió sobre ${s.hostname}. La lista está al día.`; abierta = null; await solicitudes(true); $('#aprobar [role=status]')?.focus({ preventScroll: true }); return; }
      boton.disabled = false; dice(t.errorAprobar(e, errorMessage(e))); if (modo === 'aprobar' && /^person_/.test(e.problem?.detail || '')) { f.person.setAttribute('aria-invalid', 'true'); f.person.focus(); }
    }
  }

  const clic = e => {
    const chip = e.target.closest('[data-filtro]'), modo = e.target.closest('[data-modo]'), hacer = e.target.closest('[data-hacer]'), re = e.target.closest('[data-reintentar]');
    if (chip) { vista.filtro = chip.dataset.filtro; if (r) chips(); buscar(); }
    else if (modo) abrirDecision(modo.closest('[data-sol]').dataset.sol, modo.dataset.modo);
    else if (hacer) { const id = hacer.closest('[data-decide]').dataset.decide; if (hacer.dataset.hacer === 'cancelar') abrirDecision(id, abierta.modo); else decidir(sol.find(s => s.id === id), 'rechazar'); }
    else if (re) { if (re.dataset.reintentar === 'solicitudes') solicitudes(true); else buscar(); }
    else if (e.target.id === 'mas') { e.target.disabled = true; buscar(true); }
    else if (e.target.id === 'limpiar') { vista.q = ''; vista.filtro = ''; $('#q').value = ''; buscar(); $('#q').focus(); }
  };
  const teclear = e => { if (e.target.id === 'q') { vista.q = e.target.value; clearTimeout(espera); espera = setTimeout(() => buscar(), 300); } else if (e.target.name === 'asset') placa(); else if (e.target.name === 'person') e.target.setAttribute('aria-invalid', 'false'); };
  const enviar = e => { const f = e.target.closest('[data-aprobar]'); if (!f) return; e.preventDefault(); decidir(sol.find(s => s.id === abierta.id), 'aprobar', f); };
  main.addEventListener('click', clic); main.addEventListener('input', teclear); main.addEventListener('submit', enviar);
  buscar();
  return { cerrar() { cerrada = true; clearTimeout(espera); main.removeEventListener('click', clic); main.removeEventListener('input', teclear); main.removeEventListener('submit', enviar); } };
}
