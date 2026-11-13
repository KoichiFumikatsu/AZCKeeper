// Icono de información (Koichi 2026-11-13): la explicación larga de un indicador ya no ocupa la tarjeta; un botón «i»
// junto al título la muestra y la oculta. Es texto real, no un title: se abre con clic, teclado o toque y lo lee un
// lector de pantalla. Se cierra al pulsar fuera, con Esc o al abrir otro. Lo usan coordinator.js (metrics) y k3.js (kpis).
let seq = 0;

function closeAll() {
  for (const bubble of document.querySelectorAll('.info-bubble:not([hidden])')) {
    bubble.hidden = true; bubble.previousElementSibling?.setAttribute('aria-expanded', 'false');
  }
}
document.addEventListener('click', e => { if (!e.target.closest?.('.info-tip')) closeAll(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeAll(); });

/** Botón «i» con su explicación. text: cadena o nodo; about: nombre del dato (para el nombre accesible del botón). */
export function infoTip(text, about = 'este dato') {
  const wrap = document.createElement('span'); wrap.className = 'info-tip';
  const button = document.createElement('button'); button.type = 'button'; button.className = 'info-button'; button.textContent = 'i';
  const bubble = document.createElement('span'); bubble.className = 'info-bubble'; bubble.id = `info-tip-${++seq}`; bubble.setAttribute('role', 'note'); bubble.hidden = true;
  if (text instanceof Node) bubble.append(text); else bubble.textContent = text;
  button.setAttribute('aria-label', `Qué significa ${about}`); button.setAttribute('aria-expanded', 'false'); button.setAttribute('aria-controls', bubble.id);
  button.addEventListener('click', () => {
    const open = bubble.hidden; closeAll();
    bubble.hidden = !open; button.setAttribute('aria-expanded', String(open));
  });
  wrap.append(button, bubble);
  return wrap;
}
