// Un módulo: de dónde viene, hasta dónde llega, qué falla y en qué equipos.
import { errorMessage } from '/assets/api.js';
import { html, pintar, cargando, error, num, hace, marca, mini, tabla } from '/assets/motor/piezas.js';
import * as datos from '/assets/motor/datos.js';
import * as t from '/assets/motor/textos.js';
import { estado, equipos, atraso, ORIGEN, PASOS, PASO } from '/assets/motor/modulos.js';

const MARCA = { failing: 'falla', missing: 'aviso', off: 'espera', ok: 'ok' };
const NOMBRE = { failing: 'Con falla', missing: 'No llega', off: 'Apagado', ok: 'Bien' };

export function abrir(main, { codigo }, filtro, { titulo }) {
  let cerrada = false, r = null, filas = [], siguiente = null;
  const $ = s => main.querySelector(s), volver = html`<a class="volver" href="#/modulos">Todos los módulos</a>`;
  titulo('Módulo');

  const recorrido = m => html`<ol class="recorrido">${m.steps.map((p, i) => html`<li class="${PASO[p.state][0]}">${marca(PASO[p.state][0])}<b>${PASOS[i]}</b><span>${p.text}</span><small>${p.state === 'ok' ? 'Bien' : PASO[p.state][1][0].toUpperCase() + PASO[p.state][1].slice(1)}</small></li>`)}</ol>`;
  const falla = (f, m) => { const [nombre, texto, cuenta] = t.falla(f, m.code); return html`<li class="${f.warn ? 'aviso' : 'falla'}">${marca(f.warn ? 'aviso' : 'falla')}<div><h3>${nombre}</h3><p>${texto}</p><p class="meta">${cuenta ? html`<b>${cuenta}</b>` : ''}<span>Paso: ${PASOS[f.step]}</span></p></div></li>`; };
  function lista() {
    pintar($('#equipos'), html`${tabla('Equipos', '', ['Persona y equipo', 'Estado', 'Dato o motivo', 'Último dato'], filas.map(d => html`<tr><th scope="row">${d.user ? html`<a href="#/p/${d.tenant_id}/${d.user.id}">${d.user.name}</a>` : 'Sin persona'}<small><a href="#/e/${d.tenant_id}/${d.device_id}">${d.hostname}</a></small></th><td>${mini(MARCA[d.state], NOMBRE[d.state])}</td><td>${t.razon(d.reason, d.amount, codigo)}</td><td>${d.last_data_at ? hace(d.last_data_at) : 'nunca'}</td></tr>`))}
      ${siguiente ? html`<p class="mas"><button type="button" id="mas">Cargar más</button></p>` : ''}`);
  }
  async function leer() {
    pintar(main, html`${volver}${cargando('Leyendo el módulo…')}`);
    try { r = await datos.modulo(codigo, filtro.tenant_id); }
    catch (e) {
      if (cerrada) return;
      pintar(main, e.status === 404 ? html`${volver}<div class="vacio"><strong>Este módulo no está</strong><p>No existe o todavía no se ha calculado.</p></div>` : html`${volver}${error(`No se pudo leer el módulo. ${errorMessage(e)}`, 'modulo')}`);
      return;
    }
    if (cerrada) return;
    const m = r.module; filas = r.devices; siguiente = r.next_cursor; titulo(m.name);
    const suma = r.counts.failing + r.counts.missing + r.counts.off + r.counts.ok, datosDe = r.facts.map(f => t.hechos(f.facts)).filter(x => x.length)[0] || [];
    pintar(main, html`${volver}<div class="titulo"><h1>${m.name}</h1>${estado(m.state)}</div>
      <p class="entrada">${m.brings}. ${m.expected === null && m.with_data === null ? '' : html`${equipos(m)} con dato. `}Último dato: ${m.last_data_at ? hace(m.last_data_at) : 'sin fecha'}. ${ORIGEN[m.origin]}: ${m.from}.</p>${atraso(r)}
      <section><h2>De dónde viene y hasta dónde llega</h2>${recorrido(m)}</section>
      <section><h2>Qué está fallando</h2>${m.failures.length ? html`<ul class="fallas">${m.failures.map(f => falla(f, m))}</ul>` : html`<p class="nada">Nada por ahora.</p>`}</section>
      ${datosDe.length ? html`<section><h2>Datos que trae</h2>${tabla('Datos que trae', 'corta', ['Dato', 'Valor'], datosDe.map(([n, v]) => html`<tr><th scope="row">${n}</th><td>${v}</td></tr>`))}</section>` : ''}
      ${m.companies.length > 1 ? html`<section><h2>Por empresa</h2>${tabla('Por empresa', 'corta', ['Empresa', 'Estado'], m.companies.map(c => html`<tr><th scope="row">${c.name}</th><td>${estado(c.state)}</td></tr>`))}</section>` : ''}
      ${m.per_device && suma ? html`<section><h2>Equipo por equipo</h2><p class="ayuda">${num(r.counts.failing)} con falla, ${num(r.counts.missing)} sin dato, ${num(r.counts.off)} apagados y ${num(r.counts.ok)} bien. Primero los que fallan.</p><div id="equipos"></div></section>` : ''}`);
    if ($('#equipos')) lista();
  }
  async function mas(boton) {
    boton.disabled = true;
    try { const x = await datos.modulo(codigo, filtro.tenant_id, siguiente); if (cerrada) return; filas = [...filas, ...x.devices]; siguiente = x.next_cursor; lista(); }
    catch (e) { if (!cerrada) { boton.disabled = false; boton.textContent = `No se pudo cargar. ${errorMessage(e)} Volver a intentar`; } }
  }
  const clic = e => { if (e.target.id === 'mas') mas(e.target); else if (e.target.closest('[data-reintentar]')) leer(); };
  main.addEventListener('click', clic); leer();
  return { cerrar() { cerrada = true; main.removeEventListener('click', clic); } };
}
