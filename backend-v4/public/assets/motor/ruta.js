// Entrada del motor: comprueba la sesión, llena empresa y firma, lee la dirección y abre la pantalla.
import { api, readSession, goToLogin, refreshCsrf, errorMessage, isUuid } from '/assets/api.js';
import { html, pintar, cargando, error } from '/assets/motor/piezas.js';
import * as datos from '/assets/motor/datos.js';
import * as personas from '/assets/motor/personas.js';
import * as ficha from '/assets/motor/ficha.js';
import * as equipos from '/assets/motor/equipos.js';
import * as equipo from '/assets/motor/equipo.js';
import * as modulos from '/assets/motor/modulos.js';
import * as modulo from '/assets/motor/modulo.js';

const $ = id => document.getElementById(id);
const main = $('main'), marcaNombre = document.body.dataset.marca;
export const filtro = { tenant_id: '', firm_id: '' };
let empresas = [], pantalla = null;

export const titulo = texto => { document.title = `${texto}, ${marcaNombre}`; };
export const empresaDe = id => empresas.find(e => e.id === id) || null;

function leerRuta() {
  const [, nombre, empresa, persona] = location.hash.split('/');
  if (nombre === 'p' && isUuid(empresa) && isUuid(persona)) return { nombre, empresa, persona };
  if (nombre === 'e' && isUuid(empresa) && isUuid(persona)) return { nombre, empresa, equipo: persona };
  if (nombre === 'm' && /^[a-z0-9]{2,32}$/.test(empresa || '')) return { nombre, codigo: empresa };
  return { nombre: ['modulos', 'equipos'].includes(nombre) ? nombre : 'personas' };
}
function abrir() {
  const r = leerRuta();
  pantalla?.cerrar?.();
  const enModulos = ['modulos', 'm'].includes(r.nombre), enEquipos = ['equipos', 'e'].includes(r.nombre), extra = { empresas, empresaDe, titulo, elegir };
  for (const [id, aqui, sola] of [['nav-personas', !enModulos && !enEquipos, 'personas'], ['nav-equipos', enEquipos, 'equipos'], ['nav-modulos', enModulos, 'modulos']]) { if (aqui) $(id).setAttribute('aria-current', r.nombre === sola ? 'page' : 'true'); else $(id).removeAttribute('aria-current'); }
  $('caja-empresa').hidden = false; pintarFirmas(); if (enModulos) $('caja-firma').hidden = true;
  pantalla = r.nombre === 'p' ? ficha.abrir(main, r, extra) : r.nombre === 'm' ? modulo.abrir(main, r, filtro, extra) : r.nombre === 'modulos' ? modulos.abrir(main, filtro, extra) : r.nombre === 'equipos' ? equipos.abrir(main, filtro, extra) : r.nombre === 'e' ? equipo.abrir(main, r, extra) : personas.abrir(main, filtro, extra);
}
function pintarFirmas() {
  const firmas = empresaDe(filtro.tenant_id)?.firms || [];
  $('caja-firma').hidden = !firmas.length;
  pintar($('firma'), html`<option value="">Todas las firmas</option>${firmas.map(f => html`<option value="${f.id}">${f.name}</option>`)}`);
  $('firma').value = filtro.firm_id;
}
function elegir(empresa) {
  filtro.tenant_id = empresa; filtro.firm_id = ''; $('empresa').value = empresa; pintarFirmas();
  cambiar();
}
/** Con otra empresa o firma, una ficha deja de tener sentido: se vuelve a su lista. */
function cambiar() { const n = leerRuta().nombre; if (n === 'p' || n === 'e') location.hash = n === 'p' ? '#/personas' : '#/equipos'; else abrir(); }

$('empresa').addEventListener('change', e => elegir(e.target.value));
$('firma').addEventListener('change', e => { filtro.firm_id = e.target.value; cambiar(); });
addEventListener('hashchange', () => { abrir(); scrollTo(0, 0); main.focus({ preventScroll: true }); });
$('salir').addEventListener('click', async () => { try { await refreshCsrf(); await api('POST', '/auth/logout'); } finally { goToLogin(); } });

// Etiqueta al pasar por un tramo de una barra.
const globo = document.createElement('div'); globo.className = 'globo'; globo.hidden = true; document.body.append(globo);
document.addEventListener('pointermove', e => {
  const t = e.target.closest?.('[data-tip]'); globo.hidden = !t; if (!t) return;
  globo.textContent = t.dataset.tip;
  globo.style.left = `${Math.max(8, Math.min(innerWidth - globo.offsetWidth - 8, e.clientX - globo.offsetWidth / 2))}px`; globo.style.top = `${e.clientY - 44}px`;
});

async function empezar() {
  const sesion = readSession();
  if (!sesion) { goToLogin(); return; }
  if (!sesion.is_platform_admin) {
    pintar(main, html`<h1>Tu cuenta todavía usa el panel actual</h1><p class="entrada">El panel nuevo se está construyendo y por ahora solo lo abre la cuenta de plataforma.</p><p><a class="volver" href="/">Ir al panel actual</a></p>`);
    return;
  }
  pintar(main, cargando());
  try { empresas = (await datos.empresas(true)).data; }
  catch (e) {
    pintar(main, html`<h1>Personas</h1>${error(`No se pudieron leer las empresas. ${errorMessage(e)} Los equipos siguen enviando; esto solo afecta a esta pantalla.`, 'empresas')}`);
    main.querySelector('[data-reintentar]').addEventListener('click', empezar); return;
  }
  pintar($('empresa'), html`<option value="">Todas las empresas</option>${empresas.map(e => html`<option value="${e.id}">${e.name}</option>`)}`);
  $('empresa').value = filtro.tenant_id;
  abrir();
}
empezar();
