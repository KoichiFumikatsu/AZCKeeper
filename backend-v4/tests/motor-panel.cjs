// Motor, fase 1: Personas y ficha en un navegador de verdad (Firefox por defecto; KEEPER_BROWSER=chromium), con la API simulada.
// Uso: KEEPER_PLAYWRIGHT_MODULE=<ruta> node tests/motor-panel.cjs
const playwright = require(process.env.KEEPER_PLAYWRIGHT_MODULE || 'playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawn } = require('node:child_process');

const PORT = Number(process.env.KEEPER_MOTOR_PORT || 18792), BASE = `http://127.0.0.1:${PORT}`;
const SHOTS = process.env.KEEPER_SHOTS || path.join(require('os').tmpdir(), 'keeper-motor-shots');
const id = n => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const A = id(100), B = id(200), F1 = id(301), F2 = id(302), DEV = id(400);
const dia = n => { const d = new Date(Date.now() + n * 86400000); return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(d); };
const hoy = dia(0), ahora = new Date().toISOString(), hace = min => new Date(Date.now() - min * 60000).toISOString();
const MALO = '<img src=x onerror="window.atacado=1">';
const u = (n, name) => ({ id: id(n), name });
const gente = (n, x = {}) => ({ tenant_id: A, tenant_name: 'Grupo Uno', id: id(n), display_name: `Persona ${n}`, firm: u(301, 'Firma Alfa'), company: u(500, 'Empresa interna'), site: u(501, 'Sede Norte'), area: u(502, 'Jurídica'), position: u(503, 'Abogada'),
  state: 'sending', device: { id: DEV, hostname: `PC-${n}`, agent_version: '4.0.30', last_seen_at: hace(2) }, devices: 1, today: { day: hoy, reported: true, active_seconds: 11520, productivity_percent: 69.81 }, after_hours: { day: dia(-1), seconds: 600, marked: false }, last_door_at: null, hardening: { state: 'none', last_step: 0 }, ...x });
const P1 = gente(1, { display_name: `Ana ${MALO}`, last_door_at: hace(120), hardening: { state: 'hardened', last_step: 7 } });
const P2 = gente(2, { after_hours: { day: dia(-1), seconds: 7200, marked: true }, state: 'silent', device: { id: DEV, hostname: 'PC-2', agent_version: '4.0.28', last_seen_at: hace(6000) }, today: { day: hoy, reported: false, active_seconds: null, productivity_percent: null } });
const P3 = gente(3, { state: 'no_device', device: null, devices: 0, hardening: null, position: null, today: { day: hoy, reported: false, active_seconds: null, productivity_percent: null } });
const P4 = gente(4, { after_hours: { day: dia(-1), seconds: 4800, marked: true }, tenant_id: B, tenant_name: 'Empresa Dos', firm: null, company: null });
const TODOS = [P2, P3, P1, P4];
const D = (day, x = {}) => ({ day, reported: true, active_seconds: 15000, idle_seconds: 1200, locked_seconds: null, call_seconds: 600, productive_seconds: 12000, window_active_seconds: 15000, unclassified_seconds: 150, unclassified_percent: 1, productivity_percent: 41.67, focus_score: 50, distraction_percent: 50,
  first_activity: `${day}T12:56:00Z`, last_activity: `${day}T21:10:00Z`, late_seconds: 1260, status: 'tarde', non_working_reason: null, expected_seconds: 28800, workday_expected_seconds: 28800, workday_productive_seconds: 12000, workday_neutral_seconds: 2400, after_hours_active_seconds: 0, ...x });
const totales = { after_hours_active_seconds: 4500, active_seconds: 15000, idle_seconds: 1200, locked_seconds: null, call_seconds: 600, productivity_percent: 41.67, focus_score: 50, distraction_percent: 50, unclassified_percent: 1, unclassified_seconds: 150, window_active_seconds: 15000, workday_expected_seconds: 28800, workday_productive_seconds: 12000, workday_neutral_seconds: 2400 };
const semana = [D(dia(-6), { reported: false, active_seconds: 0, idle_seconds: 0, expected_seconds: 0, non_working_reason: 'holiday', status: 'no_laborable', first_activity: null, last_activity: null }), D(dia(-5), { reported: false, active_seconds: 0, status: 'sin_actividad', first_activity: null, last_activity: null }), D(dia(-4), { status: 'a_tiempo', locked_seconds: 900, after_hours_active_seconds: 4500 }), D(dia(-3), { after_hours_active_seconds: null }), D(hoy)];
const fn = (code, name, state, decided_by, reason, detail = {}) => ({ code, name, state, decided_by, reason, detail });
const alcance = { user_id: P1.id, plan: u(600, 'Completo'), monitoring: 'monitored', employment_status: 'contratado', boss: u(601, 'Jefa Uno'), schedule: { id: id(602), name: 'Oficina', timezone: 'America/Bogota', days: [1, 2, 3, 4, 5], start_local: '08:00', end_local: '17:30', lunch_start_local: '12:30', lunch_end_local: '13:30', margin_minutes: 15, holiday_calendar: 'Colombia' },
  functions: [fn('productividad', 'Actividad y productividad', 'working', 'plan', 'ok'), fn('web', 'Bloqueo de sitios web', 'working', 'rule', 'applied', { rule_scope: 'site', rule_target: 'Sede Norte', blocked: 8, allowed: 1 }), fn('instalaciones', 'Control de instalación', 'partial', 'keeper', 'only_warns', { rule_scope: 'tenant', blocked: 1, allowed: 0 }),
    fn('endurecimiento', 'Endurecimiento de Windows', 'partial', 'person', 'pending_logoff', { last_step: 7 }), fn('ausencias', 'Ausencias', 'failing', 'source', 'none_received'), fn('nueva', 'Función nueva', 'partial', 'agent', 'codigo_que_no_existe')] };
const entrega = { user_id: P1.id, data: [{ code: 'activity', route: '/users/{id}/activity', state: 'delivered', reason: 'every_10_min', at: ahora }, { code: 'absences', route: '/absences', state: 'missing', reason: 'none_received', at: null }, { code: 'location', route: null, state: 'not_delivered', reason: 'no_route', at: null }] };
const ventanas = [{ process_name: 'chrome', app: 'Google Chrome', site: 'Página sin reconocer', active_seconds: 6000, idle_seconds: 0, sessions: 9, category: 'productive', category_source: 'browser', titles: [{ title: `Caso ${MALO}`, active_seconds: 4000 }] }, { process_name: 'chrome', app: 'Google Chrome', site: 'WhatsApp Web', active_seconds: 3000, idle_seconds: 0, sessions: 4, category: 'productive', category_source: 'company', titles: [] },
  ...['WINWORD', 'OUTLOOK', 'EXCEL', 'Zoom', 'raro', 'Spotify', 'notepad'].map((x, i) => ({ process_name: x, app: x, site: null, active_seconds: 900 - i * 100, idle_seconds: 0, sessions: 1, category: x === 'raro' ? 'unclassified' : x === 'Spotify' ? 'unproductive' : x === 'notepad' ? 'neutral' : 'productive', category_source: x === 'raro' ? 'nobody' : 'base' })), { process_name: 'Keeper', app: 'Keeper', site: null, active_seconds: 50, idle_seconds: 0, sessions: 1, category: 'system', category_source: 'base' }];
const bloques = { user_id: P1.id, day: hoy, timezone: 'America/Bogota', working_day: true, non_working_reason: null, schedule: { start_local: '08:00', end_local: '17:30', lunch_start_local: '12:30', lunch_end_local: '13:30' }, moments: {}, lunch: null, totals: {},
  blocks: [{ kind: 'activity', started_at: `${hoy}T13:00:00Z`, ended_at: `${hoy}T15:00:00Z`, active_seconds: 7000, idle_seconds: 200, period: 'work_hours', apps: [{ process_name: 'WINWORD', app: 'Word', active_seconds: 7000 }] }, { kind: 'away', started_at: `${hoy}T15:00:00Z`, ended_at: `${hoy}T15:30:00Z`, period: 'work_hours' }, { kind: 'activity', started_at: `${hoy}T22:45:00Z`, ended_at: `${hoy}T23:30:00Z`, active_seconds: 2600, idle_seconds: 0, period: 'after_hours', apps: [{ process_name: 'chrome', app: 'Google Chrome', active_seconds: 2600 }] }] };
const equipo = { id: DEV, hostname: 'PC-1', asset_code: null, agent_version: '4.0.30', os_edition: 'Windows 11 Pro', cpu: 'Procesador', ram_bytes: 17179869184, disk_bytes: 511000000000, policy_version: 12, last_seen_at: hace(2), legacy_k3: { running: false, autostart: false, installed: true }, smart_app_control: 'off' };
const seguridad = { device_id: DEV, event_id: id(700), observed_at: hace(50), controls: [{ control_id: 'WebEnforcer', state: 'applied', observed_at: ahora }, { control_id: 'InstallEnforcer', state: 'unknown', error_code: 'audit_not_blocking', observed_at: ahora }, { control_id: 'UpdateManager', state: 'failed', error_code: 'InvalidOperationException', observed_at: ahora }, { control_id: 'ControlNuevo', state: 'unknown', observed_at: ahora }] };
const mod = (code, name, x = {}) => ({ code, name, brings: `Lo que trae ${name}`, from: 'Origen de prueba', origin: 'device', per_device: true, state: 'ok', with_data: 188, expected: 188, last_data_at: hace(5), steps: ['ok', 'ok', 'ok', 'na', 'ok'].map((s, i) => ({ state: s, text: `Paso ${i}` })), failures: [], companies: [{ id: A, name: 'Grupo Uno', state: 'ok' }], ...x });
const modulos = [mod('web', 'Bloqueo web'), mod('instalacion', 'Instalación de programas', { state: 'failing', steps: ['failing', 'ok', 'ok', 'ok', 'ok'].map((s, i) => ({ state: s, text: `Paso ${i}` })), failures: [{ code: 'InvalidOperationException', step: 0, warn: false, amount: 8 }, { code: 'audit_not_blocking', step: 0, warn: true, amount: 179 }] }),
  mod('ausencias', 'Ausencias', { origin: 'external', per_device: false, state: 'failing', with_data: null, expected: null, last_data_at: null, failures: [{ code: 'empty_source', step: 1, warn: false, amount: 0 }] }), mod('recepcion', 'Recepción de datos', { origin: 'server', per_device: false, state: 'unknown', with_data: null, expected: null, failures: [{ code: 'log_unreadable', step: 1, warn: false, amount: null }] }),
  mod('ubicacion', 'Ubicación del equipo', { state: 'off', failures: [{ code: 'codigo_que_no_existe', step: 0, warn: true, amount: 2 }] }), mod('sitios', 'Sitios web', { origin: 'server', per_device: false, with_data: 160, expected: null, failures: [{ code: 'unknown_pages', step: 3, warn: true, amount: 42 }] })];
const pieza = (n, x = {}) => ({ tenant_id: A, device_id: id(900 + n), hostname: `PC-${n}`, user: { id: P1.id, name: `Equipo de ${MALO}` }, state: 'ok', reason: 'audit_not_blocking', amount: null, last_data_at: hace(30), ...x });
const diagnostico = { user_id: P1.id, device_id: DEV, calculated_at: hace(4), stale: false, data: [{ code: 'sesion', name: 'Sesión del usuario', state: 'failing', reason: 'session_capture_lost', amount: 19, last_data_at: hace(10) }, { code: 'endurecimiento', name: 'Endurecimiento', state: 'ok', reason: 'done', amount: 7, last_data_at: null }, { code: 'llamadas', name: 'Llamadas', state: 'ok', reason: 'today', amount: 1800, last_data_at: hace(3) }, { code: 'x', name: 'Otro', state: 'missing', reason: 'codigo_raro', amount: null, last_data_at: null }] };
// Fase 3: equipos.
const eqp = (n, x = {}) => ({ tenant_id: A, tenant_name: 'Grupo Uno', id: id(900 + n), hostname: `PC-${n}`, asset_code: null, agent_version: '4.0.30', last_seen_at: hace(2), state: 'online', user: u(n, `Persona ${n}`), firm: u(301, 'Firma Alfa'), site: u(501, 'Sede Norte'),
  release_ring: 'stable', release_pause_reason: null, lost_at: null, lost_reason: null, location_on: false, failures: [], ...x });
const falla = (module, name, reason, common = false, amount = null) => ({ module, name, reason, amount, common });
const EQUIPOS = [eqp(1, { user: u(1, `Ana ${MALO}`), lost_at: hace(500), lost_reason: `Taxi ${MALO}`, asset_code: 'ACT_0077' }), eqp(2, { state: 'silent', last_seen_at: hace(20000), agent_version: '4.0.28' }),
  eqp(3, { failures: [falla('instalacion', 'Instalación de programas', 'InvalidOperationException'), falla('actualizaciones', 'Actualizaciones', 'release_rolled_back'), falla('usb', 'Memorias USB', 'codigo_que_no_existe'), falla('actividad', 'Actividad', 'capture_gap', true, 84)] }),
  eqp(4, { tenant_id: B, tenant_name: 'Empresa Dos', firm: null, site: null, state: 'recent', last_seen_at: hace(400), location_on: true, release_ring: 'pausado', release_pause_reason: 'Prueba' })];
const sol = (n, x = {}) => ({ tenant_id: A, tenant_name: 'Grupo Uno', same_device: null, recovers: false, moves_device: false, id: id(1000 + n), status: 'pending', hostname: `NUEVO-${n}`, serial_number: `SN-${n}`, agent_version: '4.0.28', claimed_document: null, match_kind: 'none', alert: null, user_id: null, user_name: null, suggested_user_id: null, suggested_user_name: null, asset_code: null, restart_with_notice: false, device_id: null, created_at: hace(28800), last_seen_at: hace(4), decided_at: null, ...x });
const SOLICITUDES = [sol(1, { alert: 'serial_already_enrolled', match_kind: 'document', recovers: true, suggested_user_id: id(1), suggested_user_name: `Ana ${MALO}`, same_device: { id: id(901), hostname: 'PC-1', user: u(1, `Ana ${MALO}`), last_seen_at: hace(30000) } }),
  sol(2, { tenant_id: B, tenant_name: 'Empresa Dos', alert: 'document_not_found', claimed_document: '9988776655' }), sol(3, { alert: 'serial_handed_over', match_kind: 'document', moves_device: true, suggested_user_id: id(2), suggested_user_name: 'Persona 2', same_device: { id: id(903), hostname: 'PC-3', user: u(3, 'Persona 3'), last_seen_at: null } }), sol(4, { alert: 'alerta_nueva' })];
const asignaciones = { device_id: id(901), data: [{ user: u(1, `Ana ${MALO}`), starts_at: hace(9000), ends_at: null, reason: 'Cambio de puesto', origin: 'panel' }, { user: null, starts_at: hace(90000), ends_at: hace(9000), reason: 'enrollment', origin: 'enrollment' }, { user: u(3, 'Persona 3'), starts_at: hace(200000), ends_at: hace(90000), reason: 'Entregado: alta de NUEVO-3', origin: 'handover' }] };
const linea = (n, level, code = 'sync_ok') => ({ device_id: id(901), event_id: id(1100 + n), hostname: 'PC-1', at: hace(n), level, code, component: n % 2 ? 'ActivityTracker' : 'ComponenteNuevo', error_code: null });
const ordenes = { data: [{ id: id(800), type: 'restart', status: 'succeeded', created_at: hace(3000) }], next_cursor: null, generated_at: ahora, data_through: ahora };

(async () => {
  fs.mkdirSync(SHOTS, { recursive: true });
  const server = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', 'public', 'public/index.php'], { cwd: path.resolve(__dirname, '..'), stdio: 'ignore' });
  const browser = await playwright[process.env.KEEPER_BROWSER || 'firefox'].launch({ headless: true });
  let checks = 0; const ok = (c, t) => { assert.ok(c, t); checks++; };
  try {
    for (let i = 0; i < 50; i++) { try { await fetch(`${BASE}/login.php`); break; } catch { await new Promise(r => setTimeout(r, 100)); } }
    const estado = { calculado: hace(4), atrasado: false, diag: null, caida: '', failed: [], llamadas: [], seg: seguridad, dash: 0, actividad: null };
    const eq3 = { solicitudes: [...SOLICITUDES], pendientes: true, escribe: null, version: 5, lost: null };
    const responder = async route => {
      const url = new URL(route.request().url()), p = url.pathname.slice(3), q = url.searchParams, tenant = route.request().headers()['x-tenant-id'];
      estado.llamadas.push({ p, q: Object.fromEntries(q), tenant });
      const json = (body, status = 200) => route.fulfill({ status, contentType: status === 200 ? 'application/json' : 'application/problem+json', body: JSON.stringify(body) });
      if (estado.caida && p.includes(estado.caida)) return json({ code: 'temporarily_unavailable', title: 'x', status: 503 }, 503);
      if (p === '/engine/companies') return json({ generated_at: ahora, failed: [], data: [{ id: A, name: 'Grupo Uno', timezone: 'America/Bogota', today: hoy, people: 220, devices: 188, people_with_device: 179, sending_today: 158, companies: 5, firms: [{ id: F1, name: 'Firma Alfa' }, { id: F2, name: 'Firma Beta' }] }, { id: B, name: 'Empresa Dos', timezone: 'America/Bogota', today: hoy, people: 2, devices: 0, people_with_device: 0, sending_today: 0, companies: 0, firms: [] }] });
      if (p === '/engine/people') {
        let l = TODOS.filter(x => (!q.get('tenant_id') || x.tenant_id === q.get('tenant_id')) && (!q.get('user_id') || x.id === q.get('user_id')) && (!q.get('q') || x.display_name.toLowerCase().includes(q.get('q').toLowerCase())));
        const counts = { total: l.length, sending: l.filter(x => x.state === 'sending').length, silent: l.filter(x => x.state === 'silent').length, no_device: l.filter(x => x.state === 'no_device').length, after_hours: l.filter(x => x.after_hours.marked).length };
        if (q.get('after_hours') === 'true') l = l.filter(x => x.after_hours.marked);
        if (q.get('state')) l = l.filter(x => x.state === q.get('state'));
        const todo = !q.get('user_id') && !q.get('q') && !q.get('state') && !q.get('after_hours') && !q.get('tenant_id'), otra = q.get('cursor') === 'sigue';
        return json({ generated_at: ahora, counts, data: todo ? (otra ? l.slice(3) : l.slice(0, 3)) : l, next_cursor: todo && !otra ? 'sigue' : null, failed: estado.failed });
      }
      const metodo = route.request().method(), cuerpo = route.request().postDataJSON?.() ?? null;
      if (metodo !== 'GET') {
        estado.llamadas.at(-1).metodo = metodo; Object.assign(estado.llamadas.at(-1), { cuerpo, match: route.request().headers()['if-match'], llave: route.request().headers()['idempotency-key'] });
        if (eq3.escribe) { const x = eq3.escribe; return json({ code: 'x', title: 'x', status: x.status, detail: x.detail }, x.status); }
        await new Promise(r => setTimeout(r, 120));
        const s = /^\/enrollments\/requests\/([0-9a-f-]+)\/(approve|reject)$/.exec(p);
        if (s) { eq3.solicitudes = eq3.solicitudes.filter(x => x.id !== s[1]); return json({ id: s[1], status: s[2] === 'approve' ? 'approved' : 'rejected' }); }
        if (/\/assignment$/.test(p)) { eq3.version++; return json(equipo); }
        if (/\/lost$/.test(p)) { eq3.lost = cuerpo.lost ? ahora : null; return json({ lost_at: eq3.lost, lost_reason: cuerpo.reason }); }
      }
      if (p === '/engine/devices') {
        let l = EQUIPOS.filter(x => (!q.get('tenant_id') || x.tenant_id === q.get('tenant_id')) && (!q.get('device_id') || x.id === q.get('device_id')) && (!q.get('q') || x.hostname.toLowerCase().includes(q.get('q').toLowerCase())));
        if (eq3.lost !== null) l = l.map(x => x.id === id(903) ? { ...x, lost_at: eq3.lost, lost_reason: 'Robo' } : x);
        const f = q.get('filter'); if (f) l = l.filter(x => f === 'silent' ? x.state === 'silent' : f === 'lost' ? x.lost_at : f === 'paused' ? x.release_ring === 'pausado' : x.failures.some(z => z.reason === 'release_rolled_back'));
        const todo = !f && !q.get('q') && !q.get('device_id') && !q.get('tenant_id'), otra = q.get('cursor') === 'sigue';
        return json({ generated_at: ahora, calculated_at: estado.calculado, silent_days: 7, counts: { total: 188, online: 147, day: 165, silent: 17, rolled_back: 26, lost: 1, paused: 1, pending_requests: eq3.pendientes ? eq3.solicitudes.length : null }, versions: [{ version: '4.0.30', devices: 144 }, { version: '4.0.28', devices: 43 }, { version: '4.0.27', devices: 1 }], data: todo ? (otra ? l.slice(3) : l.slice(0, 3)) : l, next_cursor: todo && !otra ? 'sigue' : null, failed: estado.failed });
      }
      if (p === '/engine/enrollment-requests') return json({ generated_at: ahora, counts: { pending: eq3.solicitudes.length, approved: 0, rejected: 0 }, data: eq3.solicitudes.filter(x => !q.get('tenant_id') || x.tenant_id === q.get('tenant_id')), next_cursor: null, failed: [] });
      if (/\/assignments$/.test(p)) return json(asignaciones);
      if (p === '/audit/client-logs') { const l = [{ ...linea(2, 'info', 'first_login') }, linea(3, 'warn', 'hardening_waiting_panel_step_0_mode_panel'), { ...linea(5, 'error', 'codigo_que_no_existe'), error_code: 'win32_5' }].filter(x => !q.get('level') || x.level === q.get('level')); return json({ data: q.get('offset') ? [linea(9, 'info')] : l, next_offset: q.get('offset') || q.get('level') ? null : 50 }); }
      if (/^\/devices\/[0-9a-f-]+$/.test(p) && p !== `/devices/${DEV}`) return json({ ...equipo, id: p.slice(9), hostname: 'PC-3', version: eq3.version });
      if (p === '/dashboard') { estado.dash++; const laborable = estado.dash >= 3; return json({ person_days_expected: laborable ? 219 : 0, person_days_reported: laborable ? 163 : 0, no_data_percent: laborable ? 25.57 : null, productivity_percent: laborable ? 69.84 : null }); }
      if (/\/activity$/.test(p)) return json(estado.actividad || { user_id: P1.id, from: q.get('from'), to: q.get('to'), contact: {}, data: q.get('from') === dia(-6) ? semana : [D(q.get('from'))], totals: totales });
      if (p === '/reports/productivity') return json({ coverage_percent: 56.25 });
      if (/\/day-summary$/.test(p)) return json(bloques);
      if (/\/windows$/.test(p)) return json({ data: ventanas });
      if (/\/functions$/.test(p)) return json(alcance);
      if (/\/delivery$/.test(p)) return json(entrega);
      if (p === '/engine/modules') return json({ generated_at: ahora, calculated_at: estado.calculado, stale: estado.atrasado, data: estado.calculado ? modulos : [] });
      const unModulo = /^\/engine\/modules\/([a-z0-9]+)$/.exec(p);
      if (unModulo) {
        const m = modulos.find(x => x.code === unModulo[1]); if (!m) return json({ code: 'resource_not_found', status: 404, title: 'x' }, 404);
        const otra = q.get('cursor') === 'mas', dev = m.per_device ? (otra ? [pieza(3)] : [pieza(1, { state: 'failing', reason: 'InvalidOperationException' }), pieza(2, { state: 'missing', reason: 'agent_old', last_data_at: null })]) : [];
        return json({ generated_at: ahora, calculated_at: estado.calculado, stale: estado.atrasado, module: m, facts: [{ tenant_id: A, facts: { versions: { '4.0.30': 144 }, accepted: 704, raro: 1 } }], counts: { failing: dev.length ? 1 : 0, missing: dev.length ? 1 : 0, off: 0, ok: dev.length ? 1 : 0 }, devices: dev, next_cursor: m.per_device && !otra ? 'mas' : null });
      }
      if (/\/diagnosis$/.test(p)) return json(estado.diag || diagnostico);
      if (/\/security$/.test(p)) return estado.seg ? json(estado.seg) : json({ code: 'resource_not_found', status: 404, title: 'x' }, 404);
      if (/\/commands$/.test(p)) return json(ordenes);
      if (p === `/devices/${DEV}`) return json(equipo);
      return json({ code: 'resource_not_found', status: 404, title: p }, 404);
    };
    const abrir = async (sesion, ancho = 1366) => {
      const ctx = await browser.newContext({ viewport: { width: ancho, height: 900 } }), page = await ctx.newPage(), errores = [];
      page.on('pageerror', e => errores.push(e.message));
      page.on('console', m => { if (m.type() === 'error' && !/status of (404|409|412|503)|(404|409|412|503) \(/.test(m.text())) errores.push(m.text()); });
      if (sesion) await page.addInitScript(s => { sessionStorage.setItem('keeper.presentation.session', JSON.stringify({ tenant_id: s.tenant, is_platform_admin: s.plataforma, expires_at: '2099-01-01T00:00:00Z' })); sessionStorage.setItem('keeper.admin.csrf', 'x'); }, sesion);
      await page.route('**/v1/**', responder);
      return { ctx, page, errores };
    };
    const limpio = async (page, donde) => {
      const t = await page.locator('body').innerText();
      ok(!/undefined|NaN|\[object|\bnull\b/.test(t), `${donde}: sin valores rotos: ${(t.match(/.{30}(undefined|NaN|\[object|\bnull\b).{30}/s) || [''])[0]}`);
      ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${donde}: sin desborde (${await page.evaluate(() => `${document.documentElement.scrollWidth} de ${innerWidth}`)})`);
      ok(await page.evaluate(() => !window.atacado), `${donde}: un nombre con marcado no se ejecuta`);
    };

    // Sin sesión y con cuenta de cliente.
    { const { ctx, page } = await abrir(null); await page.goto(`${BASE}/motor/`); await page.waitForURL('**/login.php*'); ok(true, 'sin sesión'); await ctx.close(); }
    { const { ctx, page, errores } = await abrir({ tenant: A, plataforma: false }); estado.llamadas = []; await page.goto(`${BASE}/motor/`); await page.getByRole('heading', { name: 'Tu cuenta todavía usa el panel actual' }).waitFor(); ok(!estado.llamadas.length && !errores.length, 'cuenta de cliente: ninguna llamada'); await ctx.close(); }
    { const r = await fetch(`${BASE}/motor`, { redirect: 'manual' }); ok(r.status === 308 && r.headers.get('location') === '/motor/', '/motor lleva a /motor/'); const csp = (await fetch(`${BASE}/motor/`)).headers.get('content-security-policy'); ok(/style-src 'self';/.test(csp) && /frame-ancestors 'none'/.test(csp) && !/unsafe/.test(csp), 'política de seguridad'); }

    // Equipos.
    const cierra = () => { eq3.solicitudes = [...SOLICITUDES]; eq3.pendientes = true; eq3.escribe = null; eq3.version = 5; eq3.lost = null; estado.caida = ''; estado.llamadas = []; };
    const escritas = () => estado.llamadas.filter(x => x.metodo);
    for (const ancho of [1366, 375]) {
      cierra(); const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true }, ancho);
      await page.goto(`${BASE}/motor/#/equipos`); await page.getByRole('heading', { name: '147 de 188 equipos están conectados' }).waitFor(); await page.getByText('NUEVO-1').waitFor();
      ok(estado.llamadas.filter(x => x.p.startsWith('/engine/')).every(x => !x.tenant) && await page.locator('#nav-equipos').getAttribute('aria-current') === 'page', `equipos ${ancho}: varias empresas, sin X-Tenant-ID`);
      let m = await page.locator('main').innerText();
      ok(/165 se conectaron en las últimas 24 horas y 17 llevan 7 días o más sin hacerlo/.test(m) && /144 en 4\.0\.30, 43 en 4\.0\.28 y 1 en 4\.0\.27/.test(m), 'cifras y versiones');
      ok(/Perdido/.test(m) && /Sin conectar desde/.test(m) && /Instalación de programas, Devuelto de versión y 1 más/.test(m) && !/Actividad,|, Actividad|\bActividad\b/.test(await page.locator('#lista').innerText()), 'qué revisar: lo propio, no lo común');
      ok(/vuelve el mismo equipo con su historial/.test(m) && /La cédula que escribió no existe en la empresa/.test(m) && /PC-3, de Persona 3/.test(m) && /Sin detalle/.test(m) && !/9988776655/.test(m), 'por aprobar: motivo y qué hacer, sin la cédula');
      await limpio(page, `equipos ${ancho}`); if (ancho === 1366 || ancho === 375) await page.screenshot({ path: path.join(SHOTS, `equipos-${ancho}.png`), fullPage: true });
      { const c = await page.locator(`[data-sol="${id(1001)}"] [data-modo=rechazar]`).boundingBox(), v = await page.locator('#lista tbody tr').first().locator('td').last().boundingBox(); ok(c.x >= 0 && c.x + c.width <= ancho && v.x + v.width <= ancho, `sin desplazarse se puede decidir y ver qué revisar (${ancho})`); }
      await page.getByRole('button', { name: 'Cargar más' }).click(); await page.getByText('PC-4').first().waitFor(); ok(/Apagado o sin red/.test(await page.locator('#lista').innerText()) && /Versión pausada/.test(await page.locator('#lista').innerText()), 'cargar más');
      // Filtros y búsqueda.
      for (const [nombre, clave, quien] of [['Sin conectar 7 días', 'silent', 'PC-2'], ['Devueltos de versión', 'rolled_back', 'PC-3'], ['Perdidos', 'lost', 'PC-1'], ['Pausados', 'paused', 'PC-4']]) {
        await page.getByRole('button', { name: new RegExp(nombre) }).click(); await page.waitForFunction(() => document.querySelectorAll('#lista tbody tr').length === 1);
        ok((await page.locator('#lista').innerText()).includes(quien) && estado.llamadas.some(x => x.q.filter === clave) && !(await page.locator('#aprobar').innerText()).trim() && await page.evaluate(() => document.activeElement.getAttribute('aria-pressed') === 'true'), `filtro ${clave}, con el foco`);
      }
      await page.getByRole('button', { name: /Por aprobar/ }).click(); await page.waitForFunction(() => !document.querySelector('#lista').textContent.trim()); ok(await page.locator('#aprobar tbody tr').count() === 4, 'solo los que esperan');
      await page.getByRole('button', { name: /Todos/ }).click(); await page.getByText('PC-2').first().waitFor();
      await page.locator('#q').fill('pc-3'); await page.waitForFunction(() => document.querySelectorAll('#lista tbody tr').length === 1); ok(estado.llamadas.some(x => x.q.q === 'pc-3') && await page.evaluate(() => document.activeElement.id === 'q'), 'búsqueda con el foco');
      await page.locator('#q').fill('zzz'); await page.getByText('Ningún equipo coincide').waitFor(); await page.getByRole('button', { name: 'Quitar filtros' }).click(); await page.getByText('PC-2').first().waitFor(); ok(await page.locator('#q').inputValue() === '', 'quitar filtros');
      ok(!errores.length, `equipos ${ancho}: consola limpia ${errores}`); await ctx.close();
    }
    { // Aprobar y rechazar.
      cierra(); const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true });
      await page.goto(`${BASE}/motor/#/equipos`); await page.getByText('NUEVO-1').waitFor();
      const fila = n => page.locator(`[data-sol="${id(1000 + n)}"]`), decide = n => page.locator(`[data-decide="${id(1000 + n)}"]`);
      { const [r1, r3] = [await fila(1).innerText(), await fila(3).innerText()]; ok(/Es su mismo computador/.test(r1) && /Antes se llamaba PC-1 y es de Ana/.test(r1) && /reinstalar Windows o cambiar el disco/.test(r1) && /vuelve el mismo equipo con su historial/.test(r1) && /Este computador era de Persona 3 y ahora lo pide Persona 2/.test(r3) && /Está inscrito como PC-3, de Persona 3/.test(r3) && /pasa a Persona 2 con su historial; lo anterior sigue siendo de Persona 3/.test(r3) && !/reinstalar/.test(r3), 'serie repetida: el mismo computador o uno entregado ' + JSON.stringify([r1, r3])); }
      await fila(1).getByRole('button', { name: 'Aprobar' }).click(); ok(/se recupera y no se crea otro/.test(await decide(1).innerText()) && await page.evaluate(() => document.activeElement.matches('input[name=person]')), 'aprobar abre la decisión con el foco');
      await fila(3).getByRole('button', { name: 'Aprobar' }).click(); ok(/PC-3 pasa de Persona 3 a Persona 2 con su historial/.test(await decide(3).innerText()) && !/quedarían dos equipos activos/i.test(await decide(3).innerText()) && await decide(1).count() === 0, 'entregado: al decidir dice que el equipo pasa con su historial');
      eq3.solicitudes = SOLICITUDES.map(s => s.id === id(1003) ? { ...s, moves_device: false } : s); await page.reload(); await page.getByText('NUEVO-1').waitFor();
      ok(/sigue conectándose/.test(await fila(3).innerText()), 'entregado pero el anterior sigue conectándose: no se mueve');
      await fila(3).getByRole('button', { name: 'Aprobar' }).click(); ok(/quedarían dos equipos activos/i.test(await decide(3).innerText()), 'y al decidir avisa que quedarían dos');
      eq3.solicitudes = [...SOLICITUDES]; await page.reload(); await page.getByText('NUEVO-1').waitFor();
      await fila(2).getByRole('button', { name: 'Aprobar' }).click(); ok(/9988776655/.test(await decide(2).innerText()), 'la cédula se ve al decidir');
      await decide(2).getByRole('button', { name: 'Aprobar el equipo' }).click(); ok(/Escribe la cédula o el correo/.test(await decide(2).innerText()) && !escritas().length && await decide(2).locator('[name=person]').getAttribute('aria-invalid') === 'true', 'sin persona no se envía');
      eq3.escribe = { status: 404, detail: 'person_not_found' }; await decide(2).locator('[name=person]').fill('123'); await decide(2).getByRole('button', { name: 'Aprobar el equipo' }).click(); await page.getByText('Nadie activo tiene esa cédula o ese correo').waitFor(); ok(await decide(2).locator('[name=person]').inputValue() === '123', 'persona que no existe: se conserva lo escrito');
      eq3.escribe = null; await decide(2).locator('[name=asset]').fill('ACT_0015'); ok(/ACT-0015 en su próximo reinicio, o antes si marcas la casilla/.test(await decide(2).innerText()) && await decide(2).locator('[name=person]').getAttribute('aria-invalid') === 'true', 'la placa dice cómo se llamará'); await decide(2).locator('[name=person]').fill('1234'); ok(await decide(2).locator('[name=person]').getAttribute('aria-invalid') === 'false', 'al corregir deja de marcarse'); await decide(2).locator('[name=person]').fill('123'); await decide(2).getByLabel(/Reiniciar con aviso/).check(); estado.llamadas = []; await page.screenshot({ path: path.join(SHOTS, 'equipos-decision.png') });
      await page.evaluate(() => { window.vacia = false; new MutationObserver(() => { if (document.querySelector('#lista .cargando')) window.vacia = true; }).observe(document.querySelector('#lista'), { childList: true, subtree: true }); });
      await decide(2).getByRole('button', { name: 'Aprobar el equipo' }).dblclick(); await page.getByText('NUEVO-2 aprobado. Falta que el equipo se conecte').waitFor();
      ok(escritas().length === 1 && escritas()[0].tenant === B && JSON.stringify(escritas()[0].cuerpo) === JSON.stringify({ person: '123', asset_code: 'ACT_0015', restart_with_notice: true }), `una sola vez, con su empresa ${JSON.stringify(escritas())}`);
      await page.waitForFunction(() => document.querySelectorAll('#aprobar tbody tr').length === 3); ok(await page.evaluate(() => document.activeElement.getAttribute('role') === 'status' && !window.vacia), 'el foco queda en el resultado y la lista no se vacía');
      estado.llamadas = []; await fila(1).getByRole('button', { name: 'Aprobar' }).click(); await decide(1).locator('[name=person]').press('Enter'); await page.getByText('NUEVO-1 aprobado').waitFor(); ok(escritas()[0].tenant === A && JSON.stringify(escritas()[0].cuerpo) === JSON.stringify({ person: null, asset_code: null }), 'con la sugerida, por teclado');
      eq3.escribe = { status: 409, detail: undefined }; await fila(3).getByRole('button', { name: 'Aprobar' }).click(); await decide(3).getByRole('button', { name: 'Aprobar el equipo' }).click(); await page.getByText('Otra persona ya decidió').waitFor(); eq3.escribe = null; ok(true, 'ya decidida por otra persona');
      estado.llamadas = []; await fila(4).getByRole('button', { name: 'Rechazar' }).click(); ok(!escritas().length && /no quedará en Keeper/.test(await decide(4).innerText()), 'rechazar pide confirmar'); await decide(4).getByRole('button', { name: 'Cancelar' }).click(); ok(await decide(4).count() === 0 && await page.evaluate(() => document.activeElement.textContent === 'Rechazar'), 'cancelar devuelve el foco');
      await fila(4).getByRole('button', { name: 'Rechazar' }).click(); await decide(4).getByRole('button', { name: 'Rechazar el equipo' }).click(); await page.getByText('NUEVO-4 rechazado').waitFor(); ok(escritas().length === 1 && /\/reject$/.test(escritas()[0].p), 'rechazado');
      await limpio(page, 'decisiones'); ok(!errores.length, `decisiones: consola limpia ${errores}`); await ctx.close();
    }
    { // Sin permiso de aprobar, caída y empresa elegida.
      cierra(); eq3.pendientes = false; const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true });
      await page.goto(`${BASE}/motor/#/equipos`); await page.getByText('PC-2').first().waitFor(); ok(!await page.getByRole('button', { name: /Por aprobar/ }).count() && !estado.llamadas.some(x => x.p === '/engine/enrollment-requests'), 'sin permiso: no se pide ni se muestra');
      eq3.pendientes = true; estado.caida = '/engine/devices'; await page.reload(); await page.getByRole('button', { name: 'Volver a intentar' }).first().waitFor(); estado.caida = ''; await page.getByRole('button', { name: 'Volver a intentar' }).first().click(); await page.getByText('PC-2').first().waitFor(); ok(true, 'caída y reintento');
      estado.llamadas = []; await page.locator('#empresa').selectOption(B); await page.waitForFunction(() => document.querySelectorAll('#lista tbody tr').length === 1); ok(estado.llamadas.some(x => x.p === '/engine/devices' && x.q.tenant_id === B) && estado.llamadas.some(x => x.p === '/engine/enrollment-requests' && x.q.tenant_id === B), 'una empresa');
      ok(!errores.length, `equipos: consola limpia ${errores}`); await ctx.close();
    }
    // Ficha del equipo.
    for (const ancho of [1366, 375]) {
      cierra(); const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true }, ancho);
      await page.goto(`${BASE}/motor/#/e/${A}/${id(903)}`); await page.getByRole('heading', { name: 'PC-3', exact: true }).waitFor(); await page.getByText('Cambio de puesto').waitFor(); await page.getByText('Medición de actividad').first().waitFor();
      const m = await page.locator('main').innerText(), pedidas = estado.llamadas.filter(x => x.p !== '/engine/companies').map(x => x.p);
      ok(pedidas.length <= 6 && new Set(pedidas).size === pedidas.length, `6 llamadas o menos: ${pedidas}`);
      ok(/Lo tiene Persona 3/.test(m) && await page.locator(`main a[href="#/p/${A}/${id(3)}"]`).count() === 1 && /Instalación de programas/.test(m) && /Le pasa a más de la mitad de los equipos/.test(m) && /Sin detalle/.test(m) && await page.locator(`main a[href="#/m/instalacion"]`).count() === 1, 'quién lo tiene y qué falla');
      ok(/Procesador/.test(m) && /Versión 12/.test(m) && /Reiniciar: hecha/.test(m) && /Fuera de tu alcance/.test(m) && /Inscripción/.test(m), 'datos, órdenes e historia');
      ok(/Entregado al inscribirse/.test(m), 'la historia dice cuándo se entregó');
      ok(await page.locator(`main a[href="/equipo.php?id=${id(903)}"]`).count() >= 1, 'las acciones siguen en el panel actual');
      await limpio(page, `ficha del equipo ${ancho}`); await page.screenshot({ path: path.join(SHOTS, `equipo-${ancho}.png`), fullPage: true });
      // Registro.
      ok(/Primer ingreso del día/.test(m) && /Endurecimiento: esperando la orden desde el panel, paso 0/.test(m) && /codigo_que_no_existe/.test(m) && /Error de Windows 5/.test(m), 'registro con texto llano y, si no lo hay, el código');
      await page.getByRole('button', { name: 'Errores' }).click(); await page.waitForFunction(() => document.querySelectorAll('#s-registro tbody tr').length === 1); ok(estado.llamadas.some(x => x.p === '/audit/client-logs' && x.q.level === 'error' && x.tenant === A), 'registro por nivel');
      await page.getByRole('button', { name: 'Todo' }).click(); await page.getByRole('button', { name: 'Cargar más' }).click(); await page.waitForFunction(() => document.querySelectorAll('#s-registro tbody tr').length === 4); ok(true, 'cargar más registro');
      ok(!errores.length, `ficha del equipo ${ancho}: consola limpia ${errores}`); await ctx.close();
    }
    { // Reasignar y perdido.
      cierra(); const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true });
      await page.goto(`${BASE}/motor/#/e/${A}/${id(903)}`); await page.getByText('Cambio de puesto').waitFor();
      const s = page.locator('#s-asignar'); await s.getByLabel('Buscar persona').fill('Persona'); await page.waitForFunction(() => document.querySelectorAll('#s-asignar option[value]:not([value=""])').length > 0);
      ok(estado.llamadas.some(x => x.p === '/engine/people' && x.q.tenant_id === A && x.q.q === 'Persona'), 'busca solo en su empresa');
      await s.getByLabel('Asignar a').selectOption(id(2)); await s.getByRole('button', { name: 'Asignar equipo' }).click(); ok(!escritas().length, 'sin motivo no se envía');
      await s.getByLabel(/Motivo/).fill('Cambio de puesto'); await s.getByRole('button', { name: 'Asignar equipo' }).click();
      await s.screenshot({ path: path.join(SHOTS, 'equipo-asignar.png') }); const aviso = await s.innerText(); ok(/El total de hoy queda a nombre de Persona 3/.test(aviso) && /órdenes pendientes se cancelan/.test(aviso) && /ya tiene un equipo: PC-2/.test(aviso) && !escritas().length, `se lee antes de guardar: ${aviso}`);
      eq3.escribe = { status: 412 }; await s.getByRole('button', { name: 'Sí, asignar' }).click(); await page.getByText('Otra persona cambió este equipo').waitFor(); eq3.escribe = null; ok(true, 'cambio de otra persona');
      await page.evaluate(() => { window.nodos = ['#s-registro', '#s-perdido', '#s-historia'].map(q => document.querySelector(q)); });
      estado.llamadas = []; await s.getByRole('button', { name: 'Sí, asignar' }).dblclick(); await page.getByText('El equipo entra solo en su próximo envío').waitFor(); const w = escritas();
      ok(await page.evaluate(() => window.nodos.every(n => n.isConnected) && document.activeElement.name === 'q'), 'tras asignar no se rehace la página ni se pierde el foco');
      ok(w.length === 1 && w[0].tenant === A && w[0].match === '"5"' && /^[0-9a-f-]{36}$/.test(w[0].llave) && JSON.stringify(w[0].cuerpo) === JSON.stringify({ user_id: id(2), reason: 'Cambio de puesto' }) && estado.llamadas.filter(x => /assignments$/.test(x.p)).length === 1, `asignado una vez y se lee de nuevo ${JSON.stringify(w)}`);
      const x = page.locator('#s-perdido'); ok(/La ubicación de este equipo está apagada/.test(await x.innerText()), 'perdido sin ubicación: lo dice');
      await x.getByLabel('Qué pasó').fill('Robo'); await x.getByLabel(/Escribe PERDIDO/).fill('perdida'); estado.llamadas = []; await x.getByRole('button', { name: 'Marcar como perdido' }).click(); ok(!escritas().length && /Escribe PERDIDO/.test(await x.innerText()), 'sin la palabra no se envía');
      await x.getByLabel(/Escribe PERDIDO/).fill('PERDIDO'); await x.getByRole('button', { name: 'Marcar como perdido' }).click(); await page.getByText('Quedó marcado como perdido').waitFor(); ok(await page.evaluate(() => window.nodos.every(n => n.isConnected) && document.activeElement.name === 'palabra') && /Robo/.test(await page.locator('#cabecera').innerText()), 'perdido: en su lugar y con el aviso arriba'); ok(JSON.stringify(escritas()[0].cuerpo) === JSON.stringify({ lost: true, reason: 'Robo', confirmation: 'PERDIDO' }) && escritas()[0].tenant === A, 'perdido');
      await page.locator('#s-perdido').getByLabel(/Escribe CERRAR/).fill('CERRAR'); await page.getByRole('button', { name: 'Cerrar el caso' }).click(); await page.getByRole('button', { name: 'Marcar como perdido' }).waitFor(); ok(escritas()[1].cuerpo.lost === false && escritas()[1].cuerpo.confirmation === 'CERRAR', 'caso cerrado');
      await page.goto(`${BASE}/motor/#/e/${B}/${id(904)}`); await page.getByRole('heading', { name: 'PC-4', exact: true }).waitFor(); ok(/a toda hora, también fuera del horario/.test(await page.locator('#s-perdido').innerText()), 'perdido con ubicación: lo dice');
      estado.caida = '/assignments'; await page.goto(`${BASE}/motor/#/e/${A}/${id(901)}`); await page.locator('#s-historia').getByRole('button', { name: 'Volver a intentar' }).waitFor(); ok(/Taxi <img src=x/.test(await page.locator('main').innerText()) && /Datos del equipo/.test(await page.locator('main').innerText()), 'una sección falla y las demás se ven'); estado.caida = ''; await page.locator('#s-historia').getByRole('button', { name: 'Volver a intentar' }).click(); await page.getByText('Cambio de puesto').waitFor();
      await page.goto(`${BASE}/motor/#/e/${A}/${id(999)}`); await page.getByText('No encontramos este equipo').waitFor(); ok(true, 'equipo que no existe');
      await limpio(page, 'ficha del equipo, escrituras'); ok(!errores.length, `escrituras: consola limpia ${errores}`); await ctx.close();
    }

    // Personas.
    for (const ancho of [1366, 375]) {
      estado.dash = 0; estado.llamadas = [];
      const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true }, ancho);
      await page.goto(`${BASE}/motor/`);
      await page.getByText('PC-1, agente 4.0.30').waitFor(); await page.getByText('163 de 219 personas').waitFor();
      ok(estado.llamadas.filter(x => x.p.startsWith('/engine/')).every(x => !x.tenant), 'varias empresas: sin X-Tenant-ID');
      ok(estado.dash === 3, 'un día sin jornada no se muestra: retrocede');
      const t = await page.locator('main').innerText();
      ok(/Busca a una persona/.test(t) && /163 de 219 personas/.test(t) && /56 de 219, fuera del promedio/.test(t) && /158 de 220/.test(t) && /5 empresas internas, 2 firmas/.test(t), 'cifras y empresas');
      ok(/Ana <img src=x/.test(t) && /Instalar Keeper o marcar que no se monitorea/.test(t) && /Revisar el equipo/.test(t) && /Endurecido/.test(t), 'estados y qué revisar');
      ok((await page.locator('.equipos li').first().innerText()).includes('Persona 2'), 'primero quien no envía');
      await limpio(page, `personas ${ancho}`);
      await page.screenshot({ path: path.join(SHOTS, `personas-${ancho}.png`), fullPage: true });
      await page.getByRole('button', { name: 'Cargar más' }).click(); await page.getByText('Empresa Dos. PC-4').waitFor();
      ok(await page.locator('.equipos li').count() === 4, 'cargar más agrega');
      estado.llamadas = []; await page.locator('#q').pressSequentially('persona 2', { delay: 20 }); await page.waitForFunction(() => document.querySelectorAll('.equipos li').length === 1);
      ok(estado.llamadas.filter(x => x.p === '/engine/people').length === 1, `la búsqueda espera y llama una vez (${estado.llamadas.length})`);
      await page.locator('#q').fill('zzz'); await page.getByText('Nadie coincide').waitFor(); await page.getByRole('button', { name: 'Quitar filtros' }).click(); await page.getByText('PC-1, agente 4.0.30').waitFor();
      ok(await page.locator('#q').inputValue() === '', 'quitar filtros');
      await page.getByRole('button', { name: /Sin equipo/ }).click(); await page.waitForFunction(() => document.querySelectorAll('.equipos li').length === 1);
      ok(await page.evaluate(() => document.activeElement.dataset.estado === 'no_device' && document.activeElement.getAttribute('aria-pressed') === 'true'), 'el filtro conserva el foco');
      await page.getByRole('button', { name: /Fuera de horario ayer/ }).click(); await page.waitForFunction(() => document.querySelectorAll('.equipos li').length === 2);
      { const l = await page.locator('#lista').innerText(); ok(/Ayer, 1 h 20 min fuera de horario/.test(l) && /Ayer, 2 h 00 min fuera de horario/.test(l) && /Revisar el equipo/.test(l) && estado.llamadas.some(x => x.q.after_hours === 'true' && !x.q.state), 'fuera de horario ayer: su filtro y su aviso, sin quitar lo demás por revisar'); }
      ok(await page.evaluate(() => document.activeElement.dataset.estado === 'after_hours' && document.activeElement.getAttribute('aria-pressed') === 'true'), 'y conserva el foco');
      await page.getByRole('button', { name: /Todas/ }).click(); await page.getByText('PC-1, agente 4.0.30').waitFor(); ok(!/10 min fuera de horario/.test(await page.locator('#lista').innerText()), 'menos de una hora no se marca');
      await page.locator('#empresa').selectOption(A); await page.getByRole('heading', { level: 1, name: 'Grupo Uno' }).waitFor(); await page.locator('#firma').selectOption(F2); await page.waitForTimeout(150);
      ok(estado.llamadas.some(x => x.q.firm_id === F2 && x.q.tenant_id === A), 'firma y empresa van en la consulta');
      await page.locator('#empresa').selectOption(B); await page.waitForTimeout(150);
      ok(await page.locator('#caja-firma').isHidden() && estado.llamadas.at(-1).q.firm_id === undefined || !estado.llamadas.some(x => x.q.tenant_id === B && x.q.firm_id), 'cambiar de empresa quita la firma');
      estado.failed = [{ id: A, name: 'Grupo Uno' }]; await page.locator('#empresa').selectOption(''); await page.getByText('No se pudo leer Grupo Uno').waitFor(); estado.failed = [];
      estado.caida = '/engine/people'; await page.getByRole('button', { name: /Envía datos/ }).click(); await page.getByText('Keeper no respondió').waitFor(); estado.caida = ''; await page.locator('#lista [data-reintentar]').click(); await page.getByText('PC-1, agente 4.0.30').waitFor();
      ok(!errores.length, `personas ${ancho}: consola limpia ${errores.join(' | ')}`);
      await ctx.close();
    }

    // Módulos.
    for (const ancho of [1366, 375]) {
      const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true }, ancho);
      estado.dash = 0; await page.goto(`${BASE}/motor/`); await page.getByText('163 de 219 personas').waitFor(); estado.llamadas = [];
      await page.getByRole('link', { name: 'Módulos', exact: true }).click(); await page.getByRole('heading', { level: 1, name: '2 de 6 módulos tienen algo fallando' }).waitFor();
      const s = async x => page.locator(x).innerText(), t = await s('main');
      ok(estado.llamadas.length === 1 && !estado.llamadas[0].tenant && await page.locator('#nav-modulos').getAttribute('aria-current') === 'page' && await page.locator('#nav-personas').getAttribute('aria-current') === null, 'módulos: una llamada y menú marcado');
      ok(/Apagados o sin uso/.test(t) && /Traen datos/.test(t) && /Con fallas/.test(t) && /No se pudo calcular/.test(t) && t.indexOf('No se pudo calcular') < t.indexOf('Con fallas'), 'cuatro grupos; lo que no se pudo calcular va primero');
      ok(/El equipo no pudo aplicarlo/.test(t) && /One responde, pero la lista llega vacía/.test(t) && /No se puede leer el registro de accesos/.test(t) && /Sin detalle/.test(t) && !/codigo_que_no_existe/.test(t) && /160 personas/.test(t) && /No depende de equipos/.test(t), 'qué falla y equipos con dato');
      ok(await page.locator('.camino').first().getAttribute('aria-label').then(x => /Se captura: /.test(x)), 'el recorrido se lee con lector de pantalla');
      await limpio(page, `módulos ${ancho}`); await page.screenshot({ path: path.join(SHOTS, `modulos-${ancho}.png`), fullPage: true });
      await page.locator('#mq').fill('ubicacion'); ok(await page.locator('.fila').count() === 1, 'busca sin tildes'); await page.locator('#mq').fill('zzz'); await page.getByRole('button', { name: 'Quitar filtros' }).click(); ok(await page.locator('.fila').count() === 6, 'quitar filtros');
      await page.locator('[data-origen="external"]').click(); ok(await page.locator('.fila').count() === 1 && await page.evaluate(() => document.activeElement.dataset.origen === 'external'), 'filtra por origen y conserva el foco'); await page.locator('[data-origen=""]').click();
      await page.locator('a.fila', { hasText: 'Instalación' }).click(); await page.getByText('Equipo por equipo').waitFor();
      const m = await s('main'); ok(/8 equipos/.test(m) && /179 equipos/.test(m) && /Agente 4.0.30/.test(m) && /144 equipos/.test(m) && /El agente no lo reporta/.test(m) && /Equipo de <img/.test(m) && !/raro/.test(m), 'un módulo: fallas, datos y equipos');
      ok((await page.locator('#equipos tbody tr').first().innerText()).includes('Con falla'), 'primero los que fallan');
      await limpio(page, `módulo ${ancho}`); await page.screenshot({ path: path.join(SHOTS, `modulo-${ancho}.png`), fullPage: true });
      await page.getByRole('button', { name: 'Cargar más' }).click(); await page.waitForFunction(() => document.querySelectorAll('#equipos tbody tr').length === 3); ok(true, 'cargar más equipos');
      await page.locator('#equipos a').first().click(); await page.getByText('Todo el período cabe en').waitFor(); ok(/#\/p\//.test(page.url()), 'el equipo lleva a la ficha');
      await page.goto(`${BASE}/motor/#/m/noexiste`); await page.reload(); await page.getByText('Este módulo no está').waitFor();
      estado.atrasado = true; await page.goto(`${BASE}/motor/#/modulos`); await page.reload(); await page.getByText('El cálculo está atrasado').waitFor(); estado.atrasado = false;
      estado.calculado = null; await page.reload(); await page.getByText('Todavía no se ha calculado').waitFor(); ok(/158 de 222|158 de 220/.test(await s('main')), 'sin calcular no rompe'); estado.calculado = hace(4);
      estado.caida = '/engine/modules'; await page.reload(); await page.getByText('No se pudo leer el estado de los módulos').waitFor(); estado.caida = ''; await page.locator('[data-reintentar]').click(); await page.getByRole('heading', { level: 1, name: '2 de 6' }).waitFor();
      estado.llamadas = []; await page.locator('#empresa').selectOption(A); await page.waitForTimeout(200); ok(estado.llamadas.some(x => x.p === '/engine/modules' && x.q.tenant_id === A) && await page.locator('#caja-firma').isHidden(), 'la empresa filtra y la firma no aplica');
      ok(!errores.length, `módulos ${ancho}: consola limpia ${errores.join(' | ')}`); await ctx.close();
    }

    // Ficha.
    for (const ancho of [1366, 375]) {
      const { ctx, page, errores } = await abrir({ tenant: null, plataforma: true }, ancho);
      await page.goto(`${BASE}/motor/`); await page.getByText('PC-1, agente 4.0.30').waitFor(); estado.llamadas = [];
      const enlace = page.locator('a.persona', { hasText: 'PC-1,' }); await enlace.focus(); await page.keyboard.press('Enter');
      await page.getByText('Todo el período cabe en').waitFor(); await page.getByText('Reiniciar: hecha').waitFor(); await page.getByText('Solo avisa, no bloquea').first().waitFor(); await page.getByText('56,3 %').waitFor();
      ok(estado.llamadas.length <= 10, `la ficha hace ${estado.llamadas.length} llamadas`);
      ok(estado.llamadas.filter(x => !x.p.startsWith('/engine/')).every(x => x.tenant === A), 'cada lectura lleva su empresa');
      ok(await page.evaluate(() => document.activeElement.id === 'main'), 'el foco pasa a la ficha');
      const s = async x => page.locator(x).innerText();
      ok(!estado.llamadas.some(x => /diagnosis/.test(x.p)), 'el diagnóstico no se pide al abrir');
      ok(/41,7 %/.test(await s('#s-pct')) && /56,3 %/.test(await s('#s-pct')) && /3 h 20 min de 8 h 00 min/.test(await s('#s-pct')) && /4 h 00 min de 8 h 00 min/.test(await s('#s-pct')), 'porcentajes de la API con su cuenta');
      ok(/Bloqueado\s+Sin datos/.test(await s('#cifras')), 'bloqueado sin medir no es cero');
      ok(/21 min tarde/.test(await s('#s-dias')), 'llegada tarde');
      ok(/Regla de la sede: Sede Norte/.test(await s('#s-alc')) && /8 bloqueos y 1 permitido/.test(await s('#s-alc')) && /La persona/.test(await s('#s-alc')) && /One no ha entregado ninguna/.test(await s('#s-alc')) && /Sin detalle/.test(await s('#s-alc')) && !/codigo_que_no_existe/.test(await s('#s-alc')), 'alcance con sus motivos');
      ok(/8:00 a\. m\./.test(await s('#s-alc')) && !/m\.\./.test(await s('main')) && /lun, mar, mié, jue, vie/.test(await s('#s-alc')) && /Colombia/.test(await s('#s-alc')), 'horario');
      ok(/No llega/.test(await s('#s-ent')) && /Sin ruta/.test(await s('#s-ent')), 'entrega');
      ok(/Windows 11 Pro/.test(await s('#s-equipo')) && /16 GB/.test(await s('#s-equipo')) && /Instalado, no corre/.test(await s('#s-equipo')) && /Sin dato/.test(await s('#s-equipo')), 'equipo');
      ok(/El agente no pudo completar la acción/.test(await s('#s-prot')) && /ControlNuevo/.test(await s('#s-prot')) && /Todavía no informa/.test(await s('#s-prot')), 'protección');
      ok(/Jefa Uno/.test(await s('#s-pres')) && /Firma Alfa/.test(await s('#s-pres')), 'datos de la persona');
      const v = await s('#s-apps'); ok(/WhatsApp|2 páginas/.test(v) && /Por revisar/.test(v) && /Otras \(2\)/.test(v) && !/Keeper\n/.test(v), 'ventanas agrupadas, sin las del sistema');
      await page.locator('#vq').fill('whatsapp'); await page.waitForTimeout(50); ok(/Google Chrome/.test(await s('#s-apps table')) && !/WINWORD/.test(await s('#s-apps table')) && await page.evaluate(() => document.activeElement.id === 'vq'), 'buscar ventana conserva el foco'); await page.locator('#vq').fill('');
      await page.locator('[data-grupo="pagina"]').click(); ok(/Página sin reconocer/.test(await s('#s-apps table')) && /Su navegador/.test(await s('#s-apps table')) && /WhatsApp Web/.test(await s('#s-apps table')), 'por página, con quién lo configuró');
      await page.locator('#s-apps details').first().locator('summary').click(); ok(/Caso <img/.test(await s('#s-apps')), 'el título se muestra como texto');
      await page.locator('[data-clase="unproductive"]').click(); ok(/Spotify/.test(await s('#s-apps table')) && !/WINWORD/.test(await s('#s-apps table')), 'filtro por clasificación'); await page.locator('[data-clase=""]').click();
      ok(await page.locator('#s-bloques .seg').count() === 4 && await page.locator('#s-bloques .pista .seg.fuera').count() === 1 && await page.locator('#s-bloques .pista .jornada').count() === 1 && await page.locator('#s-bloques .seg.uso').first().evaluate(x => parseFloat(x.style.width) > 0 && x.offsetWidth > 0), 'bloques con ancho, con la jornada y lo de fuera de horario marcado');
      ok(/Fuera de horario/.test(await s('#s-bloques')) && /1 h 15 min fuera de horario/.test(await s('#cifras')), 'fuera de horario en las cifras y en el día');
      await page.locator('#s-bloques summary').click(); ok(/En uso, fuera de horario/.test(await s('#s-bloques')), 'y en la lista de bloques');
      await limpio(page, `ficha ${ancho}`); await page.screenshot({ path: path.join(SHOTS, `ficha-${ancho}.png`), fullPage: true });
      estado.llamadas = []; await page.locator('[data-periodo="semana"]').click(); await page.getByText('No laborable: festivo').waitFor(); await page.waitForTimeout(150);
      ok(estado.llamadas.map(x => x.p.split('/').pop()).sort().join() === 'activity,productivity,windows', `cambiar de período solo lee lo suyo (${estado.llamadas.map(x => x.p.split('/').pop())})`);
      ok(/Sin datos: el equipo no se conectó/.test(await s('#s-dias')) && await page.locator('#s-bloques').isHidden() && /1 de 4 días laborables sin datos/.test(await s('#cifras')), 'un día sin datos no es cero');
      ok(await page.locator('#s-dias tbody .mini.aviso', { hasText: '1 h 15 min' }).count() === 1 && /Sin datos/.test(await page.locator('#s-dias tbody tr').nth(1).locator('td').nth(5).innerText()) && /^0 min/.test(await page.locator('#s-dias tbody tr').first().locator('td').nth(5).innerText()), 'columna fuera de horario: con tiempo, sin dato y en cero');
      await limpio(page, `ficha semana ${ancho}`);
      estado.caida = '/windows'; await page.locator('[data-periodo="ayer"]').click(); await page.locator('#s-apps [data-reintentar]').waitFor(); ok(/Mé?|En uso/.test(await s('#s-dias')) && await page.locator('#s-dias table').count() === 1, 'una sección caída no tapa las demás'); estado.caida = ''; await page.locator('#s-apps [data-reintentar]').click(); await page.getByText('Todo el período cabe en').waitFor();
      await page.locator('[data-ir="s-diag"]').click(); await page.getByText('Caídas de la captura: 19').waitFor();
      ok(/1 con falla, 1 sin dato y 0 apagados/.test(await s('#s-diag')) && /Completo, paso 7/.test(await s('#s-diag')) && /30 min en llamada/.test(await s('#s-diag')) && /Sin detalle/.test(await s('#s-diag')) && !/codigo_raro/.test(await s('#s-diag')) && await page.locator('#s-diag a[href="#/m/sesion"]').count() === 1 && estado.llamadas.filter(x => /diagnosis/.test(x.p)).length === 1, 'diagnóstico: una llamada, fallas primero y enlace al módulo');
      await page.locator('[data-ir="s-prot"]').click(); ok(await page.evaluate(() => document.activeElement.id === 's-prot'), 'el índice lleva a la sección');
      await page.getByRole('link', { name: 'Todas las personas' }).click(); await page.getByRole('heading', { level: 1, name: 'Busca a una persona' }).waitFor();
      ok(!errores.length, `ficha ${ancho}: consola limpia ${errores.join(' | ')}`);
      // Sin equipo, sin reporte, sin datos y persona que no existe.
      estado.actividad = { data: [D(hoy, { reported: false, active_seconds: 0, first_activity: null, last_activity: null, status: 'sin_actividad' })], totals: { ...totales, active_seconds: 0, locked_seconds: null, productivity_percent: null, focus_score: null, workday_expected_seconds: 0 } }; estado.llamadas = [];
      await page.goto(`${BASE}/motor/#/p/${A}/${P3.id}`); await page.reload(); await page.getByText('no tiene ningún equipo en Keeper').waitFor(); await page.getByText('no se calcula ningún porcentaje').waitFor();
      ok(/Sin datos: no tiene equipo en Keeper/.test(await s('#s-dias')) && !estado.llamadas.some(x => x.p.startsWith('/devices/') || x.p === '/reports/productivity') && !/0 min/.test(await s('#cifras')), 'sin equipo: sin datos y sin llamadas de más'); await limpio(page, `sin equipo ${ancho}`);
      estado.diag = { ...diagnostico, device_id: null, data: [] }; await page.locator('[data-ir="s-diag"]').click(); await page.getByText('Sin equipo no hay diagnóstico').waitFor(); estado.diag = null;
      estado.actividad = null; estado.seg = null; await page.goto(`${BASE}/motor/#/p/${A}/${P1.id}`); await page.reload(); await page.getByText('no ha enviado su primer reporte').waitFor(); estado.seg = seguridad;
      await page.goto(`${BASE}/motor/#/p/${A}/${id(999)}`); await page.reload(); await page.getByText('No encontramos a esta persona').waitFor();
      await page.goto(`${BASE}/motor/#/p/no/vale`); await page.reload(); await page.getByRole('heading', { level: 1, name: 'Busca a una persona' }).waitFor(); ok(true, 'rutas raras no rompen');
      await ctx.close();
    }
    console.log(`PASS motor panel ${process.env.KEEPER_BROWSER || 'firefox'} (${checks} comprobaciones). Capturas: ${SHOTS}`);
  } finally { await browser.close(); server.kill(); }
})().catch(e => { console.error(e.message.split('\n').slice(0, 6).join('\n'), e.stack.split('\n').find(l => /motor-panel/.test(l)) || ''); process.exit(1); });
