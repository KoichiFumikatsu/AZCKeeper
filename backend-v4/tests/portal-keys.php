<?php
declare(strict_types=1);
use Keeper\{AccessScope,Config,Database,PortalKeys,PortalSubject,Util,Validator};

// Llave del Portal (servidor a servidor, 2026-11-26). Plan: docs/superpowers/plans/2026-11-26-portal-llave-servidor.md
function portalKeyTests(Database $db): void
{
    portalKeyCreateTests($db);
    portalKeySignatureTests($db);
    portalKeySubjectTests($db);
    portalKeyFirmEntryTests($db);
    portalKeyLeakTests($db);
    portalKeyMeOrgTests($db);
}

function portalKeyCreateTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $k = (new PortalKeys($db))->create($t, 'Portal LawyerDesk');
    check(str_starts_with($k['token'], 'pk1.') && strlen($k['token']) === 47 && strlen(Util::unb64($k['secret'])) === 32, 'a key has a token and a 32-byte secret');
    $row = $db->one('SELECT * FROM portal_keys WHERE tenant_id=? AND id=?', [$t, Util::bin($k['id'])]);
    check($row['token_hash'] === hash('sha256', substr($k['token'], 4), true) && !str_contains($row['secret_ciphertext'], Util::unb64($k['secret'])), 'the token is hashed and the secret is not stored readable');
    check(PortalKeys::open($row['secret_ciphertext']) === Util::unb64($k['secret']), 'the secret can be read back by Keeper');
    check((bool) $db->one("SELECT p.id FROM principals p JOIN integrations i ON i.tenant_id=p.tenant_id AND i.id=p.integration_id WHERE p.tenant_id=? AND p.integration_id=? AND p.kind='integration' AND i.auth_type='portal'", [$t, Util::bin($k['id'])]), 'the key has its own principal for the audit');
    $listed = (new PortalKeys($db))->list($t);
    check(count($listed) === 1 && $listed[0]['id'] === $k['id'] && !isset($listed[0]['token']) && !isset($listed[0]['secret']), 'the list never shows the token or the secret');
    // Integraciones del panel no la muestra ni la toca.
    $admin = adminFixture($db, [], [], true); $admin['tenant'] = $t;
    $ids = array_column(expect(adminRequest($admin, 'GET', '/integrations'), 200, 'integrations list')['data'], 'id');
    check(!in_array($k['id'], $ids, true), 'Integrations does not list the Portal key');
    check(adminRequest($admin, 'DELETE', '/integrations/' . $k['id'])[0] === 404, 'Integrations cannot revoke it');
    check((new PortalKeys($db))->revoke($t, Util::bin($k['id'])) && !(new PortalKeys($db))->revoke($t, Util::bin($k['id'])), 'revoke works once');
    check((int) $db->one('SELECT active FROM integrations WHERE tenant_id=? AND id=?', [$t, Util::bin($k['id'])])['active'] === 0, 'a revoked key is inactive');
    // Una fila negada sin motivo no entra.
    try { $db->run("INSERT INTO portal_requests (tenant_id,id,key_id,at,operation,outcome,http_status,request_id) VALUES (?,?,?,UTC_TIMESTAMP(6),'getUser','denied',403,?)", [$t, Util::bin(Util::uuid()), Util::bin($k['id']), Util::bin(Util::uuid())]); $ok = false; }
    catch (PDOException) { $ok = true; }
    check($ok, 'a denied request needs its reason');
    echo 'PASS portal key create (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Encabezados firmados como los firma el Portal. $over: created, nonce, secret, signed_uri (para probar alteraciones). */
function portalKeySign(array $key, string $method, string $uri, string $body, array $headers, array $over = []): array
{
    $components = ['@method', '@target-uri', 'authorization'];
    foreach (['keeper-on-behalf', 'keeper-portal-account', 'idempotency-key'] as $h) { if (isset($headers[$h])) { $components[] = $h; } }
    if ($body !== '') {
        $headers['content-type'] = 'application/json'; $headers['content-digest'] = 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':';
        $components[] = 'content-type'; $components[] = 'content-digest';
    }
    $created = $over['created'] ?? time();
    $params = '(' . implode(' ', array_map(static fn ($c) => '"' . $c . '"', $components)) . ');created=' . $created . ';expires=' . ($created + 30)
        . ';nonce="' . ($over['nonce'] ?? Util::b64(random_bytes(18))) . '";keyid="' . $key['id'] . '";alg="hmac-sha256"';
    $lines = [];
    foreach ($components as $c) { $lines[] = '"' . $c . '": ' . match ($c) { '@method' => $method, '@target-uri' => $over['signed_uri'] ?? $uri, default => $headers[$c] }; }
    $lines[] = '"@signature-params": ' . $params;
    $headers['signature-input'] = 'sig1=' . $params;
    $headers['signature'] = 'sig1=:' . base64_encode(hash_hmac('sha256', implode("\n", $lines), Util::unb64($over['secret'] ?? $key['secret']), true)) . ':';
    return $headers;
}

