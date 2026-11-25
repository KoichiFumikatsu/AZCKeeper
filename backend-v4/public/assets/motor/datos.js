// Todas las llamadas del motor a la API. Las pantallas no conocen rutas: piden un dato y reciben el JSON de la API.
import { api } from '/assets/api.js';

const consulta = o => { const q = new URLSearchParams(); for (const [k, v] of Object.entries(o)) if (v !== null && v !== undefined && v !== '') q.set(k, v); const s = q.toString(); return s ? `?${s}` : ''; };
const leer = (ruta, empresa) => api('GET', ruta, { tenant: empresa });

let lista = null;
/** Empresas de la cuenta; se guardan mientras la página esté abierta. */
export const empresas = (otraVez = false) => (lista = lista && !otraVez ? lista : leer('/engine/companies', null).catch(e => { lista = null; throw e; }));
export const personas = filtro => leer(`/engine/people${consulta(filtro)}`, null);
export const persona = async (empresa, id) => (await personas({ tenant_id: empresa, user_id: id })).data[0] || null;
export const resumenDia = (empresa, dia, siguiente) => leer(`/dashboard${consulta({ from: dia, to: siguiente })}`, empresa);
export const actividad = (empresa, id, desde, hasta) => leer(`/users/${id}/activity${consulta({ from: desde, to: hasta })}`, empresa);
export const registro = (empresa, id, desde, hasta) => leer(`/reports/productivity${consulta({ from: desde, to: hasta, user_id: id })}`, empresa);
export const dia = (empresa, id, dia) => leer(`/users/${id}/day-summary${consulta({ day: dia })}`, empresa);
export const ventanas = (empresa, id, desde, hasta) => leer(`/users/${id}/windows${consulta({ from: desde, to: hasta, classes: 'true' })}`, empresa);
export const alcance = (empresa, id) => leer(`/users/${id}/functions`, empresa);
export const entrega = (empresa, id) => leer(`/users/${id}/delivery`, empresa);
export const modulos = empresa => leer(`/engine/modules${consulta({ tenant_id: empresa })}`, null);
export const modulo = (codigo, empresa, cursor) => leer(`/engine/modules/${codigo}${consulta({ tenant_id: empresa, cursor })}`, null);
export const diagnostico = (empresa, id) => leer(`/users/${id}/diagnosis`, empresa);
export const equipo = (empresa, id) => leer(`/devices/${id}`, empresa);
export const proteccion = (empresa, id) => leer(`/devices/${id}/security`, empresa);
export const ordenes = (empresa, id) => leer(`/devices/${id}/commands${consulta({ limit: 100 })}`, empresa);
