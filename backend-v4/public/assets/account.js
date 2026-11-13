// Cuenta y cliente (Koichi 2026-11-13). El cliente con el que trabaja una cuenta de plataforma o de grupo se elige al
// iniciar sesión y se cambia desde el menú de la cuenta (abajo del menú lateral): ya no hay un selector en cada pantalla.
// Aquí viven la lista de clientes de la sesión, el selector con buscador y el menú Cambiar cliente · Perfil ·
// Configuración · Cerrar sesión. Lo usan app.js y k3.js; la API sigue validando cada cliente.
import { api, PLATFORM_TENANT, CLIENT_KEY, rememberClient } from './api.js';
import { loadAccess, allowed } from './nav-access.js';
import { wireDialog } from './dialogs.js';

const el = (tag, text, cls) => { const n = document.createElement(tag); if (text !== undefined && text !== null) n.textContent = text; if (cls) n.className = cls; return n; };
const fold = v => String(v ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLocaleLowerCase('es').trim();
const NAME_KEY = 'keeper.account.name';

/** Empresas ya leídas de /tenants (plataforma) o de la sesión (grupo), listas para elegir: clientes por nombre y la dueña al final. */
export function asChoices(tenants) {
  const name = c => c.branding?.display_name || c.name;
  return tenants.map(c => ({ id: c.id, name: c.id === PLATFORM_TENANT ? `${name(c)} (dueña)` : name(c), owner: c.id === PLATFORM_TENANT }))
    .sort((a, b) => a.owner - b.owner || a.name.localeCompare(b.name, 'es'));
}

/** Clientes entre los que la sesión puede elegir: todos para la plataforma, los de su grupo para una cuenta de grupo. */
export async function clientChoices(session) {
  if (session?.is_platform_admin) {
    const all = []; let cursor = null;
    do {
      const r = await api('GET', `/tenants?limit=100${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`, { tenant: PLATFORM_TENANT });
      all.push(...r.data); cursor = r.next_cursor;
    } while (cursor);
    return asChoices(all);
  }
  return asChoices(session?.group?.tenants || []);
}

/** Lista de clientes con buscador; onPick(id) al elegir uno. Devuelve el campo de búsqueda para enfocarlo. */
export function clientPicker(parent, clients, current, onPick) {
  const search = el('input'); search.type = 'search'; search.autocomplete = 'off'; search.placeholder = 'Buscar cliente'; search.setAttribute('aria-label', 'Buscar cliente');
  const list = el('ul', undefined, 'client-list');
  const draw = () => {
    const q = fold(search.value);
    const shown = clients.filter(c => !q || fold(c.name).includes(q));
    list.replaceChildren();
    if (!shown.length) list.append(el('li', 'Sin coincidencias', 'help'));
    for (const c of shown) {
      const b = el('button', c.name, 'client-option'); b.type = 'button';
      if (c.id === current) { b.setAttribute('aria-current', 'true'); b.append(el('small', 'Actual')); }
      b.addEventListener('click', () => onPick(c.id));
      const li = el('li'); li.append(b); list.append(li);
    }
  };
  search.addEventListener('input', draw);
  search.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); list.querySelector('button')?.click(); } });
  parent.append(search, list); draw();
  return search;
}

function openClientDialog(clients, current, onPick) {
  const dialog = el('dialog'); dialog.className = 'client-dialog';
  const head = el('div', undefined, 'dialog-head'); const title = el('h2', 'Cambiar cliente'); head.append(title);
  const body = el('div', undefined, 'dialog-body');
  const foot = el('div', undefined, 'dialog-footer'); const cancel = el('button', 'Cancelar'); cancel.type = 'button'; cancel.addEventListener('click', () => dialog.close()); foot.append(cancel);
  dialog.append(head, body, foot); document.body.append(dialog);
  clientPicker(body, clients, current, id => { dialog.close(); if (id !== current) onPick(id); });
  dialog.addEventListener('close', () => dialog.remove());
  wireDialog(dialog, { title }); dialog.showModal();
}

/**
 * Menú de la cuenta, abajo del menú lateral. clients: asChoices() de la sesión; tenant: cliente con el que se trabaja;
 * onSwitch(id): qué hace la pantalla cuando se elige otro (el cliente ya quedó guardado).
 */
export async function mountAccount({ clients = [], tenant, onSwitch }) {
  const $ = id => document.getElementById(id);
  const menu = $('account-menu'); if (!menu) return;
  const client = clients.find(c => c.id === tenant);
  $('account-client').textContent = client ? client.name : '';
  const many = clients.length > 1;
  $('switch-client').hidden = !many;
  $('switch-client').onclick = () => { menu.open = false; openClientDialog(clients, tenant, id => { rememberClient(id); onSwitch(id); }); };
  if (!menu.dataset.wired) {
    menu.dataset.wired = '1';
    document.addEventListener('click', e => { if (menu.open && !menu.contains(e.target)) menu.open = false; });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && menu.open) { menu.open = false; menu.querySelector('summary').focus(); } });
  }
  // Nombre de la cuenta: se recuerda en la pestaña para no parpadear entre pantallas; /me lo confirma.
  try { const known = sessionStorage.getItem(NAME_KEY); if (known) $('account-name').textContent = known; } catch { /* sin almacenamiento */ }
  api('GET', '/me').then(me => {
    const name = me.display_name || me.email || 'Mi cuenta';
    $('account-name').textContent = name; try { sessionStorage.setItem(NAME_KEY, name); } catch { /* sin almacenamiento */ }
  }).catch(() => { /* el menú funciona sin el nombre */ });
  // Configuración lleva a Ajustes del cliente: solo si la cuenta puede abrirla.
  const access = await loadAccess().catch(() => null);
  $('account-settings').hidden = !(access && allowed(access, 'panel-settings'));
}

/** Otra pestaña cambió de cliente: esta deja de mostrar el anterior (por defecto se recarga). */
export function followClientChange(onChange = () => location.reload()) {
  window.addEventListener('storage', e => { if (e.key === CLIENT_KEY && e.newValue && e.newValue !== e.oldValue) onChange(e.newValue); });
}
