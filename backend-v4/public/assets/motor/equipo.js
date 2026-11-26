// Ficha de un equipo: qué le falla, sus datos, quién lo ha tenido y su registro. Cada sección se lee por separado.
import { errorMessage } from '/assets/api.js';
import { html, pintar, cargando, error, num, cuando, hace, hecho, marca, mini, fuente, tabla } from '/assets/motor/piezas.js';
import * as datos from '/assets/motor/datos.js';
import * as t from '/assets/motor/textos.js';
import { inventario } from '/assets/motor/inventario.js';
import { CONTACTO } from '/assets/motor/equipos.js';

const NIVEL = { info: ['espera', 'Información'], warn: ['aviso', 'Aviso'], error: ['falla', 'Error'] };
const ANILLO = { stable: 'Estable', pruebas: 'Pruebas', pausado: 'Pausado' };

export function abrir(main, { empresa, equipo }, { empresaDe, titulo }) {
  const zona = empresaDe(empresa)?.timezone, en = iso => cuando(iso, zona), $ = s => main.querySelector(s), volver = html`<a class="volver" href="#/equipos">Todos los equipos</a>`;
  let cerrada = false, d = null, ficha = null, nivel = '', lineas = [], sigue = null, gente = [], espera = 0, busqueda = 0;

  async function seccion(id, leer, pinta, callada = false) {
    const cuerpo = $(`#${id} .cuerpo`); if (!callada) pintar(cuerpo, cargando());
    try { const r = await leer(); if (cerrada) return null; pintar(cuerpo, pinta(r)); return r; }
    catch (e) { if (!cerrada) pintar(cuerpo, error(errorMessage(e), id)); return null; }
  }
  const caja = (id, nombre, ayuda) => html`<section id="${id}"><h2>${nombre}</h2>${ayuda ? html`<p class="ayuda">${ayuda}</p>` : ''}<div class="cuerpo">${cargando()}</div></section>`;

  async function empezar() {
    titulo('Equipo'); pintar(main, html`${volver}${cargando('Leyendo el equipo…')}`);
    try { d = await datos.equipoDe(empresa, equipo); }
    catch (e) { if (!cerrada) pintar(main, html`${volver}${error(`No se pudo leer el equipo. ${errorMessage(e)}`, 'equipo')}`); return; }
    if (cerrada) return;
    if (!d) { pintar(main, html`${volver}<div class="vacio"><strong>No encontramos este equipo</strong><p>Puede estar dado de baja o ser de otra empresa.</p></div>`); return; }
    titulo(d.hostname);
    pintar(main, html`${volver}<div id="cabecera">${cabecera()}</div>
      <section id="s-falla"><h2>Qué falla en este equipo</h2><div class="cuerpo">${fallas()}</div></section>
      ${caja('s-datos', 'Datos del equipo')}${caja('s-ordenes', 'Órdenes enviadas')}${caja('s-historia', 'Quién lo ha tenido')}
      <section id="s-asignar"><h2>Asignar a otra persona</h2><div class="cuerpo"></div></section><section id="s-perdido"><h2></h2><div class="cuerpo"></div></section>
      <section id="s-registro"><h2>Registro del equipo</h2><div class="origenes" role="group" aria-label="Filtrar el registro">${[['', 'Todo'], ['warn', 'Avisos'], ['error', 'Errores']].map(([k, n]) => html`<button type="button" data-nivel="${k}" aria-pressed="${nivel === k ? 'true' : 'false'}">${n}</button>`)}</div><div class="cuerpo">${cargando()}</div></section>`);
    pintarAsignar(); pintarPerdido(); leerDatos(); leerOrdenes(); leerHistoria(); leerRegistro();
  }
  const cabecera = () => html`<div class="titulo"><h1>${d.hostname}</h1><span class="estado ${CONTACTO[d.state][0]}">${CONTACTO[d.state][1]}</span></div>
      <p class="entrada">Lo tiene <a href="#/p/${d.tenant_id}/${d.user.id}">${d.user.name}</a>, de ${[d.tenant_name, d.firm?.name].filter(Boolean).join(', ')}. Último contacto: ${hace(d.last_seen_at)}. Agente ${d.agent_version}.</p>
      ${d.lost_at ? html`<ul class="fallas"><li class="falla">${marca('falla')}<div><h3>Marcado como perdido, ${en(d.lost_at)}</h3><p>${d.lost_reason}</p></div></li></ul>` : ''}`;
  /** Tras guardar se relee lo que cambia y se pinta en su lugar: rehacer la página la movería bajo el puntero. */
  async function refrescar() {
    const x = await datos.equipoDe(empresa, equipo).catch(() => null); if (cerrada) return false;
    if (!x) { empezar(); return false; }
    d = x; pintar($('#cabecera'), cabecera()); pintar($('#s-falla .cuerpo'), fallas());
    await Promise.all([leerDatos(true), leerOrdenes(true), leerHistoria(true)]);
    return !cerrada;
  }
  function fallas() {
    if (!d.failures.length) return html`<p class="nada">Nada, según el último cálculo de los módulos.</p>`;
    return html`<ul class="fallas">${d.failures.map(f => html`<li class="${f.common ? 'aviso' : 'falla'}">${marca(f.common ? 'aviso' : 'falla')}<div><h3><a href="#/m/${f.module}">${f.name}</a></h3><p>${t.razon(f.reason, f.amount, f.module)}</p>${f.common ? html`<p class="meta"><span>Le pasa a más de la mitad de los equipos de la empresa.</span></p>` : ''}</div></li>`)}</ul>`;
  }
  const leerDatos = async (callada = false) => { ficha = await seccion('s-datos', () => datos.equipo(empresa, equipo), x => inventario(x, hecho('Grupo de actualización', html`${ANILLO[d.release_ring]}${d.release_pause_reason ? html`<small>${d.release_pause_reason}</small>` : ''}`)), callada); };
  const leerOrdenes = (callada = false) => seccion('s-ordenes', () => datos.ordenes(empresa, equipo), r => html`${r.data.length ? html`<ol class="historial">${r.data.map(c => html`<li><time datetime="${c.created_at}">${en(c.created_at)}</time><span>${t.orden(c)}</span><small>Panel</small></li>`)}</ol>` : html`<p class="nada">Ninguna.</p>`}<p class="nota">Para reiniciar, apagar, bloquear o cambiar el nombre, usa <a href="/equipo.php?id=${equipo}">la ficha del panel actual</a>.</p>`, callada);
  const leerHistoria = (callada = false) => seccion('s-historia', () => datos.asignaciones(empresa, equipo), r => html`${fuente('asignaciones de Keeper')}<ol class="historial">${r.data.map(a => html`<li><time datetime="${a.starts_at}">${en(a.starts_at)}</time><span>${a.user ? a.user.name : 'Fuera de tu alcance'}${a.origin === 'panel' ? html`<small>${a.reason}</small>` : ''}</span><small>${a.origin === 'enrollment' ? 'Inscripción' : a.origin === 'handover' ? 'Entregado al inscribirse' : 'Panel'}${a.ends_at ? `, hasta ${en(a.ends_at)}` : ', hasta hoy'}</small></li>`)}</ol>`, callada);

  // ---- Registro ---------------------------------------------------------------------------------------------------------
  async function leerRegistro(sumar = false) {
    const cuerpo = $('#s-registro .cuerpo'), este = nivel; if (!sumar) pintar(cuerpo, cargando());
    try {
      const r = await datos.registroEquipo(empresa, equipo, { level: nivel, offset: sumar ? sigue : '' }); if (cerrada || este !== nivel) return;
      lineas = sumar ? [...lineas, ...r.data] : r.data; sigue = r.next_offset;
      pintar(cuerpo, lineas.length ? html`${fuente('lo que escribe el agente')}${tabla('Registro del equipo', '', ['Cuándo', 'Parte', 'Qué pasó', 'Nivel'], lineas.map(l => html`<tr><td>${en(l.at)}</td><td>${t.parte(l.component)}</td><td title="${l.code}">${t.suceso(l.code)}${l.error_code ? html`<small>${t.suceso(l.error_code)}</small>` : ''}</td><td>${mini(...NIVEL[l.level])}</td></tr>`))}${sigue !== null && sigue !== undefined ? html`<p class="mas"><button type="button" id="mas-registro">Cargar más</button></p>` : ''}` : html`<p class="nada">Nada registrado.</p>`);
    } catch (e) { if (!cerrada && este === nivel) pintar(cuerpo, error(errorMessage(e), 's-registro')); }
  }

  // ---- Asignar ----------------------------------------------------------------------------------------------------------
  function pintarAsignar(dicho = '') {
    gente = []; pintar($('#s-asignar .cuerpo'), html`${dicho ? html`<p class="nota" role="status">${dicho}</p>` : ''}<form class="forma" novalidate><label>Buscar persona<input name="q" type="search" maxlength="120" autocomplete="off"></label><label>Asignar a<select name="persona"><option value="">Escribe un nombre para buscar</option></select></label><label>Motivo, queda en la auditoría<input name="motivo" maxlength="500" autocomplete="off"></label><button type="submit">Asignar equipo</button><p class="ancho" role="alert" data-error></p></form><div id="confirmar"></div>`);
  }
  async function buscarGente(texto) {
    const esta = ++busqueda, lista = $('#s-asignar select'); if (!texto.trim()) return;
    try {
      const r = await datos.personas({ tenant_id: empresa, q: texto.trim() }); if (cerrada || esta !== busqueda) return;
      gente = r.data.filter(p => p.id !== d.user.id);
      pintar(lista, html`<option value="">${gente.length ? `${num(gente.length)}${r.next_cursor ? ' o más' : ''}: elige una` : 'Nadie coincide'}</option>${gente.map(p => html`<option value="${p.id}">${p.display_name}${p.area ? `, ${p.area.name}` : ''}</option>`)}`);
    } catch (e) { if (!cerrada && esta === busqueda) $('#s-asignar [data-error]').textContent = errorMessage(e); }
  }
  function revisarAsignar(f) {
    const p = gente.find(x => x.id === f.persona.value), motivo = f.motivo.value.trim(), dice = f.querySelector('[data-error]'); pintar($('#confirmar'), '');
    f.persona.setAttribute('aria-invalid', String(!p)); f.motivo.setAttribute('aria-invalid', String(!motivo));
    if (!p || !motivo) { dice.textContent = p ? 'Escribe el motivo.' : 'Busca y elige a quién se asigna.'; (p ? f.motivo : f.persona).focus(); return; }
    dice.textContent = '';
    pintar($('#confirmar'), html`<div class="guardar"><p role="status"><b>${d.hostname} pasa de ${d.user.name} a ${p.display_name}.</b> El total de hoy queda a nombre de ${d.user.name}; desde mañana cuenta para ${p.display_name}. Las órdenes pendientes se cancelan.${p.device ? html` ${p.display_name} ya tiene un equipo: ${p.device.hostname}.` : ''}</p><button type="button" class="primario" id="si-asignar">Sí, asignar</button><button type="button" id="no-asignar">Cancelar</button><p class="ancho" role="alert" data-error></p></div>`);
    $('#si-asignar').focus();
  }
  async function asignar(boton) {
    const f = $('#s-asignar form'), dice = $('#confirmar [data-error]'), p = gente.find(x => x.id === f.persona.value);
    boton.disabled = true; dice.textContent = '';
    try {
      ficha ??= await datos.equipo(empresa, equipo);
      await datos.asignar(empresa, equipo, ficha.version, { user_id: p.id, reason: f.motivo.value.trim() });
      if (cerrada) return;
      if (!await refrescar()) return;
      pintarAsignar(`Asignado a ${p.display_name}. El equipo entra solo en su próximo envío.`); $('#s-asignar input').focus({ preventScroll: true });
    } catch (e) {
      if (cerrada) return;
      boton.disabled = false; if (e.status === 412) ficha = await datos.equipo(empresa, equipo).catch(() => ficha);
      dice.textContent = e.status === 412 ? 'Otra persona cambió este equipo mientras lo mirabas. Revisa quién lo tiene y vuelve a intentarlo.' : errorMessage(e);
    }
  }

  // ---- Perdido ------------------------------------------------------------------------------------------------------------
  function pintarPerdido(dicho = '') {
    const abre = !d.lost_at; $('#s-perdido h2').textContent = abre ? 'Marcar como perdido' : 'Cerrar el caso de perdido';
    pintar($('#s-perdido .cuerpo'), html`${dicho ? html`<p class="nota" role="status">${dicho}</p>` : ''}<p class="ayuda">${!abre ? 'Al cerrar el caso, la ubicación vuelve a tomarse solo en el horario, si la regla está encendida.' : d.location_on ? 'Desde que lo marques se toma su ubicación a toda hora, también fuera del horario, hasta cerrar el caso.' : 'La ubicación de este equipo está apagada: marcarlo no trae ningún punto. Sirve para dejarlo señalado.'} Desde aquí no se bloquea ni se borra nada.</p>
      <form class="forma" novalidate>${abre ? html`<label>Qué pasó<input name="motivo" maxlength="500" autocomplete="off"></label>` : ''}<label>Escribe ${abre ? 'PERDIDO' : 'CERRAR'} para confirmar<input name="palabra" maxlength="20" autocomplete="off"></label><button type="submit" class="${abre ? 'peligroso' : ''}">${abre ? 'Marcar como perdido' : 'Cerrar el caso'}</button><p class="ancho" role="alert" data-error></p></form>`);
  }
  async function perdido(f) {
    const abre = !d.lost_at, palabra = abre ? 'PERDIDO' : 'CERRAR', dice = f.querySelector('[data-error]'), boton = f.querySelector('button'), motivo = abre ? f.motivo.value.trim() : '';
    if (boton.disabled) return;
    if (abre && !motivo) { dice.textContent = 'Escribe qué pasó.'; f.motivo.focus(); return; }
    if (f.palabra.value.trim() !== palabra) { dice.textContent = `Escribe ${palabra}, en mayúsculas.`; f.palabra.focus(); return; }
    boton.disabled = true; dice.textContent = '';
    try { await datos.perdido(empresa, equipo, { lost: abre, reason: motivo, confirmation: palabra }); if (cerrada || !await refrescar()) return; pintarPerdido(abre ? 'Quedó marcado como perdido.' : 'Caso cerrado.'); $('#s-perdido input').focus({ preventScroll: true }); }
    catch (e) { if (!cerrada) { boton.disabled = false; dice.textContent = e.status === 409 ? 'Otra persona ya lo marcó. Recarga la página.' : errorMessage(e); } }
  }

  const OTRA_VEZ = { equipo: empezar, 's-datos': () => leerDatos(), 's-ordenes': () => leerOrdenes(), 's-historia': () => leerHistoria(), 's-registro': () => leerRegistro() };
  const clic = e => {
    const n = e.target.closest('[data-nivel]'), re = e.target.closest('[data-reintentar]');
    if (n) { nivel = n.dataset.nivel; for (const b of main.querySelectorAll('[data-nivel]')) b.setAttribute('aria-pressed', String(b === n)); leerRegistro(); }
    else if (re) OTRA_VEZ[re.dataset.reintentar]?.();
    else if (e.target.id === 'mas-registro') { e.target.disabled = true; leerRegistro(true); }
    else if (e.target.id === 'si-asignar') { if (!e.target.disabled) asignar(e.target); }
    else if (e.target.id === 'no-asignar') { pintar($('#confirmar'), ''); $('#s-asignar form button').focus(); }
  };
  const teclear = e => { if (e.target.closest('#s-asignar') && e.target.name === 'q') { clearTimeout(espera); espera = setTimeout(() => buscarGente(e.target.value), 300); } };
  const enviar = e => { e.preventDefault(); if (e.target.closest('#s-asignar')) revisarAsignar(e.target); else if (e.target.closest('#s-perdido')) perdido(e.target); };
  main.addEventListener('click', clic); main.addEventListener('input', teclear); main.addEventListener('submit', enviar);
  empezar();
  return { cerrar() { cerrada = true; clearTimeout(espera); main.removeEventListener('click', clic); main.removeEventListener('input', teclear); main.removeEventListener('submit', enviar); } };
}