/** Pedido con la llave. $subject: "firm=<uuid>" etc. $over: account, idempotency, send_subject, send_body, send_path y los de portalKeySign. */
function portalKeyRequest(array $key, string $method, string $path, mixed $body = null, ?string $subject = null, array $over = []): array
{
    $uri = Config::get('ORIGIN') . '/portal/v1' . $path; $raw = $body === null ? '' : Util::json($body);
    $headers = ['authorization' => 'Bearer ' . $key['token'], 'keeper-portal-account' => $over['account'] ?? 'portal:prueba'];
    if ($subject !== null) { $headers['keeper-on-behalf'] = $subject; }
    if (isset($over['idempotency'])) { $headers['idempotency-key'] = $over['idempotency']; }
    $headers = portalKeySign($key, $method, $uri, $raw, $headers, $over);
    if (isset($over['send_subject'])) { $headers['keeper-on-behalf'] = $over['send_subject']; }
    if (isset($over['send_body'])) { $raw = Util::json($over['send_body']); }
    $sent = isset($over['send_path']) ? Config::get('ORIGIN') . '/portal/v1' . $over['send_path'] : $uri;
    $received = [];
    $curl = curl_init($sent);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => array_map(static fn ($k, $v) => $k . ': ' . $v, array_keys($headers), $headers),
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$received): int { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $received[strtolower($k)] = trim($v); } return strlen($line); }]);
    if ($raw !== '') { curl_setopt($curl, CURLOPT_POSTFIELDS, $raw); }
    $response = curl_exec($curl);
    if ($response === false) { throw new RuntimeException('HTTP connection failed'); }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
    $json = $response === '' || ($received['content-type'] ?? '') === 'image/jpeg' ? null : json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    if ($status >= 400) { (new Validator())->named('Problem', json_decode($response)); }
    return [$status, $json, $received, $response];
}

function portalKeySignatureTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Firma');
    $firms = expect(portalKeyRequest($key, 'GET', '/firms'), 200, 'firms with a signed request')['data'];
    check(in_array(Util::id($o['base']['firm_id']), array_column($firms, 'id'), true) && array_key_exists('external_id', $firms[0]), 'the key lists the firms with their One number');
    $nonce = Util::b64(random_bytes(18));
    expect(portalKeyRequest($key, 'GET', '/firms', null, null, ['nonce' => $nonce]), 200, 'first use of a nonce');
    [$s, $j] = portalKeyRequest($key, 'GET', '/firms', null, null, ['nonce' => $nonce]);
    check($s === 401 && $j['code'] === 'replayed_proof', 'the same nonce is not accepted twice');
    [$s] = portalKeyRequest($key, 'GET', '/firms', null, null, ['created' => time() - 120]);
    check($s === 401, 'an old signature is rejected');
    [$s] = portalKeyRequest($key, 'GET', '/firms', null, null, ['secret' => Util::b64(random_bytes(32))]);
    check($s === 401, 'a wrong secret is rejected');
    [$s] = portalKeyRequest($key, 'GET', '/firms?x=1', null, null, ['signed_uri' => Config::get('ORIGIN') . '/portal/v1/firms']);
    check($s === 401 || $s === 422, 'a query added after signing is rejected');
    [$s, $j] = portalKeyRequest($key, 'GET', '/firms', null, 'firm=' . Util::id($o['base']['firm_id']));
    check($s === 422 && $j['detail'] === 'subject_not_allowed', 'firms is asked without a name');
    [$s, $j] = portalKeyRequest($key, 'GET', '/firms', null, null, ['account' => 'otro:1']);
    check($s === 422 && $j['detail'] === 'portal_account_invalid', 'the Portal account must be keeper:<id> or portal:<id>');
    $log = $db->run('SELECT operation,outcome,portal_account FROM portal_requests WHERE tenant_id=? AND key_id=? ORDER BY at', [$t, Util::bin($key['id'])])->fetchAll();
    check(count($log) === 2 && $log[0]['operation'] === 'listPortalFirms' && $log[0]['outcome'] === 'delivered' && $log[0]['portal_account'] === 'portal:prueba', 'each delivered firms request leaves its row ' . json_encode($log));
    (new PortalKeys($db))->revoke($t, Util::bin($key['id']));
    [$s] = portalKeyRequest($key, 'GET', '/firms');
    check($s === 401, 'a revoked key stops working at once');
    echo 'PASS portal key signature (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function portalKeySubjectTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Quien pide');
    $id = fn (string $k): string => Util::id($o[$k]['id']);
    $get = fn (string $path, string $subject): array => portalKeyRequest($key, 'GET', $path, null, $subject);
    $detail = fn (array $r): ?string => $r[1]['detail'] ?? null;
    // Permisos fijos por tipo = los x-permission de sus rutas (+ titulos para firma y jefe): si el contrato cambia, esto avisa.
    $contract = (new Validator())->contract;
    foreach (PortalSubject::OPERATIONS as $kind => $ops) {
        $need = [];
        foreach ($contract['paths'] as $methods) { foreach ($methods as $op) { if (is_array($op) && in_array($op['operationId'] ?? '', $ops, true)) { $need[] = $op['x-permission']; } } }
        $need = array_values(array_unique($need));
        check(array_diff($need, PortalSubject::PERMISSIONS[$kind]) === [] && array_values(array_diff(PortalSubject::PERMISSIONS[$kind], $need)) === ($kind === 'person' ? [] : ['actividad.titulos_ver']), "permissions of $kind match its routes");
    }
    // Persona: solo lo suyo y nunca su actividad.
    $me = 'person=' . $id('agTorre');
    check($get('/users/' . $id('agTorre'), $me)[0] === 200, 'a person reads her own record');
    check($detail($get('/users/' . $id('juan'), $me)) === 'subject_scope', 'a person does not read someone else');
    check($detail($get('/users/' . $id('agTorre') . '/activity?from=2026-09-10&to=2026-09-11', $me)) === 'subject_route', 'a person never gets her activity');
    $absence = ['kind' => 'vacaciones', 'starts_at' => '2026-10-05T05:00:00Z', 'ends_at' => '2026-10-06T05:00:00Z', 'all_day' => true];
    check(portalKeyRequest($key, 'POST', '/absences', ['user_id' => $id('agTorre')] + $absence, $me)[0] === 201, 'a person registers her own absence');
    check($detail(portalKeyRequest($key, 'POST', '/absences', ['user_id' => $id('juan')] + $absence, $me)) === 'portal_self_only', 'and nobody else\'s');
    check($detail(portalKeyRequest($key, 'POST', '/absences', ['user_id' => $id('juan')] + $absence, 'firm=' . Util::id($o['base']['firm_id']))) === 'subject_route', 'a firm does not register absences');
    // Jefe: quienes le reportan, sin el mismo.
    $boss = 'boss=' . $id('coord2');
    check($get('/users/' . $id('jur808'), $boss)[0] === 200, 'a boss reads someone two levels below');
    check($detail($get('/users/' . $id('coord2'), $boss)) === 'subject_scope', 'a boss does not read himself as boss');
    check($detail($get('/users/' . $id('juan'), $boss)) === 'subject_scope', 'a boss does not read outside his team');
    // Nombre que falta, mal escrito, de otra empresa o desconocido.
    check($detail(portalKeyRequest($key, 'GET', '/users/' . $id('juan'))) === 'subject_required', 'without Keeper-On-Behalf there is no data');
    check($detail($get('/users/' . $id('juan'), 'firm=x')) === 'subject_invalid', 'a malformed name is a 422');
    $foreign = secondTenant($db);
    check($detail($get('/users/' . $id('juan'), 'firm=' . Util::id($foreign['firm_id']))) === 'subject_unknown', 'a firm of another company does not exist here');
    check($get('/tenants/' . Util::id($foreign['tenant_id']) . '/devices', 'firm=' . Util::id($o['base']['firm_id']))[0] === 404, 'another company in the route is 404');
    // El nombre va firmado: cambiarlo despues de firmar rompe la firma.
    [$s] = portalKeyRequest($key, 'GET', '/users/' . $id('juan'), null, $me, ['send_subject' => 'firm=' . Util::id($o['base']['firm_id'])]);
    check($s === 401, 'the name cannot be swapped after signing');
    [$s] = portalKeyRequest($key, 'GET', '/users/' . $id('agTorre'), null, $me, ['send_path' => '/users/' . $id('juan')]);
    check($s === 401, 'the person in the route cannot be swapped after signing');
    check(portalKeyRequest($key, 'GET', '/absences?from=2026-09-10', null, $me)[0] === 200, 'a signed query works');
    [$s] = portalKeyRequest($key, 'GET', '/absences?from=2026-09-10', null, $me, ['send_path' => '/absences?from=2026-01-01']);
    check($s === 401, 'the query cannot be changed after signing');
    // Registro: entregado con su persona, negado con su motivo, cuenta del Portal guardada.
    $rows = $db->run('SELECT operation,outcome,reason,subject_kind,target_user_id,portal_account FROM portal_requests WHERE tenant_id=? AND key_id=?', [$t, Util::bin($key['id'])])->fetchAll();
    $hit = fn (callable $f): bool => (bool) array_filter($rows, $f);
    check($hit(fn ($x) => $x['operation'] === 'getUser' && $x['outcome'] === 'delivered' && $x['subject_kind'] === 'person' && $x['target_user_id'] === $o['agTorre']['id'] && $x['portal_account'] === 'portal:prueba'), 'a delivered request is logged with its person');
    check($hit(fn ($x) => $x['operation'] === 'getUserActivity' && $x['outcome'] === 'denied' && $x['reason'] === 'subject_route'), 'a denied request is logged with its reason');
    // Limite por llave + quien pide: su contador existe aparte del de la empresa.
    $bucket = hash('sha256', 'portal-key:' . bin2hex($t . Util::bin($key['id']) . 'person' . $o['agTorre']['id']));
    check(is_file(Config::get('RATE_DIR') . '/' . substr($bucket, 0, 2) . '/' . $bucket . '.json'), 'the limit counts per key and name');
    echo 'PASS portal key subject (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Mueve a esas personas de accessOrg a una firma nueva desde $at (UTC): cierra su asignacion abierta y abre otra. */
