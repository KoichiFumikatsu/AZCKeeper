// Módulos: qué falla, en qué paso y en cuántos equipos. Lee lo que el servidor dejó calculado; no calcula nada.
import { errorMessage } from '/assets/api.js';
import { html, pintar, cargando, error, vacio, num, plano, cuando, hace, marca } from '/assets/motor/piezas.js';
import * as datos from '/assets/motor/datos.js';
import * as t from '/assets/motor/textos.js';

export const ESTADO = { failing: ['falla', 'Con fallas'], ok: ['bien', 'Trae datos'], off: ['apagado', 'Apagado o sin uso'], unknown: ['sin', 'No se pudo calcular'] };
export const ORIGEN = { device: 'Viene del equipo', server: 'Lo calcula el servidor', external: 'Viene de otro sistema' };
export const PASOS = ['Se captura', 'Se envía', 'Se guarda', 'Se calcula', 'Llega al Portal'];
export const PASO = { ok: ['ok', 'bien'], warn: ['aviso', 'con aviso'], failing: ['falla', 'falla aquí'], off: ['apagado', 'apagado'], na: ['na', 'no aplica'], unknown: ['apagado', 'no se pudo calcular'] };
const GRUPOS = [['unknown', 'No se pudo calcular', 'El servidor no logró leer el dato. No significa que esté bien ni que falle.'], ['failing', 'Con fallas', 'Algo no llega, se corta o el equipo reporta un error.'], ['ok', 'Traen datos', 'El dato llega hasta donde debe llegar.'], ['off', 'Apagados o sin uso', 'No hay dato porque nadie lo ha encendido o usado. No es un error.']];
const vista = { q: '', origen: '' };

export const estado = s => html`<span class="estado ${ESTADO[s][0]}">${ESTADO[s][1]}</span>`;
export const equipos = m => m.expected === null ? (m.with_data === null ? html`<span class="tenue">No depende de equipos</span>` : html`<strong>${num(m.with_data)}</strong> personas`) : html`<strong>${num(m.with_data ?? 0)}</strong> de ${num(m.expected)}`;
export const camino = m => html`<span class="camino" role="img" aria-label="${m.steps.map((p, i) => `${PASOS[i]}: ${PASO[p.state][1]}`).join(', ')}">${m.steps.map((p, i) => html`<span class="nodo ${PASO[p.state][0]}" title="${PASOS[i]}: ${PASO[p.state][1]}">${marca(PASO[p.state][0])}</span>`)}</span>`;
/** Aviso de cálculo atrasado o sin calcular; vacío si está al día. */
export const atraso = r => r.calculated_at === null ? html`<ul class="fallas avisos"><li class="aviso">${marca('aviso')}<div><h3>Todavía no se ha calculado</h3><p>La tarea corre cada 10 minutos. Si sigue así, no está programada en el servidor.</p></div></li></ul>`
  : r.stale ? html`<ul class="fallas avisos"><li class="aviso">${marca('aviso')}<div><h3>El cálculo está atrasado</h3><p>El último fue ${hace(r.calculated_at)} (${cuando(r.calculated_at)}). Lo que ves puede haber cambiado.</p></div></li></ul>` : '';

