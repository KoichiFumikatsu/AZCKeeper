// Datos de un equipo como los reporta el agente: los usan la ficha de la persona y la del equipo.
import { html, hecho, hace, num, fuente } from '/assets/motor/piezas.js';

const gb = n => n === null || n === undefined ? null : `${num(Math.round(n / 1073741824))} GB`;
const K3 = k => !k ? null : k.running ? 'Corriendo' : k.installed ? 'Instalado, no corre' : k.installed === false ? 'No está' : null;
const SAC = { off: 'Apagado', on: 'Encendido', evaluation: 'En evaluación' };

export const inventario = (d, ...mas) => html`${fuente('inventario del agente (Windows y BIOS)')}<dl class="hechos">${hecho('Equipo', d.hostname)}${hecho('Código de activo', d.asset_code)}${hecho('Windows', d.os_edition)}${hecho('Procesador', d.cpu)}${hecho('Memoria', gb(d.ram_bytes))}${hecho('Disco', gb(d.disk_bytes))}${hecho('Versión del agente', d.agent_version)}${hecho('Último contacto', hace(d.last_seen_at))}${hecho('Reglas aplicadas', d.policy_version === null ? null : `Versión ${d.policy_version}`)}${hecho('Keeper 3', K3(d.legacy_k3))}${hecho('Smart App Control', SAC[d.smart_app_control] ?? null)}${mas}</dl>`;
