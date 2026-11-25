// Ficha de una persona. Cada sección se lee y se pinta por separado: si una falla, las demás se ven. Los porcentajes y los
// tiempos son los de la API, sin volver a calcularlos: los mismos que recibe el Portal.
import { errorMessage } from '/assets/api.js';
import { html, pintar, cargando, error, hm, pct, num, plano, cuando, hora, hace, diaDe, fechaDia, correr, reloj, reloj12, minutosDe, marca, mini, fuente, tabla, hecho, SIN } from '/assets/motor/piezas.js';
import * as datos from '/assets/motor/datos.js';
import * as t from '/assets/motor/textos.js';
import { ESTADO } from '/assets/motor/personas.js';

const PERIODOS = { hoy: ['Hoy', 0, 1], ayer: ['Ayer', -1, 1], semana: ['Últimos 7 días', -6, 7] };
const SECCIONES = [['s-dias', 'Actividad'], ['s-pct', 'Porcentajes'], ['s-apps', 'Ventanas'], ['s-alc', 'Alcance'], ['s-ent', 'Entrega'], ['s-equipo', 'Equipo'], ['s-prot', 'Protección'], ['s-pres', 'Datos de la persona'], ['s-hist', 'Historial'], ['s-diag', 'Diagnóstico']];
const CLASES = ['productive', 'neutral', 'unproductive', 'unclassified'];
const SIN_RECONOCER = 'Página sin reconocer';
const PASO = 6;