function portalKeyMoveToNewFirm(Database $db, array $o, array $keys, string $name, string $at): string
{
    $t = $o['tenant']; $firm = Util::bin(Util::uuid());
    $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm',?)", [$t, $firm, $name]);
    foreach ($keys as $k) {
        $u = $o[$k]['id'];
        $open = $db->one('SELECT * FROM user_assignments WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', [$t, $u]);
        $db->run('UPDATE user_assignments SET ends_at=? WHERE tenant_id=? AND id=?', [$at, $t, $open['id']]);
        $db->run('INSERT INTO user_assignments (tenant_id,id,user_id,firm_id,site_id,area_id,position_id,schedule_id,company_id,starts_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$t, Util::bin(Util::uuid()), $u, $firm, $open['site_id'], $open['area_id'], $open['position_id'], $open['schedule_id'], $open['company_id'], $at]);
        $db->run('UPDATE users SET firm_id=? WHERE tenant_id=? AND id=?', [$firm, $t, $u]);
    }
    return $firm;
}

function portalKeyFirmEntryTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Entrada');
    // juan pasa de la firma A a la B el 2026-09-10 a mediodia UTC (ese dia en cualquier zona de America).
    $firmB = portalKeyMoveToNewFirm($db, $o, ['juan'], 'Firma B', '2026-09-10 12:00:00');
    $a = 'firm=' . Util::id($o['base']['firm_id']); $b = 'firm=' . Util::id($firmB); $juan = Util::id($o['juan']['id']);
    $get = fn (string $subject, string $path): array => portalKeyRequest($key, 'GET', $path, null, $subject);
    $r = $get($b, "/users/$juan/day-summary?day=2026-09-09");
    check($r[0] === 403 && $r[1]['detail'] === 'before_firm_entry', 'firm B does not see the day before juan joined');
    check($get($b, "/users/$juan/day-summary?day=2026-09-10")[0] === 200, 'firm B sees the day juan joined');
    $r = $get($a, "/users/$juan/day-summary?day=2026-09-09");
    check($r[0] === 403 && $r[1]['detail'] === 'subject_scope', 'firm A no longer sees juan, not even his days there');
    $before10 = $get($b, '/reports/people?from=2026-09-09&to=2026-09-12'); $from10 = $get($b, '/reports/people?from=2026-09-10&to=2026-09-12');
    check($before10[0] === 200 && !str_contains($before10[3], $juan) && $from10[0] === 200 && str_contains($from10[3], $juan), 'a report that starts before he joined leaves him out');
    $r = $get($b, '/absences');
    check($r[0] === 403 && $r[1]['detail'] === 'date_required', 'firm absences need a start date');
    check($get($b, '/absences?from=2026-09-10')[0] === 200, 'with a start date they are fine');
    // Vuelve a A el 2026-09-12: A lo ve desde su regreso, no desde su primer tramo.
    $o['juan'] = $db->one('SELECT * FROM users WHERE tenant_id=? AND id=?', [$t, $o['juan']['id']]);
    $db->run('UPDATE user_assignments SET ends_at=? WHERE tenant_id=? AND user_id=? AND ends_at IS NULL', ['2026-09-12 12:00:00', $t, $o['juan']['id']]);
    $open = $db->one('SELECT * FROM user_assignments WHERE tenant_id=? AND user_id=? ORDER BY starts_at DESC LIMIT 1', [$t, $o['juan']['id']]);
    $db->run('INSERT INTO user_assignments (tenant_id,id,user_id,firm_id,site_id,area_id,position_id,schedule_id,company_id,starts_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$t, Util::bin(Util::uuid()), $o['juan']['id'], $o['base']['firm_id'], $open['site_id'], $open['area_id'], $open['position_id'], $open['schedule_id'], $open['company_id'], '2026-09-12 12:00:00']);
    $db->run('UPDATE users SET firm_id=? WHERE tenant_id=? AND id=?', [$o['base']['firm_id'], $t, $o['juan']['id']]);
    check($get($a, "/users/$juan/day-summary?day=2026-09-09")[1]['detail'] === 'before_firm_entry' && $get($a, "/users/$juan/day-summary?day=2026-09-12")[0] === 200, 'back in A, A sees him only from his return');
    echo 'PASS portal key firm entry (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Un pedido GET por operacion de la lista, sobre la persona $probe (y su equipo). */
function portalKeyCalls(Database $db, array $o, string $probe): array
{
    $t = $o['tenant']; $u = Util::id($o[$probe]['id']); $tid = Util::id($t);
    $dev = Util::id($db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$probe]['id']])['id']);
    $d = 'from=2026-09-10&to=2026-09-11';
    return ['getAdminDashboard' => "/dashboard?$d", 'getDashboardProblems' => '/dashboard/problems', 'listUsers' => '/users?limit=100', 'getUser' => "/users/$u",
        'getUserActivity' => "/users/$u/activity?$d", 'getUserWindows' => "/users/$u/windows?$d", 'getUserTimeline' => "/users/$u/timeline?day=2026-09-10",
        'getUserDaySummary' => "/users/$u/day-summary?day=2026-09-10", 'getUserEffectivePlan' => "/users/$u/effective-plan", 'listUserEffectivePlans' => "/users/effective-plans?user_ids=$u",
        'getPeopleReport' => "/reports/people?$d", 'getPresenceReport' => '/reports/presence?day=2026-09-10', 'getProductivity' => "/reports/productivity?$d", 'getAppsReport' => "/reports/apps?$d",
        'getSupervisorOverview' => '/reports/supervisor', 'getSupervisorPersonSummary' => "/users/$u/supervisor-summary?day=2026-09-10", 'listHolidays' => '/schedules/holidays',
        'listHolidayCalendars' => '/schedules/holiday-calendars', 'listAbsences' => "/absences?$d", 'listTenantDevices' => "/tenants/$tid/devices?limit=100", 'getDevice' => "/devices/$dev",
        'getTenantProtection' => "/tenants/$tid/protection", 'listSchedules' => '/schedules', 'getDoorDaily' => '/doors/daily?date=2026-09-10', 'listDoorPasses' => '/doors/passes?date=2026-09-10',
        'listInstallCoverage' => '/devices/install-coverage', 'getDeviceSecurity' => "/devices/$dev/security",
        'listOrganization' => '/organization?limit=100', 'getPersonScore' => "/score?$d", 'listAreaScores' => '/score/area?from=2026-09-10&to=2026-09-17', 'listTenants' => '/tenants', 'listDualJobAlerts' => '/reports/dual-job-alerts', 'getAppClassification' => '/app-classification', 'listDoors' => '/doors'];
}