export function abrir(main, filtro, { empresas, empresaDe, titulo }) {
  let cerrada = false, r = null;
  const empresa = empresaDe(filtro.tenant_id), $ = s => main.querySelector(s);
  titulo('Módulos');

  function lista() {
    const ver = r.data.filter(m => (!vista.origen || m.origin === vista.origen) && (!vista.q || plano([m.name, m.brings, m.from, ...m.failures.map(f => t.falla(f, m.code)[0])].join(' ')).includes(plano(vista.q))));
    const fila = m => html`<li><a class="fila" href="#/m/${m.code}"><span class="c-n"><strong>${m.name}</strong><small>${m.brings}</small></span><span class="c-de"><em>De dónde viene: </em>${m.from}<small>${ORIGEN[m.origin]}</small></span>${camino(m)}
      <span class="c-eq"><em>Equipos con dato: </em>${equipos(m)}<small>Último: ${m.last_data_at ? hace(m.last_data_at) : 'sin fecha'}</small></span>
      <span class="c-f"><em>${m.state === 'off' ? 'Motivo: ' : 'Qué falla: '}</em>${m.failures.length ? t.falla(m.failures[0], m.code)[0] : html`<span class="tenue">Nada</span>`}</span></a></li>`;
    pintar($('#lista'), ver.length ? GRUPOS.map(([e, nombre, ayuda]) => {
      const g = ver.filter(m => m.state === e); if (!g.length) return '';
      return html`<section class="grupo ${ESTADO[e][0]}"><h2>${nombre} <span class="cuenta">${g.length}</span></h2><p class="ayuda">${ayuda}</p><div class="encabezado" aria-hidden="true"><span>Módulo y lo que trae</span><span>De dónde viene</span><span class="pasos">${PASOS.map(p => html`<i>${p}</i>`)}</span><span>Equipos con dato</span><span>Qué falla</span></div><ul class="filas">${g.map(fila)}</ul></section>`;
    }) : vacio('Ningún módulo coincide', 'Cambia la búsqueda o el origen.', html`<button type="button" id="limpiar">Quitar filtros</button>`));
  }
  function origenes() {
    const foco = document.activeElement?.dataset?.origen;
    pintar($('#origenes'), [['', 'Todos'], ...Object.entries(ORIGEN)].map(([k, n]) => html`<button type="button" data-origen="${k}" aria-pressed="${vista.origen === k ? 'true' : 'false'}">${n}</button>`));
    if (foco !== undefined) main.querySelector(`[data-origen="${foco}"]`).focus();
  }
  async function leer() {
    pintar(main, html`<h1>Módulos</h1>${cargando('Leyendo los módulos…')}`);
    try { r = await datos.modulos(filtro.tenant_id); }
    catch (e) { if (!cerrada) pintar(main, html`<h1>Módulos</h1>${error(`No se pudo leer el estado de los módulos. ${errorMessage(e)} Los equipos siguen enviando; esto solo afecta a esta pantalla.`, 'modulos')}`); return; }
    if (cerrada) return;
    const n = e => r.data.filter(m => m.state === e).length, personas = (empresa ? [empresa] : empresas).reduce((s, e) => [s[0] + e.sending_today, s[1] + e.people], [0, 0]);
    pintar(main, html`<h1>${r.data.length ? `${n('failing')} de ${r.data.length} módulos tienen algo fallando` : 'Módulos'}</h1>
      <p class="entrada">${r.data.length ? `${n('ok')} traen datos y ${n('off')} están apagados o sin uso. ` : ''}${num(personas[0])} de ${num(personas[1])} personas enviaron datos hoy. <a href="#/personas">Mira las ${num(personas[1] - personas[0])} que no</a>.${r.calculated_at ? html` Calculado ${hace(r.calculated_at)}.` : ''}</p>${atraso(r)}
      ${r.data.length ? html`<div class="barra"><label>Buscar módulo o dato<input id="mq" type="search" autocomplete="off" value="${vista.q}"></label><div class="origenes" role="group" aria-label="Filtrar por origen" id="origenes"></div></div><div id="lista"></div>` : ''}`);
    if (r.data.length) { origenes(); lista(); }
  }
  const clic = e => {
    const o = e.target.closest('[data-origen]');
    if (o) { vista.origen = o.dataset.origen; origenes(); lista(); }
    else if (e.target.id === 'limpiar') { vista.q = vista.origen = ''; $('#mq').value = ''; origenes(); lista(); $('#mq').focus(); }
    else if (e.target.closest('[data-reintentar]')) leer();
  };
  const teclear = e => { if (e.target.id === 'mq') { vista.q = e.target.value; lista(); } };
  main.addEventListener('click', clic); main.addEventListener('input', teclear); leer();
  return { cerrar() { cerrada = true; main.removeEventListener('click', clic); main.removeEventListener('input', teclear); } };
}
