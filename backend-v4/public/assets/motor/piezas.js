// Piezas comunes de las pantallas del motor. `html` escapa todo lo que se le interpola; lo único que entra sin escapar es
// otro resultado de `html`. Así un nombre o un título de ventana nunca puede meter marcado en la página.
class Seguro { constructor(texto) { this.texto = texto; } toString() { return this.texto; } }
const ESCAPES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export const esc = v => String(v).replace(/[&<>"']/g, c => ESCAPES[c]);
const valor = v => v === null || v === undefined || v === false ? '' : Array.isArray(v) ? v.map(valor).join('') : v instanceof Seguro ? v.texto : esc(v);
export const html = (partes, ...valores) => new Seguro(partes.reduce((s, p, i) => s + p + (i < valores.length ? valor(valores[i]) : ''), ''));

/** Pinta en el elemento y pone los anchos y posiciones de las barras por CSSOM (la política de seguridad no admite style=). */
export function pintar(el, contenido) {
  el.innerHTML = valor(contenido);
  for (const x of el.querySelectorAll('[data-ancho]')) x.style.width = `${x.dataset.ancho}%`;
  for (const x of el.querySelectorAll('[data-desde]')) x.style.left = `${x.dataset.desde}%`;
}

export const SIN = html`<span class="tenue">Sin datos</span>`;
/** Duración: 3 h 12 min. Sin dato (null) no es cero. */
export function hm(segundos) {
  if (segundos === null || segundos === undefined) return SIN;
  const m = Math.round(segundos / 60);
  return m >= 60 ? `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')} min` : `${m} min`;
}
export const pct = v => v === null || v === undefined ? SIN : `${Number(v).toLocaleString('es-CO', { maximumFractionDigits: 1 })} %`;
export const num = v => Number(v).toLocaleString('es-CO');
export const plano = t => String(t).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

const formato = (opciones, zona) => new Intl.DateTimeFormat('es-CO', { ...opciones, timeZone: zona || undefined });
export const diaDe = (iso, zona) => new Intl.DateTimeFormat('en-CA', { timeZone: zona || undefined }).format(new Date(iso));
export const hora = (iso, zona) => formato({ hour: 'numeric', minute: '2-digit' }, zona).format(new Date(iso));
/** «hoy, 7:56 a. m.» o «24 nov, 7:58 a. m.». */
export function cuando(iso, zona) {
  if (!iso) return 'nunca';
  const dia = diaDe(iso, zona), hoy = diaDe(new Date().toISOString(), zona);
  return `${dia === hoy ? 'hoy' : fechaDia(dia)}, ${hora(iso, zona)}`;
}
export function hace(iso) {
  if (!iso) return 'nunca';
  const m = Math.max(0, Math.round((Date.now() - Date.parse(iso)) / 60000));
  return m < 1 ? 'ahora' : m < 60 ? `hace ${m} min` : m < 2880 ? `hace ${Math.round(m / 60)} h` : `hace ${Math.round(m / 1440)} días`;
}
const parte = (d, opciones) => new Intl.DateTimeFormat('es-CO', { ...opciones, timeZone: 'UTC' }).format(d).replace('.', '');
/** Día civil (2026-11-25) sin zona: «mié 25 nov». */
export function fechaDia(dia) { const d = new Date(`${dia}T12:00:00Z`); return `${parte(d, { weekday: 'short' })} ${d.getUTCDate()} ${parte(d, { month: 'short' })}`; }
/** Minutos del día a «8:05 a. m.», y lo mismo desde «08:05». */
export const reloj = m => `${((Math.floor(m / 60) + 11) % 12) + 1}:${String(m % 60).padStart(2, '0')} ${m % 1440 < 720 ? 'a. m.' : 'p. m.'}`;
export const minutosDe = hhmm => { const [h, m] = hhmm.split(':').map(Number); return h * 60 + m; };
export const reloj12 = hhmm => hhmm ? reloj(minutosDe(hhmm)) : null;
export function correr(dia, n) { const d = new Date(`${dia}T12:00:00Z`); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }

const SIGNO = { ok: '', aviso: '!', falla: '×', apagado: '', na: '' };
export const marca = s => html`<span class="marca ${s}" aria-hidden="true">${SIGNO[s]}</span>`;
/** Estado corto con marca: ok, aviso, falla o espera (apagado). */
export const mini = (estado, texto) => html`<span class="mini ${estado}">${marca(estado === 'espera' ? 'apagado' : estado)}${texto}</span>`;
export const fuente = texto => html`<span class="fuente">De dónde viene: ${texto}</span>`;
export const cargando = texto => html`<p class="cargando" role="status">${texto || 'Cargando…'}</p>`;
export const vacio = (titulo, texto, boton) => html`<div class="vacio"><strong>${titulo}</strong><p>${texto}</p>${boton}</div>`;
export const error = (texto, accion) => html`<div class="seccion-error" role="alert"><span>${texto}</span><button type="button" data-reintentar="${accion}">Volver a intentar</button></div>`;
export const tabla = (nombre, clase, cabeza, filas) => html`<div class="tabla" tabindex="0" role="region" aria-label="${nombre}"><table class="${clase}"><thead><tr>${cabeza.map(c => html`<th scope="col">${c}</th>`)}</tr></thead><tbody>${filas}</tbody></table></div>`;
export const hecho = (nombre, dato) => html`<div><dt>${nombre}</dt><dd>${dato === null || dato === undefined || dato === '' ? html`<span class="tenue">Sin dato</span>` : dato}</dd></div>`;