/** Numeros de una respuesta, por ruta JSON, salvo los de configuracion. */
function portalKeyNumbers(mixed $v, array $skip, string $path = ''): array
{
    if (is_int($v) || is_float($v)) { return [$path => $v]; }
    if (!is_array($v)) { return []; }
    $out = [];
    foreach ($v as $k => $x) { if (!in_array((string) $k, $skip, true)) { $out += portalKeyNumbers($x, $skip, "$path/$k"); } }
    return $out;
}

function portalKeyLeakTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Fugas');
    portalKeyMoveToNewFirm($db, $o, ['jur808', 'zafra'], 'Firma B', '2026-09-02 12:00:00');
    $everyone = ['zafra', 'bl1', 'bl2', 'juan', 'ag808', 'agTorre', 'jur808', 'coord2'];
    // Un paso por puerta de cada persona el 2026-09-10 (mediodia UTC), para que pasos y resumen diario tengan de quien hablar.
    $door = Util::bin(Util::uuid()); $db->run("INSERT INTO doors (tenant_id,id,site_id,name,source_ref) VALUES (?,?,?,'Puerta fugas','leak-door')", [$t, $door, $o['teq']]);
    foreach ($everyone as $k) {
        $cid = Util::bin(Util::uuid());
        $db->run("INSERT INTO check_ins (tenant_id,id,event_id,source_identity,user_id,door_id,site_id,source,direction,occurred_at,body_hash) VALUES (?,?,?,'test:leak',?,?,?,'door','in','2026-09-10 17:00:00',?)",
            [$t, $cid, $cid, $o[$k]['id'], $door, $o['teq'], random_bytes(32)]);
    }
    $ids = function (array $keys) use ($db, $o, $t): array {
        $out = [];
        foreach ($keys as $k) { $out[] = Util::id($o[$k]['id']); $out[] = Util::id($db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$k]['id']])['id']); }
        return $out;
    };
    $cases = [['firm', Util::id($o['base']['firm_id']), 'juan', array_diff($everyone, ['jur808', 'zafra'])],
        ['boss', Util::id($o['coord2']['id']), 'ag808', ['ag808', 'jur808']], ['person', Util::id($o['agTorre']['id']), 'agTorre', ['agTorre']]];
    $fails = [];
    $platform = adminFixture($db, [], [], true); $platform['tenant'] = $t;
    foreach ($cases as [$kind, $sid, $probe, $visible]) {
        // El id de quien pide puede salir (p. ej. reports_to del equipo de un jefe): el Portal ya lo mando.
        $hidden = array_values(array_diff($ids(array_diff($everyone, $visible)), [$sid]));
        foreach (portalKeyCalls($db, $o, $probe) as $op => $path) {
            [$status, $json, , $raw] = portalKeyRequest($key, 'GET', $path, null, "$kind=$sid");
            $fail = null;
            if (!in_array($op, PortalSubject::OPERATIONS[$kind], true)) { if ($status !== 403 || ($json['detail'] ?? '') !== 'subject_route') { $fail = "should be subject_route, got $status"; } }
            // 404 sin reporte de seguridad (u otro dato que no existe): vale si el panel con alcance total tambien da 404.
            elseif ($status !== 200 && !($status === 404 && adminRequest($platform, 'GET', $path)[0] === 404)) { $fail = "status $status " . substr($raw, 0, 200); }
            elseif ($leak = array_values(array_filter($hidden, static fn (string $x): bool => str_contains($raw, $x)))) { $fail = 'shows people outside ' . json_encode($leak); }
            if ($fail !== null) { $fails[] = "$kind $op: $fail"; echo "LEAK-CHECK $kind $op: $fail\n"; }
        }
    }
    // Firma sin personas: ningun numero de personas, equipos, tiempos ni pasos puede salir distinto de 0. Si sale, esa ruta
    // suma a toda la empresa: se arregla para usar AdminAccess::usersSql o se saca de la lista (ver Step 3).
    $empty = Util::bin(Util::uuid()); $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm','Firma vacia')", [$t, $empty]);
    $config = ['limit', 'offset', 'version', 'calculation_version'];
    $tenantConfig = ['listHolidays', 'listHolidayCalendars', 'listSchedules'];
    foreach (portalKeyCalls($db, $o, 'juan') as $op => $path) {
        if (!in_array($op, PortalSubject::OPERATIONS['firm'], true) || in_array($op, $tenantConfig, true) || str_contains($path, Util::id($o['juan']['id'])) || str_contains($path, '/devices/') && !str_contains($path, 'install-coverage')) { continue; }
        [$status, $json, , $raw] = portalKeyRequest($key, 'GET', $path, null, 'firm=' . Util::id($empty));
        $numbers = $status === 200 ? array_filter(portalKeyNumbers($json, $config)) : [];
        if ($status !== 200 || $numbers !== []) { $fails[] = "empty firm $op: " . ($status !== 200 ? "status $status" : 'adds up ' . json_encode($numbers)); echo "LEAK-CHECK empty firm $op: $status " . json_encode($numbers) . "\n"; }
    }
    check($fails === [], 'every route keeps to its people ' . json_encode($fails));
    echo 'PASS portal key leaks (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** /me y /organization con la llave (pedido del Portal 2026-11-27): solo el cliente, y solo las unidades de quien pide. */
function portalKeyMeOrgTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $key = (new PortalKeys($db))->create($t, 'Me y organizacion');
    // Torre Bogota queda solo con gente de la firma B: la firma A no debe verla.
    $firmB = portalKeyMoveToNewFirm($db, $o, ['zafra', 'bl2', 'agTorre'], 'Firma B', '2026-09-02 12:00:00');
    $id = fn (string $k): string => Util::id($o[$k]['id']);
    $firmA = 'firm=' . Util::id($o['base']['firm_id']);
    $me = expect(portalKeyRequest($key, 'GET', '/me', null, $firmA), 200, 'me with the key');
    $tenant = $db->one('SELECT name,timezone FROM tenants WHERE tenant_id=?', [$t]);
    check(array_keys($me) === ['tenant'] && $me['tenant'] === ['id' => Util::id($t), 'name' => $tenant['name'], 'timezone' => $tenant['timezone']], 'me with the key is only the client: id, name and time zone ' . json_encode($me));
    check(array_keys(expect(portalKeyRequest($key, 'GET', '/me', null, 'person=' . $id('juan')), 200, 'me as a person')) === ['tenant'], 'the same for a person, without her user or permissions');
    $units = fn (string $subject): array => array_column(expect(portalKeyRequest($key, 'GET', '/organization?limit=100', null, $subject), 200, "organization $subject")['data'], 'id');
    $u = fn (string $k): string => Util::id($o[$k]);
    $a = $units($firmA);
    check(in_array(Util::id($o['base']['firm_id']), $a, true) && in_array($u('teq'), $a, true) && in_array($u('med'), $a, true) && in_array($u('agentes'), $a, true) && in_array($u('juridica'), $a, true),
        'the firm sees itself and the sites and areas where it has people');
    check(!in_array(Util::id($firmB), $a, true) && !in_array($u('torre'), $a, true) && !in_array($u('azc'), $a, true) && !in_array($u('bl'), $a, true), 'and nothing of another firm or where it has nobody ' . json_encode($a));
    $b = $units('firm=' . Util::id($firmB));
    check(in_array(Util::id($firmB), $b, true) && in_array($u('torre'), $b, true) && !in_array(Util::id($o['base']['firm_id']), $b, true), 'firm B sees itself and its site, not firm A');
    $boss = $units('boss=' . $id('coord2'));
    sort($boss); $want = [Util::id($o['base']['firm_id']), $u('med'), $u('agentes'), $u('juridica')]; sort($want);
    check($boss === $want, 'a boss sees the units of his team ' . json_encode($boss));
    $person = $units('person=' . $id('agTorre'));
    sort($person); $want = [Util::id($firmB), $u('torre'), $u('agentes')]; sort($want);
    check($person === $want, 'a person sees her own units ' . json_encode($person));
    $rows = $db->run("SELECT operation,subject_kind,outcome,target_user_id FROM portal_requests WHERE tenant_id=? AND key_id=? AND operation IN ('getMe','listOrganization') ORDER BY at", [$t, Util::bin($key['id'])])->fetchAll();
    check(count($rows) === 6 && !array_filter($rows, fn ($r) => $r['outcome'] !== 'delivered' || $r['target_user_id'] !== null), 'each one is logged as delivered, with who asked and no person ' . json_encode(array_column($rows, 'operation')));
    echo 'PASS portal key me and organization (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