export function abrir(main, { empresa, persona }, { empresaDe, titulo }) {
  const firma = empresaDe(empresa), zona = firma?.timezone, hoy = firma?.today || diaDe(new Date().toISOString(), zona);
  const en = iso => cuando(iso, zona), tiempo = { cuando: en };
  const vista = { periodo: 'hoy', q: '', clase: '', grupo: 'programa', filas: PASO };
  let cerrada = false, version = 0, p = null, ventanas = null, alcance = null, mira = null;
  const $ = s => main.querySelector(s);
  const rango = () => { const [, desde, dias] = PERIODOS[vista.periodo], a = correr(hoy, desde); return [a, correr(a, dias)]; };

  /** Lee y pinta una sección; con error, lo dice ahí mismo y deja reintentar. */
  async function seccion(id, leer, pinta, vigente = () => true) {
    const el = $(`#${id}`); if (!el) return null;
    const cuerpo = el.querySelector('.cuerpo'); pintar(cuerpo, cargando());
    try { const r = await leer(); if (cerrada || !vigente()) return null; pintar(cuerpo, pinta(r)); return r; }
    catch (e) { if (!cerrada && vigente()) pintar(cuerpo, error(errorMessage(e), id)); return null; }
  }
  const caja = (id, nombre) => html`<section id="${id}"><h2>${nombre}</h2><div class="cuerpo">${cargando()}</div></section>`;

  async function empezar() {
    titulo('Persona'); pintar(main, html`<a class="volver" href="#/personas">Todas las personas</a>${cargando('Leyendo a la persona…')}`);
    try { p = await datos.persona(empresa, persona); }
    catch (e) { if (!cerrada) pintar(main, html`<a class="volver" href="#/personas">Todas las personas</a>${error(`No se pudo leer a la persona. ${errorMessage(e)}`, 'persona')}`); return; }
    if (cerrada) return;
    if (!p) { pintar(main, html`<a class="volver" href="#/personas">Todas las personas</a><div class="vacio"><strong>No encontramos a esta persona</strong><p>Puede estar inactiva o ser de otra empresa.</p></div>`); return; }
    titulo(p.display_name);
    const aviso = p.state === 'no_device' ? ['falla', 'Sin equipo en Keeper', 'Instalar Keeper o marcar que no se monitorea.'] : p.state === 'silent' ? ['aviso', 'Su equipo no envía', `Último dato: ${hace(p.device.last_seen_at)}. Hoy no se ha conectado.`] : null;
    pintar(main, html`<a class="volver" href="#/personas">Todas las personas</a>
      <div class="titulo"><h1>${p.display_name}</h1><span class="estado ${ESTADO[p.state][0]}">${ESTADO[p.state][1]}</span></div>
      <p class="entrada">${[p.tenant_name, p.firm?.name].filter(Boolean).join(', ')}. ${[p.position?.name, p.site?.name].filter(Boolean).join(', ')}. Último dato del equipo: ${p.device ? hace(p.device.last_seen_at) : 'nunca'}. Última puerta: ${p.last_door_at ? en(p.last_door_at).replace(/\.$/, '') : 'no registra'}.</p>
      ${aviso ? html`<ul class="fallas"><li class="${aviso[0]}">${marca(aviso[0])}<div><h3>${aviso[1]}</h3><p>${aviso[2]}</p></div></li></ul>` : ''}
      <div class="mando"><div class="origenes" role="group" aria-label="Período">${Object.entries(PERIODOS).map(([k, [n]]) => html`<button type="button" data-periodo="${k}" aria-pressed="${k === vista.periodo ? 'true' : 'false'}">${n}</button>`)}</div>
        <nav class="indice" aria-label="Secciones de la ficha">${SECCIONES.map(([id, n]) => html`<button type="button" data-ir="${id}">${n}</button>`)}</nav></div>
      <div id="cifras"><div class="cuerpo">${cargando()}</div></div>
      <section id="s-bloques"><h2>El día en bloques</h2><div class="cuerpo">${cargando()}</div></section>
      ${caja('s-dias', 'Día por día')}${caja('s-pct', 'De dónde sale cada porcentaje')}${caja('s-apps', 'Ventanas usadas y cómo cuentan')}
      ${caja('s-alc', 'Alcance: qué tiene, si funciona y quién lo decide')}${caja('s-ent', 'Qué se entrega al Portal')}${caja('s-equipo', 'Equipo asignado')}${caja('s-prot', 'Protección del equipo')}${caja('s-pres', 'Datos de la persona')}${caja('s-hist', 'Historial')}<section id="s-diag"><h2>Diagnóstico por módulo</h2><div class="cuerpo"><p class="ayuda">Se lee al llegar aquí.</p></div></section>`);
    periodo(); leerAlcance(); leerEntrega(); leerEquipo(); leerProteccion(); leerOrdenes();
    // El diagnóstico se pide al llegar a su sección: la ficha ya usa 10 llamadas al abrir.
    mira = new IntersectionObserver(x => { if (x.some(e => e.isIntersecting)) leerDiagnostico(); }, { rootMargin: '0px' }); mira.observe($('#s-diag'));
  }

  // ---- Lo que depende del período: actividad, registro, bloques y ventanas ----------------------------------------------
  function periodo() {
    const esta = ++version, [desde, hasta] = rango(), vigente = () => esta === version;
    leerActividad(desde, hasta, vigente); leerVentanas(desde, hasta, vigente);
    const bloques = $('#s-bloques'); bloques.hidden = vista.periodo === 'semana';
    if (!bloques.hidden) seccion('s-bloques', () => datos.dia(empresa, persona, desde), pintarBloques, vigente);
  }
  async function leerActividad(desde, hasta, vigente) {
    for (const id of ['s-dias', 's-pct']) pintar($(`#${id} .cuerpo`), cargando());
    pintar($('#cifras .cuerpo'), cargando());
    let a;
    try { a = await datos.actividad(empresa, persona, desde, hasta); }
    catch (e) { if (!cerrada && vigente()) { pintar($('#cifras .cuerpo'), error(`No se pudo leer la actividad. ${errorMessage(e)}`, 'actividad')); for (const id of ['s-dias', 's-pct']) pintar($(`#${id} .cuerpo`), html`<p class="nada">Depende de la actividad, que no se pudo leer.</p>`); } return; }
    if (cerrada || !vigente()) return;
    pintar($('#cifras .cuerpo'), pintarCifras(a)); pintar($('#s-dias .cuerpo'), pintarDias(a));
    const conDatos = a.data.some(d => d.reported);
    let r = null;
    if (conDatos) { try { r = await datos.registro(empresa, persona, desde, hasta); } catch { r = null; } }
    if (!cerrada && vigente()) pintar($('#s-pct .cuerpo'), pintarPorcentajes(a, r));
  }
  function pintarCifras(a) {
    const s = a.totals, hay = a.data.some(d => d.reported), laborables = a.data.filter(d => d.expected_seconds > 0), vacios = laborables.filter(d => !d.reported).length;
    const tarde = a.data.filter(d => d.status === 'tarde').length, ultimo = [...a.data].reverse().find(d => d.first_activity);
    const cifra = (n, v, sub) => html`<div><dt>${n}</dt><dd>${hay ? v : SIN}</dd>${hay && sub ? html`<small>${sub}</small>` : ''}</div>`;
    return html`<dl class="cifras">${cifra('En uso', hm(s.active_seconds), s.after_hours_active_seconds ? html`${hm(s.after_hours_active_seconds)} fuera de horario` : '')}${cifra('Inactivo', hm(s.idle_seconds))}${cifra('Bloqueado', hm(s.locked_seconds))}${cifra('En llamada', hm(s.call_seconds), 'Incluida en el uso')}
      ${cifra('Productividad', pct(s.productivity_percent), s.workday_expected_seconds ? html`${hm(s.workday_productive_seconds)} de ${hm(s.workday_expected_seconds)} de jornada` : '')}${cifra('Llegadas tarde', tarde, ultimo ? `Primera actividad: ${hora(ultimo.first_activity, zona)}` : '')}</dl>
      ${vacios ? html`<p class="nota">${vacios} de ${laborables.length} ${laborables.length === 1 ? 'día laborable' : 'días laborables'} sin datos. No cuentan como cero.</p>` : ''}`;
  }
  function pintarDias(a) {
    const max = Math.max(36000, ...a.data.map(d => d.active_seconds + d.idle_seconds + (d.locked_seconds || 0)));
    const seg = (n, clase, v) => v ? html`<span class="seg ${clase}" data-ancho="${(100 * v / max).toFixed(1)}" data-tip="${n}: ${hm(v)}"></span>` : '';
    const filas = [...a.data].reverse().map(d => {
      const dia = fechaDia(d.day);
      if (!d.reported) return d.expected_seconds > 0
        ? html`<tr class="falla"><th scope="row">${dia}</th><td colspan="10">${mini('falla', `Sin datos: ${p.device ? 'el equipo no se conectó' : 'no tiene equipo en Keeper'}`)}</td></tr>`
        : html`<tr class="fila-vacia"><th scope="row">${dia}</th><td colspan="10">No laborable${t.NO_LABORABLE[d.non_working_reason] ? `: ${t.NO_LABORABLE[d.non_working_reason].toLowerCase()}` : ''}</td></tr>`;
      return html`<tr><th scope="row">${dia}</th><td class="reparto"><span class="apilada" role="img" aria-label="En uso ${hm(d.active_seconds)}, inactivo ${hm(d.idle_seconds)}, bloqueado ${d.locked_seconds === null ? 'sin datos' : hm(d.locked_seconds)}">${seg('En uso', 'uso', d.active_seconds)}${seg('Inactivo', 'inactivo', d.idle_seconds)}${seg('Bloqueado', 'bloqueado', d.locked_seconds)}</span></td>
        <td>${hm(d.active_seconds)}</td><td>${hm(d.idle_seconds)}</td><td>${hm(d.locked_seconds)}</td><td>${hm(d.call_seconds)}</td><td>${d.after_hours_active_seconds ? mini('aviso', hm(d.after_hours_active_seconds)) : hm(d.after_hours_active_seconds)}</td><td>${d.expected_seconds > 0 ? pct(d.productivity_percent) : html`<span class="tenue">No laborable</span>`}</td>
        <td>${d.first_activity ? hora(d.first_activity, zona) : SIN}</td><td>${d.last_activity ? hora(d.last_activity, zona) : SIN}</td><td>${d.status === 'tarde' ? mini('aviso', `${Math.round(d.late_seconds / 60)} min tarde`) : ['a_tiempo', 'temprano'].includes(d.status) ? 'A tiempo' : html`<span class="tenue">No aplica</span>`}</td></tr>`;
    });
    return html`${fuente('resumen de actividad del equipo, calculado cada 10 minutos')}${tabla('Día por día', 'dias', ['Día', 'Reparto', 'En uso', 'Inactivo', 'Bloqueado', 'En llamada', 'Fuera de horario', 'Productividad', 'Primera', 'Última', 'Llegada'], filas)}
      <p class="leyenda"><span class="uso">En uso</span><span class="inactivo">Inactivo</span><span class="bloqueado">Bloqueado</span></p>`;
  }
  function pintarPorcentajes(a, r) {
    if (!a.data.some(d => d.reported)) return html`<p class="nada">Sin datos en este período: no se calcula ningún porcentaje.</p>`;
    const s = a.totals, J = s.workday_expected_seconds, P = s.workday_productive_seconds, N = s.workday_neutral_seconds;
    const fila = (n, v, cuenta, como, ruta) => html`<tr><th scope="row">${n}</th><td class="fuerte">${pct(v)}</td><td>${cuenta}</td><td class="tenue">${como}</td><td><code>${ruta}</code></td></tr>`;
    const de = (x, y) => y ? html`${hm(x)} de ${hm(y)}` : html`<span class="tenue">Sin jornada</span>`;
    return html`${fuente('lo calcula el servidor con la actividad, las ventanas y el horario')}${tabla('Porcentajes', 'pct', ['Porcentaje', 'Valor', 'Cuenta', 'Cómo se calcula', 'Se entrega en'], [
      fila('Productividad', s.productivity_percent, de(P, J), 'En uso en lo productivo, sobre la jornada esperada', '/users/{id}/activity'),
      fila('Focus', s.focus_score, de(P + N, J), 'Productivo más neutral, sobre la jornada esperada', '/users/{id}/activity'),
      fila('Distracción', s.distraction_percent, s.focus_score === null ? html`<span class="tenue">Sin jornada</span>` : html`100 menos ${pct(s.focus_score)}`, 'Lo que falta para llegar a 100 desde el focus', '/users/{id}/activity'),
      fila('Registro frente a la jornada', r ? r.coverage_percent : null, r ? 'En uso, inactivo y bloqueado' : html`<span class="tenue">No se pudo leer</span>`, 'Tiempo registrado sobre la jornada', '/reports/productivity'),
      fila('Sin clasificar', s.unclassified_percent, s.window_active_seconds ? html`${hm(s.unclassified_seconds)} de ${hm(s.window_active_seconds)}` : SIN, 'Ventanas que nadie clasificó, sobre el tiempo en uso', '/users/{id}/activity')])}
      <p class="nota">La jornada es la del horario, sin almuerzo, festivos ni ausencias, y solo la parte que ya pasó. Un día sin datos no entra en la cuenta.</p>`;
  }
  function pintarBloques(d) {
    if (!d.blocks.length) return html`<p class="nada">Sin actividad registrada ese día.</p>`;
    const minuto = iso => { const [h, m] = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: d.timezone }).format(new Date(iso)).split(':').map(Number); return h * 60 + m; };
    const B = d.blocks.map(b => ({ a: minuto(b.started_at), b: Math.max(minuto(b.ended_at), minuto(b.started_at) + 1), kind: b.kind, fuera: b.kind === 'activity' && b.period === 'after_hours', texto: b.kind === 'activity' ? b.apps.map(x => x.app || x.process_name).join(', ') : 'Sin actividad del equipo' }));
    const ini = Math.floor(Math.min(420, ...B.map(b => b.a)) / 60) * 60, fin = Math.ceil(Math.max(1080, ...B.map(b => b.b)) / 60) * 60 + (B.some(b => b.b > 1080) ? 60 : 0), pos = m => (100 * (m - ini) / (fin - ini)).toFixed(2);
    const L = d.schedule?.lunch_start_local ? [minutosDe(d.schedule.lunch_start_local), minutosDe(d.schedule.lunch_end_local)] : null;
    const J = d.schedule ? [minutosDe(d.schedule.start_local), minutosDe(d.schedule.end_local)] : null, nombre = b => b.kind !== 'activity' ? 'Lejos del equipo' : b.fuera ? 'En uso, fuera de horario' : 'En uso', marcas = Array.from({ length: Math.floor((fin - ini) / 120) + 1 }, (_, i) => ini + i * 120).filter(m => m < fin);
    const ahora = vista.periodo === 'hoy' ? minuto(new Date().toISOString()) : null;
    return html`${fuente('teclado, mouse y ventana al frente del equipo')}<div class="dia" role="img" aria-label="${B.map(b => `${nombre(b)} de ${reloj(b.a)} a ${reloj(b.b)}`).join(', ')}"><div class="pista">${J && J[1] > J[0] ? html`<span class="jornada" data-desde="${pos(J[0])}" data-ancho="${(pos(J[1]) - pos(J[0])).toFixed(2)}"></span>` : ''}
      ${B.map(b => html`<span class="seg ${b.kind !== 'activity' ? 'lejos' : b.fuera ? 'fuera' : 'uso'}" data-desde="${pos(b.a)}" data-ancho="${(pos(b.b) - pos(b.a)).toFixed(2)}" data-tip="${nombre(b)}, ${reloj(b.a)} a ${reloj(b.b)}. ${b.texto}"></span>`)}
      ${L ? html`<span class="seg almuerzo" data-desde="${pos(L[0])}" data-ancho="${(pos(L[1]) - pos(L[0])).toFixed(2)}" data-tip="Almuerzo, ${reloj(L[0])} a ${reloj(L[1])}"></span>` : ''}${ahora !== null && ahora >= ini && ahora <= fin ? html`<span class="ahora" data-desde="${pos(ahora)}"></span>` : ''}</div>
      <div class="horas">${marcas.map(m => html`<span data-desde="${pos(m)}">${reloj(m).replace(':00', '')}</span>`)}</div></div>
      <p class="leyenda"><span class="uso">En uso</span>${B.some(b => b.fuera) ? html`<span class="fuera">Fuera de horario</span>` : ''}<span class="lejos">Lejos del equipo</span>${J ? html`<span class="jornada">Jornada</span>` : ''}${L ? html`<span class="almuerzo">Almuerzo</span>` : ''}</p>
      <details class="detalle"><summary>Ver los bloques en lista</summary>${tabla('Bloques del día', 'corta', ['Desde', 'Hasta', 'Estado', 'Qué había al frente'], B.map(b => html`<tr><th scope="row">${reloj(b.a)}</th><td>${reloj(b.b)}</td><td>${nombre(b)}</td><td>${b.texto}</td></tr>`))}</details>`;
  }

  // ---- Ventanas ----------------------------------------------------------------------------------------------------------
  async function leerVentanas(desde, hasta, vigente) {
    ventanas = null;
    const r = await seccion('s-apps', () => datos.ventanas(empresa, persona, desde, hasta), () => '', vigente);
    if (r) { ventanas = r.data.filter(v => v.active_seconds > 0 && v.category !== 'system'); pintarVentanas(); }
  }
  const porRevisar = v => v.site === SIN_RECONOCER || v.category === 'unclassified';
  function pintarVentanas() {
    const cuerpo = $('#s-apps .cuerpo'), total = ventanas.reduce((s, v) => s + v.active_seconds, 0);
    if (!total) { pintar(cuerpo, html`<p class="nada">Sin datos en este período.</p>`); return; }
    const programas = new Set(ventanas.map(v => v.process_name.toLowerCase())).size, suma = c => ventanas.filter(v => v.category === c).reduce((s, v) => s + v.active_seconds, 0);
    const revisar = ventanas.filter(porRevisar).reduce((s, v) => s + v.active_seconds, 0);
    const pagina = v => v.site || v.app, sirve = v => (!vista.clase || (vista.clase === 'revisar' ? porRevisar(v) : v.category === vista.clase)) && plano([v.app, v.process_name, v.site || ''].join(' ')).includes(plano(vista.q));
    const todas = ventanas.filter(sirve), grupos = new Map();
    for (const v of todas) { const k = vista.grupo === 'pagina' ? `${v.process_name.toLowerCase()} ${v.site || ''}` : v.process_name.toLowerCase(); if (!grupos.has(k)) grupos.set(k, []); grupos.get(k).push(v); }
    const lista = [...grupos.values()].map(h => ({ h, s: h.reduce((x, v) => x + v.active_seconds, 0) })).sort((a, b) => b.s - a.s), max = lista[0]?.s || 1;
    const ver = lista.slice(0, vista.filas), resto = lista.slice(vista.filas);
    const clase = c => html`<span class="clase ${t.CLASE[c][0]}">${t.CLASE[c][1]}</span>`;
    const detalle = h => h.length > 1 ? html`<details class="detalle"><summary>${num(h.length)} páginas</summary><ul>${h.map(v => html`<li>${pagina(v)}: ${hm(v.active_seconds)}, ${t.CLASE[v.category][1].toLowerCase()} (${t.QUIEN[v.category_source]})</li>`)}</ul></details>`
      : h[0].titles?.length ? html`<details class="detalle"><summary>${num(h[0].titles.length)} ${h[0].titles.length === 1 ? 'título' : 'títulos'}</summary><ul>${h[0].titles.map(x => html`<li>${x.title}: ${hm(x.active_seconds)}</li>`)}</ul></details>` : html`<span class="tenue">Sin títulos</span>`;
    const fila = ({ h, s }) => { const uno = h.length === 1, v = h[0]; return html`<tr><th scope="row">${vista.grupo === 'pagina' ? pagina(v) : v.app}<small>${vista.grupo === 'pagina' ? v.app : v.process_name}</small></th><td>${hm(s)}</td><td class="reparto"><span class="apilada"><span class="seg uso" data-ancho="${Math.max(1, 100 * s / max).toFixed(1)}" data-tip="${v.app}: ${hm(s)}"></span></span></td>
      <td>${uno ? clase(v.category) : `${h.length} páginas`}${h.some(porRevisar) ? html`<small class="rev">${marca('aviso')}Por revisar</small>` : ''}</td><td class="tenue">${uno ? t.QUIEN[v.category_source] : ''}</td><td>${detalle(h)}</td></tr>`; };
    const boton = (dato, k, texto, activo) => html`<button type="button" data-${dato}="${k}" aria-pressed="${activo ? 'true' : 'false'}">${texto}</button>`;
    pintar(cuerpo, html`${fuente('ventana al frente; el sitio lo deduce el servidor del título')}<p class="embudo">Todo el período cabe en <b>${num(programas)}</b> ${programas === 1 ? 'programa' : 'programas'}. Nunca se lista ventana por ventana.</p>
      <div class="apilada gruesa" role="img" aria-label="${CLASES.map(c => `${t.CLASE[c][1]} ${hm(suma(c))}`).join(', ')}">${CLASES.map(c => suma(c) ? html`<span class="seg c-${t.CLASE[c][0]}" data-ancho="${(100 * suma(c) / total).toFixed(1)}" data-tip="${t.CLASE[c][1]}: ${hm(suma(c))}"></span>` : '')}</div>
      <p class="leyenda">${CLASES.map(c => html`<span class="c-${t.CLASE[c][0]}">${t.CLASE[c][1]} ${Math.round(100 * suma(c) / total)} %</span>`)}</p>
      ${revisar ? html`<ul class="fallas"><li class="aviso">${marca('aviso')}<div><h3>${Math.round(100 * revisar / total)} % del tiempo tiene la clasificación por revisar</h3><p>Son páginas que Keeper no reconoce, que cuentan como su navegador, y programas que nadie clasificó.</p></div></li></ul>` : ''}
      <div class="barra"><label>Buscar programa o página<input id="vq" type="search" autocomplete="off" value="${vista.q}"></label><div class="origenes" role="group" aria-label="Filtrar por clasificación">${boton('clase', '', 'Todas', !vista.clase)}${CLASES.map(c => boton('clase', c, t.CLASE[c][1], vista.clase === c))}${boton('clase', 'revisar', 'Por revisar', vista.clase === 'revisar')}</div>
        <div class="origenes" role="group" aria-label="Agrupar">${boton('grupo', 'programa', 'Por programa', vista.grupo === 'programa')}${boton('grupo', 'pagina', 'Por página', vista.grupo === 'pagina')}</div></div>
      ${lista.length ? tabla('Ventanas', 'ventanas', [vista.grupo === 'pagina' ? 'Página o sitio' : 'Programa', 'En uso', 'Parte del tiempo', 'Cuenta como', 'Quién lo configuró', 'Detalle'], [...ver.map(fila), resto.length ? html`<tr><th scope="row">Otras (${num(resto.length)})</th><td>${hm(resto.reduce((s, g) => s + g.s, 0))}</td><td colspan="4"><button type="button" id="vmas">Ver todas</button></td></tr>` : '']) : html`<div class="vacio"><strong>Nada coincide</strong><p>Cambia la búsqueda o la clasificación.</p></div>`}
      <p class="nota">Productiva suma a productividad y a focus. Neutral y sin clasificar suman solo a focus. Poco productiva no suma a ninguna. Las ventanas del sistema no se cuentan.</p>`);
  }

  // ---- Lo que no depende del período -------------------------------------------------------------------------------------
  async function leerAlcance() {
    alcance = await seccion('s-alc', () => datos.alcance(empresa, persona), pintarAlcance);
    if (cerrada) return;
    pintar($('#s-pres .cuerpo'), alcance ? pintarDatos() : error('No se pudieron leer los datos de la persona.', 's-alc'));
  }
  function pintarAlcance(a) {
    const s = a.schedule, horario = s ? [['Entrada', reloj12(s.start_local)], ['Almuerzo', s.lunch_start_local ? `${reloj12(s.lunch_start_local)} a ${reloj12(s.lunch_end_local)}` : 'Sin almuerzo'], ['Salida', reloj12(s.end_local)], ['Margen de llegada', s.margin_minutes === null ? null : `${s.margin_minutes} min`], ['Días', s.days.map(d => t.DIAS[d]).join(', ')], ['Festivos', s.holiday_calendar]] : [['Horario', null]];
    return html`${fuente('funciones del cliente, plan de la persona, reglas y estado del agente')}<div class="dos">${tabla('Alcance', 'corta', ['Función', 'Estado', 'Quién lo decide', 'Motivo'], a.functions.map(f => html`<tr><th scope="row">${f.name}</th><td>${mini(t.ALCANCE[f.state][0], t.ALCANCE[f.state][1])}</td><td>${t.decide(f)}</td><td class="tenue">${t.motivo(f, tiempo)}</td></tr>`))}
      <div><dl class="hechos una">${horario.map(([n, v]) => hecho(n, v))}${hecho('Plan', a.plan?.name)}${hecho('Monitoreo', t.MONITOREO[a.monitoring])}</dl><p class="nota">Hoy las reglas se ponen por plataforma, empresa, sede, área, persona o equipo. Por firma llega en la fase 4.</p></div></div>`;
  }
  const pintarDatos = () => html`${fuente('AZC One y el panel')}<dl class="hechos">${hecho('Última entrada por puerta', p.last_door_at ? en(p.last_door_at) : 'No registra')}${hecho('Contrato', t.CONTRATO[alcance.employment_status] || alcance.employment_status)}${hecho('Cargo', p.position?.name)}${hecho('Área', p.area?.name)}${hecho('Sede', p.site?.name)}${hecho('Empresa', p.tenant_name)}${hecho('Firma', p.firm?.name)}${hecho('Empresa interna', p.company?.name)}${hecho('Jefe', alcance.boss?.name)}${hecho('Horario', alcance.schedule?.name)}${hecho('Plan', alcance.plan?.name)}${hecho('Monitoreo', t.MONITOREO[alcance.monitoring])}</dl>`;
  const leerEntrega = () => seccion('s-ent', () => datos.entrega(empresa, persona), r => html`${fuente('rutas de /portal/v1')}${tabla('Entrega al Portal', '', ['Dato', 'Ruta', 'Entrega', 'Detalle'], r.data.map(x => html`<tr><th scope="row">${t.dato(x.code)}</th><td>${x.route ? html`<code>${x.route}</code>` : html`<span class="tenue">Sin ruta</span>`}</td><td>${mini(t.ENTREGA[x.state][0], t.ENTREGA[x.state][1])}</td><td>${t.detalleEntrega(x)}${x.at ? html`<small>Último: ${en(x.at)}</small>` : ''}</td></tr>`))}`);
  const gb = n => n === null || n === undefined ? null : `${num(Math.round(n / 1073741824))} GB`;
  const K3 = k => !k ? null : k.running ? 'Corriendo' : k.installed ? 'Instalado, no corre' : k.installed === false ? 'No está' : null;
  function leerEquipo() {
    if (!p.device) { pintar($('#s-equipo .cuerpo'), html`<p class="nada">Esta persona no tiene ningún equipo en Keeper, así que no hay actividad que medir.</p>`); return; }
    seccion('s-equipo', () => datos.equipo(empresa, p.device.id), d => html`${fuente('inventario del agente (Windows y BIOS)')}<dl class="hechos">${hecho('Equipo', d.hostname)}${hecho('Código de activo', d.asset_code)}${hecho('Windows', d.os_edition)}${hecho('Procesador', d.cpu)}${hecho('Memoria', gb(d.ram_bytes))}${hecho('Disco', gb(d.disk_bytes))}${hecho('Versión del agente', d.agent_version)}${hecho('Último contacto', hace(d.last_seen_at))}${hecho('Reglas aplicadas', d.policy_version === null ? null : `Versión ${d.policy_version}`)}${hecho('Keeper 3', K3(d.legacy_k3))}${hecho('Smart App Control', { off: 'Apagado', on: 'Encendido', evaluation: 'En evaluación', unknown: null }[d.smart_app_control] ?? null)}</dl>${p.devices > 1 ? html`<p class="nota">Tiene ${num(p.devices)} equipos activos. Este es el de contacto más reciente.</p>` : ''}`);
  }
  async function leerProteccion() {
    if (!p.device) { pintar($('#s-prot .cuerpo'), html`<p class="nada">Sin equipo no hay controles que reportar.</p>`); return; }
    await seccion('s-prot', () => datos.proteccion(empresa, p.device.id).catch(e => { if (e.status === 404) return null; throw e; }), r => r === null ? html`<p class="nada">El equipo no ha enviado su primer reporte.</p>`
      : html`${fuente('estado que reporta el agente cada hora')}${tabla('Protección', '', ['Control', 'Estado', 'Detalle', 'Último reporte'], r.controls.map(c => { const [s, texto, detalle] = t.estadoControl(c); return html`<tr><th scope="row">${t.control(c.control_id)}</th><td>${mini(s, texto)}</td><td>${detalle}</td><td>${hace(r.observed_at)}</td></tr>`; }))}`);
  }
  async function leerOrdenes() {
    const pintaHistorial = r => {
      const H = [...(r?.data || []).map(c => [c.created_at, t.orden(c), 'Panel']), ...(p.device?.last_seen_at ? [[p.device.last_seen_at, 'Último contacto del equipo', 'Equipo']] : []), ...(p.last_door_at ? [[p.last_door_at, 'Última entrada por puerta', 'AZC One']] : [])].sort((a, b) => b[0].localeCompare(a[0]));
      return html`${H.length ? html`${fuente('órdenes, contacto del equipo y puertas')}<ol class="historial">${H.map(([at, que, quien]) => html`<li><time datetime="${at}">${en(at)}</time><span>${que}</span><small>${quien}</small></li>`)}</ol>` : html`<p class="nada">Nada registrado todavía.</p>`}${r?.next_cursor ? html`<p class="nota">Hay más órdenes; se ven en la ficha del equipo del panel actual.</p>` : ''}`;
    };
    if (!p.device) { pintar($('#s-hist .cuerpo'), pintaHistorial(null)); return; }
    await seccion('s-hist', () => datos.ordenes(empresa, p.device.id), pintaHistorial);
  }

  let pedido = false;
  async function leerDiagnostico() {
    if (pedido) return;
    pedido = true; mira?.disconnect();
    const r = await seccion('s-diag', () => datos.diagnostico(empresa, persona), d => {
      if (d.device_id === null) return html`<p class="nada">Sin equipo no hay diagnóstico.</p>`;
      if (!d.data.length) return html`<p class="nada">Todavía no se ha calculado. La tarea corre cada 10 minutos.</p>`;
      const n = s => d.data.filter(x => x.state === s).length, MARCA = { failing: 'falla', missing: 'aviso', off: 'espera', ok: 'ok' }, NOMBRE = { failing: 'Con falla', missing: 'No llega', off: 'Apagado', ok: 'Bien' };
      return html`<p class="ayuda">${n('failing') ? `${n('failing')} con falla` : 'Ninguno con falla'}, ${n('missing')} sin dato y ${n('off')} apagados. Calculado ${hace(d.calculated_at)}${d.stale ? ', está atrasado' : ''}.</p>${tabla('Diagnóstico por módulo', '', ['Módulo', 'Estado', 'Dato o motivo', 'Último dato'], d.data.map(x => html`<tr><th scope="row"><a href="#/m/${x.code}">${x.name}</a></th><td>${mini(MARCA[x.state], NOMBRE[x.state])}</td><td>${t.razon(x.reason, x.amount, x.code)}</td><td>${x.last_data_at ? hace(x.last_data_at) : 'nunca'}</td></tr>`))}`;
    });
    if (r === null) pedido = false;
  }

  // ---- Eventos -----------------------------------------------------------------------------------------------------------
  const OTRA_VEZ = { persona: empezar, actividad: () => periodo(), 's-bloques': () => periodo(), 's-apps': () => periodo(), 's-alc': leerAlcance, 's-ent': leerEntrega, 's-equipo': leerEquipo, 's-prot': leerProteccion, 's-hist': leerOrdenes, 's-diag': () => leerDiagnostico() };
  const clic = e => {
    const per = e.target.closest('[data-periodo]'), ir = e.target.closest('[data-ir]'), clase = e.target.closest('[data-clase]'), grupo = e.target.closest('[data-grupo]'), re = e.target.closest('[data-reintentar]');
    if (per && per.dataset.periodo !== vista.periodo) { vista.periodo = per.dataset.periodo; vista.filas = PASO; for (const b of main.querySelectorAll('[data-periodo]')) b.setAttribute('aria-pressed', String(b === per)); periodo(); }
    else if (ir) { if (ir.dataset.ir === 's-diag') leerDiagnostico(); const s = document.getElementById(ir.dataset.ir); s.scrollIntoView({ block: 'start' }); s.tabIndex = -1; s.focus({ preventScroll: true }); }
    else if (clase) { vista.clase = clase.dataset.clase; vista.filas = PASO; pintarVentanas(); main.querySelector(`[data-clase="${vista.clase}"]`).focus({ preventScroll: true }); }
    else if (grupo) { vista.grupo = grupo.dataset.grupo; vista.filas = PASO; pintarVentanas(); main.querySelector(`[data-grupo="${vista.grupo}"]`).focus({ preventScroll: true }); }
    else if (e.target.id === 'vmas') { vista.filas = Infinity; pintarVentanas(); }
    else if (re) OTRA_VEZ[re.dataset.reintentar]?.();
  };
  const teclear = e => { if (e.target.id !== 'vq') return; vista.q = e.target.value; vista.filas = PASO; const en = e.target.selectionStart; pintarVentanas(); const i = $('#vq'); i.focus({ preventScroll: true }); i.setSelectionRange(en, en); };
  main.addEventListener('click', clic); main.addEventListener('input', teclear);
  empezar();
  return { cerrar() { cerrada = true; version++; mira?.disconnect(); main.removeEventListener('click', clic); main.removeEventListener('input', teclear); } };
}
