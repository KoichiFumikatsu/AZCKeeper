// Menu lateral en pantallas angostas (compartido por app.js y k3.js).
const side = document.getElementById('sidebar');
const open = document.getElementById('open-menu');
const close = document.getElementById('close-menu');
const backdrop = document.getElementById('menu-backdrop');
function toggle(state) {
  if (!side) return;
  side.classList.toggle('open', state);
  if (backdrop) backdrop.hidden = !state;
  open?.setAttribute('aria-expanded', String(state));
  if (state) close?.focus(); else open?.focus();
}
open?.addEventListener('click', () => toggle(true));
close?.addEventListener('click', () => toggle(false));
backdrop?.addEventListener('click', () => toggle(false));
document.addEventListener('keydown', e => { if (e.key === 'Escape' && side?.classList.contains('open')) toggle(false); });

// Módulos del menú (<details name="modulo">): la página llega con abierto solo el módulo actual; al abrir otro se
// cierran los demás (el navegador ya lo hace por el atributo name; esto cubre a los que no lo soportan).
const modules = [...document.querySelectorAll('#navigation details[name="modulo"]')];
for (const module of modules) module.addEventListener('toggle', () => { if (module.open) for (const other of modules) if (other !== module) other.open = false; });

// Grupo «Plataforma» (<details data-group> sin name): recuerda abierto o cerrado en este navegador, y se abre siempre
// si contiene la página actual. Sin almacenamiento disponible, arranca con lo que trae el HTML.
const NAV_GROUPS = 'keeper.nav.groups';
let savedGroups = {};
try { savedGroups = JSON.parse(localStorage.getItem(NAV_GROUPS)) || {}; } catch { savedGroups = {}; }
for (const group of document.querySelectorAll('#navigation details[data-group]:not([name]):not(.nav-flat):not(.nav-single)')) {
  const key = group.dataset.group;
  if (group.querySelector('[aria-current="page"]')) group.open = true;
  else if (typeof savedGroups[key] === 'boolean') group.open = savedGroups[key];
  group.querySelector('summary')?.addEventListener('click', () => {
    savedGroups[key] = !group.open;
    try { localStorage.setItem(NAV_GROUPS, JSON.stringify(savedGroups)); } catch { /* sin almacenamiento */ }
  });
}
