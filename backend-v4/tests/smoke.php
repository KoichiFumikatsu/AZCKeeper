<?php
declare(strict_types=1);
require dirname(__DIR__) . '/config/bootstrap.php';
require __DIR__ . '/regressions.php';
require __DIR__ . '/supervisor.php';
require __DIR__ . '/engine.php';
require __DIR__ . '/engine-health.php';
require __DIR__ . '/engine-devices.php';
require __DIR__ . '/engine-handover.php';
require __DIR__ . '/firm-rules.php';
require __DIR__ . '/policy-compiler.php';
require __DIR__ . '/admin.php';
require __DIR__ . '/k3-dashboard.php';
require __DIR__ . '/panel-architecture.php';
require __DIR__ . '/k3-updates.php';
require __DIR__ . '/admin-review.php';
require __DIR__ . '/external.php';
require __DIR__ . '/external-auth.php';
require __DIR__ . '/integrations.php';
require __DIR__ . '/activity-migration.php';
require __DIR__ . '/hardening.php';
require __DIR__ . '/unlock-pin.php';
require __DIR__ . '/windows-security.php';
require __DIR__ . '/power-schedules.php';
require __DIR__ . '/relocations.php';
require __DIR__ . '/legacy-k3.php';
require __DIR__ . '/intake.php';
require __DIR__ . '/panel-accounts.php';
require __DIR__ . '/schedules.php';
require __DIR__ . '/data-sync.php';
require __DIR__ . '/data-sync-doors.php';
require __DIR__ . '/one-import.php';
require __DIR__ . '/company-groups.php';
require __DIR__ . '/role-rules.php';
require __DIR__ . '/role-cutoff.php';
require __DIR__ . '/doors.php';
require __DIR__ . '/absences.php';
require __DIR__ . '/day-split.php';
require __DIR__ . '/simulated-input.php';
require __DIR__ . '/locked-system.php';
require __DIR__ . '/app-classification.php';
require __DIR__ . '/app-usage.php';
require __DIR__ . '/app-names.php';
require __DIR__ . '/window-titles.php';
require __DIR__ . '/productivity-formulas.php';
require __DIR__ . '/holiday-split.php';
require __DIR__ . '/day-summary.php';
require __DIR__ . '/policy-exceptions.php';
require __DIR__ . '/ops.php';
require __DIR__ . '/group-structure.php';
require __DIR__ . '/features.php';
require __DIR__ . '/plans.php';
require __DIR__ . '/plan-commands.php';
require __DIR__ . '/portal.php';
require __DIR__ . '/portal-keys.php';
require __DIR__ . '/portal-score.php';
require __DIR__ . '/screenshots.php';
require __DIR__ . '/access.php';
require __DIR__ . '/batch-users.php';
require __DIR__ . '/onboarding.php';
require __DIR__ . '/retention.php';
require __DIR__ . '/cron-runs.php';
require __DIR__ . '/episode-title-limit.php';
require __DIR__ . '/deadlock-retry.php';
require __DIR__ . '/idempotent-replay-time.php';
require __DIR__ . '/tenant-provision.php';
require __DIR__ . '/notifications.php';
require __DIR__ . '/source-health.php';
require __DIR__ . '/protection.php';
require __DIR__ . '/computer-rename.php';
require __DIR__ . '/productivity-batches.php';
require __DIR__ . '/effective-rules.php';
require __DIR__ . '/auth-locks.php';
require __DIR__ . '/command-cancel.php';
require __DIR__ . '/time-change-lock.php';
require __DIR__ . '/locations.php';
require __DIR__ . '/panel-read-locks.php';
require __DIR__ . '/no-data.php';
require __DIR__ . '/page-sites.php';

use Keeper\{Config, Database, Util, Validator};

if (getenv('KEEPER_TEST_ALLOW_FIXTURES') !== '1' || !preg_match('/dbname=[a-z0-9_]+_test(?:;|$)/', Config::get('DB_DSN'))) { fwrite(STDERR, "Use a migrated *_test database and KEEPER_TEST_ALLOW_FIXTURES=1\n"); exit(1); }

$checks = 0;
function check(bool $value, string $message): void
{
    global $checks;
    if (!$value) { throw new RuntimeException('FAIL: ' . $message); }
    $checks++;
}
function keypair(): array
{
    $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => __DIR__ . '/openssl.cnf']);
    if (!$private) { throw new RuntimeException('Cannot generate P-256 key'); }
    $d = openssl_pkey_get_details($private)['ec'];
    return [$private, (object) ['kty' => 'EC', 'crv' => 'P-256', 'x' => Util::b64(str_pad($d['x'], 32, "\0", STR_PAD_LEFT)), 'y' => Util::b64(str_pad($d['y'], 32, "\0", STR_PAD_LEFT))]];
}
function thumb(object $key): string { return hash('sha256', json_encode(['crv' => 'P-256', 'kty' => 'EC', 'x' => $key->x, 'y' => $key->y], JSON_UNESCAPED_SLASHES), true); }
function rawSignature(string $der): string
{
    $pos = 2; $raw = '';
    for ($n = 0; $n < 2; $n++) {
        if (ord($der[$pos++]) !== 2) { throw new RuntimeException('Bad DER test signature'); }
        $length = ord($der[$pos++]);
        $raw .= str_pad(ltrim(substr($der, $pos, $length), "\0"), 32, "\0", STR_PAD_LEFT); $pos += $length;
    }
    return $raw;
}
// Peticion preparada sin enviar: [curl, cabeceras recibidas]. La usan request() y las pruebas de carreras (curl_multi).
function requestHandle(string $method, string $path, mixed $body = null, ?array $identity = null, ?string $token = null, ?string $idem = null, ?string $nonce = null, array $extra = [], bool $sign = true): array
{
    $uri = Config::get('ORIGIN') . '/v1' . $path;
    $raw = $body === null ? '' : Util::json($body);
    $headers = [];
    if ($body !== null) { $headers['content-type'] = 'application/json'; $headers['content-digest'] = 'sha-256=:' . base64_encode(hash('sha256', $raw, true)) . ':'; }
    if ($token !== null) { $headers['authorization'] = 'Bearer ' . $token; }
    if ($idem !== null) { $headers['idempotency-key'] = $idem; }
    if ($identity && $sign) {
        $fields = ['@method' => $method, '@target-uri' => $uri] + $headers;
        $components = implode(' ', array_map(fn ($v) => '"' . $v . '"', array_keys($fields)));
        $now = time();
        $input = '(' . $components . ');created=' . $now . ';expires=' . ($now + 60) . ';nonce="' . ($nonce ?? Util::b64(random_bytes(24))) . '";keyid="' . Util::b64(thumb($identity[1])) . '";alg="ecdsa-p256-sha256"';
        $lines = [];
        foreach ($fields as $k => $v) { $lines[] = '"' . $k . '": ' . $v; }
        $lines[] = '"@signature-params": ' . $input;
        openssl_sign(implode("\n", $lines), $der, $identity[0], OPENSSL_ALGO_SHA256);
        $headers['signature-input'] = 'sig1=' . $input;
        $headers['signature'] = 'sig1=:' . base64_encode(rawSignature($der)) . ':';
    }
    $headers = array_merge($headers, $extra);
    $received = new ArrayObject();
    $curl = curl_init($uri);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($headers), $headers), CURLOPT_HEADERFUNCTION => static function ($c, $line) use ($received): int { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $received[strtolower($k)] = trim($v); } return strlen($line); }]);
    if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, $raw); }
    return [$curl, $received];
}
/** Resultado de una peticion ya ejecutada: [status, json, cabeceras, cuerpo]. */
function requestResult(\CurlHandle $curl, ArrayObject $received, string|false|null $response): array
{
    if ($response === false || $response === null) { throw new RuntimeException('HTTP connection failed'); }
    $received = $received->getArrayCopy();
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
    $json = $response === '' || in_array($received['content-type'] ?? '', ['application/zip', 'image/jpeg'], true) ? null : json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    if ($status >= 400) { (new Validator())->named('Problem', json_decode($response)); }
    return [$status, $json, $received, $response];
}
function request(string $method, string $path, mixed $body = null, ?array $identity = null, ?string $token = null, ?string $idem = null, ?string $nonce = null, array $extra = [], bool $sign = true): array
{
    [$curl, $received] = requestHandle($method, $path, $body, $identity, $token, $idem, $nonce, $extra, $sign);
    return requestResult($curl, $received, curl_exec($curl));
}
function expect(array $r, int $status, string $label): array
{
    check($r[0] === $status, $label . ' HTTP=' . $r[0] . ' code=' . ($r[1]['code'] ?? 'none'));
    return $r[1] ?? [];
}
function enrollment(Database $db, array $user, array $key, ?string $device = null): string
{
    $ticket = Util::b64(random_bytes(32));
    $db->run('INSERT INTO enrollments (tenant_id,id,user_id,device_id,public_key_thumbprint,ticket_hash,reason,created_at,expires_at) VALUES (?,?,?,?,?,?,\'smoke fixture\',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 10 MINUTE)', [$user['tenant_id'], Util::bin(Util::uuid()), $user['id'], $device, thumb($key[1]), hash('sha256', $ticket, true)]);
    return $ticket;
}
function enroll(Database $db, array $user, array $key): array
{
    $ticket = enrollment($db, $user, $key);
    $a = expect(request('POST', '/client/auth/challenges', ['enrollment_ticket' => $ticket]), 200, 'challenge A');
    $b = expect(request('POST', '/client/auth/challenges', ['enrollment_ticket' => $ticket]), 200, 'challenge B');
    check($a['nonce'] !== $b['nonce'], 'independent random challenges');
    $body = ['enrollment_ticket' => $ticket, 'public_key' => $key[1], 'hostname' => 'smoke-device', 'agent_version' => '4.0.0'];
    expect(request('POST', '/client/login', $body), 401, 'unsigned enrollment rejected');
    return expect(request('POST', '/client/login', $body, $key, null, null, $a['nonce']), 200, 'signed enrollment uses earlier challenge');
}
function policy(Database $db, array $token): void
{
    $doc = ['tenant_id' => $token['tenant_id'], 'device_id' => $token['device_id'], 'version' => '1', 'etag' => '"1"', 'rules' => [], 'schedules' => [], 'composition' => [], 'management_hosts' => ['keeper.example.test']];
    $db->run('INSERT INTO effective_policies (tenant_id,device_id,policy_version,compiler_version,composition_hash,document,content_hash) VALUES (?,?,1,\'smoke\',?,?,?)', [Util::bin($token['tenant_id']), Util::bin($token['device_id']), hash('sha256', 'smoke', true), Util::json($doc), hash('sha256', Util::json($doc), true)]);
}
function secondTenant(Database $db): array
{
    $tenant = Util::bin(Util::uuid());
    $db->run('INSERT INTO tenants (tenant_id,name) VALUES (?,\'smoke isolated tenant\')', [$tenant]);
    $ids = [];
    foreach (['firm', 'site', 'area', 'position'] as $kind) {
        $ids[$kind] = Util::bin(Util::uuid());
        $db->run('INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,?,?)', [$tenant, $ids[$kind], $kind, 'smoke ' . $kind]);
    }
    $schedule = Util::bin(Util::uuid());
    $db->run('INSERT INTO schedules (tenant_id,id,name,timezone,start_local,end_local) VALUES (?,?,\'smoke\',\'America/Bogota\',\'08:00:00\',\'17:00:00\')', [$tenant, $schedule]);
    $user = Util::bin(Util::uuid());
    $db->run('INSERT INTO users (tenant_id,id,display_name,firm_id,site_id,area_id,position_id,schedule_id) VALUES (?,?,\'smoke member\',?,?,?,?,?)', [$tenant, $user, $ids['firm'], $ids['site'], $ids['area'], $ids['position'], $schedule]);
    $db->run('INSERT INTO user_assignments (tenant_id,id,user_id,firm_id,site_id,area_id,position_id,schedule_id,starts_at) VALUES (?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 2 DAY)', [$tenant, Util::bin(Util::uuid()), $user, $ids['firm'], $ids['site'], $ids['area'], $ids['position'], $schedule]);
    $db->run('INSERT INTO retention_settings (tenant_id) VALUES (?)', [$tenant]);
    $db->run("INSERT INTO principals (tenant_id,id,kind) VALUES (?,?,'system')", [$tenant, Util::bin(Util::uuid())]);
    // Clientes de prueba con todas las funciones (como los clientes existentes al migrar 0040).
    foreach (Keeper\Features::codes() as $code) { $db->run('INSERT INTO tenant_features (tenant_id,feature_code) VALUES (?,?)', [$tenant, $code]); }
    // Plan por defecto de los clientes de prueba: "Completo" (como los clientes existentes al migrar 0041).
    $db->run("UPDATE tenants SET default_plan_tenant_id=0x00000000000040008000000000000001, default_plan_id=(SELECT id FROM person_plans WHERE tenant_id=0x00000000000040008000000000000001 AND name='Completo') WHERE tenant_id=?", [$tenant]);
    return $db->one('SELECT * FROM users WHERE tenant_id=? AND id=?', [$tenant, $user]);
}

try {
    $contract = (new Validator())->contract;
    check(hash_file('sha256', dirname(__DIR__, 2) . '/docs/architecture/openapi-v4.yaml') === $contract['source_sha256'], 'OpenAPI extract current');
    $db = new Database();
    if (getenv('KEEPER_TEST_SUPERVISOR_ONLY')==='1') { supervisorTests($db); echo "SUPERVISOR SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_PANEL_READ_ONLY')==='1') { panelReadLockTests($db); noDataTests($db); noDataPercentTests($db); echo "PANEL READ SMOKE PASS: $checks assertions
"; exit(0); }
    if (getenv('KEEPER_TEST_ENGINE_ONLY')==='1') { screenshotTests($db); portalKeyTests($db); portalScoreTests($db); sourceHealthTests($db); portalExternalIdTests($db); firmRulesTests($db); engineHealthTests($db); engineTests($db); engineDeviceTests($db); echo "ENGINE SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_SITES_ONLY')==='1') { pageSitesTests($db); appClassificationTests($db); appUsageTests($db); windowTitlesTests($db); retentionTests($db); productivityBatchTests($db); echo "SITES SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_LOCATION_ONLY')==='1') { locationTests($db); echo "LOCATION SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_ACTIVITY_ONLY')==='1') { activityMigrationTests($db); echo "A1 SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_UNLOCK_PIN_ONLY')==='1') { unlockPinTests($db); echo "UNLOCK PIN SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_WINDOWS_SECURITY_ONLY')==='1') { windowsSecurityTests($db); echo "WINDOWS SECURITY SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_POWER_SCHEDULE_ONLY')==='1') { powerScheduleAdminTests($db); powerScheduleSyncTests($db); echo "POWER SCHEDULE SMOKE PASS: $checks assertions\n"; exit(0); }
    if (getenv('KEEPER_TEST_INTEGRATIONS_ONLY')==='1') { integrationsTests($db); echo "INTEGRATIONS SMOKE PASS: $checks assertions\n"; exit(0); }
    $user = $db->one('SELECT * FROM users WHERE tenant_id<>0x00000000000040008000000000000001 AND status=\'active\' LIMIT 1');
    check($user !== null, 'demo member seed');
    $key = keypair(); $token = enroll($db, $user, $key); policy($db, $token);
    $device = Util::bin($token['device_id']); $tenant = Util::bin($token['tenant_id']); $bearer = $token['access_token'];
    check($token['expires_in'] === 3600 && $token['token_type'] === 'Bearer', 'session TTL');
    $db->run('UPDATE device_assignments SET starts_at=UTC_TIMESTAMP(6)-INTERVAL 2 DAY WHERE tenant_id=? AND device_id=?', [$tenant, $device]);
    echo "PASS challenge and signed enrollment\n";

    $sync = ['protocol_version' => 1, 'sequence' => 1, 'policy_version' => null, 'release_id' => null];
    $idem = Util::uuid();
    $first = request('POST', '/client/sync', $sync, $key, $bearer, $idem);
    $s = expect($first, 200, 'initial sync');
    check(isset($first[2]['ratelimit-limit'], $first[2]['ratelimit-remaining'], $first[2]['ratelimit-reset'], $first[2]['x-ratelimit-scope']), 'HTTP rate-limit headers');
    check($s['policy_version'] === 1 && $s['policy']['version'] === '1', 'first policy downloaded');
    $repeat = request('POST', '/client/sync', $sync, $key, $bearer, $idem);
    expect($repeat, 200, 'idempotency replay'); check(withoutServerTime($repeat[3]) === withoutServerTime($first[3]), 'exact response replay (salvo server_time, que se refresca)');
    idempotentReplayTimeTests($sync, $key, $bearer);
    $sync['sequence'] = 2; $sync['policy_version'] = 1;
    expect(request('POST', '/client/sync', $sync, $key, $bearer, $idem), 409, 'idempotency body conflict');
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'unchanged policy sync'); check($s['policy'] === null, 'policy omitted');
    $appliedVersion = fn () => $db->one('SELECT policy_version FROM devices WHERE tenant_id=? AND id=?', [$tenant, $device])['policy_version'];
    check((int) $appliedVersion() === 1, 'applied policy version recorded on the device');
    $sync['policy_version'] = 2;
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'client ahead'); check($s['policy'] === null, 'no policy downgrade');
    check((int) $appliedVersion() === 1, 'version beyond the compiled one is not recorded');
    $inventorySync = $sync; $inventorySync['sequence'] = 3; $inventorySync['policy_version'] = 1;
    $inventorySync['inventory'] = ['os_edition' => 'Windows 11 Pro', 'os_build' => '26200.6584', 'cpu' => 'Intel(R) Core(TM) i5-10400 CPU @ 2.90GHz (12 hilos)', 'ram_bytes' => 17179869184, 'disk_bytes' => 511101108224, 'serial_number' => 'PF3ABC12', 'architecture' => 'x64', 'hostname' => 'ACT-0987'];
    expect(request('POST', '/client/sync', $inventorySync, $key, $bearer, Util::uuid()), 200, 'sync with inventory');
    $stored = $db->one('SELECT os_edition,os_build,cpu,ram_bytes,disk_bytes,JSON_UNQUOTE(JSON_EXTRACT(specs,\'$.architecture\')) arch,version FROM devices WHERE tenant_id=? AND id=?', [$tenant, $device]);
    check($stored['os_edition'] === 'Windows 11 Pro' && $stored['os_build'] === '26200.6584' && (int) $stored['ram_bytes'] === 17179869184 && (int) $stored['disk_bytes'] === 511101108224 && $stored['arch'] === 'x64', 'inventory stored on the device');
    check($db->one('SELECT JSON_UNQUOTE(JSON_EXTRACT(specs,\'$.serial_number\')) s FROM devices WHERE tenant_id=? AND id=?', [$tenant, $device])['s'] === 'PF3ABC12', 'manufacturer serial stored for asset matching');
    check($db->one('SELECT hostname FROM devices WHERE tenant_id=? AND id=?', [$tenant, $device])['hostname'] === 'ACT-0987', 'renamed hostname refreshed from inventory without login');
    $badInventory = $inventorySync; $badInventory['sequence'] = 4; $badInventory['inventory']['architecture'] = 'x86';
    expect(request('POST', '/client/sync', $badInventory, $key, $bearer, Util::uuid()), 422, 'invalid inventory rejected by contract');
    $sync['policy_version'] = 1;
    expect(request('POST', '/client/sync', $sync, $key, $bearer), 422, 'idempotency mandatory');
    expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid(), null, [], false), 401, 'bearer alone rejected');
    expect(request('POST', '/client/sync', $sync, $key, null, Util::uuid()), 401, 'signature alone rejected');
    $nonce = Util::b64(random_bytes(24));
    expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid(), $nonce), 200, 'first proof');
    expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid(), $nonce), 401, 'proof replay rejected');
    expect(request('POST', '/client/sync', $sync, keypair(), $bearer, Util::uuid()), 401, 'wrong signing key');
    expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid(), null, ['content-digest' => 'sha-256=:AAAA:']), 401, 'digest tampering');
    expect(request('POST', '/client/sync', $sync + ['tenant_id' => Util::uuid()], $key, $bearer, Util::uuid()), 422, 'tenant body rejected');
    expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid(), null, ['x-tenant-id' => Util::uuid()]), 400, 'tenant header rejected');
    $get = request('GET', '/client/policy', null, $key, $bearer);
    expect($get, 200, 'policy GET'); check($get[2]['etag'] === '"1"', 'ETag numeric policy version');
    expect(request('GET', '/client/policy', null, $key, $bearer, null, null, ['if-none-match' => '"1"']), 304, 'conditional policy');
    echo "PASS sync, ETag, idempotency, proof replay and tenant selectors\n";

    $episode = ['event_id' => Util::uuid(), 'started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 120), 'ended_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'process_name' => 'editor.exe', 'active_seconds' => 50, 'idle_seconds' => 10];
    $batch = ['episodes' => [$episode]]; $batchKey = Util::uuid();
    $one = request('POST', '/client/episodes:batch', $batch, $key, $bearer, $batchKey);
    check(expect($one, 200, 'episode accepted')['acks'][0]['status'] === 'accepted', 'episode ACK accepted');
    $two = request('POST', '/client/episodes:batch', $batch, $key, $bearer, $batchKey); expect($two, 200, 'batch replay'); check($one[3] === $two[3], 'batch exact replay');
    $ack = expect(request('POST', '/client/episodes:batch', $batch, $key, $bearer, Util::uuid()), 200, 'event dedupe')['acks'][0]; check($ack['status'] === 'duplicate', 'ledger dedupe');
    $sync['episodes'] = [$episode];
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'cross-route dedupe'); check($s['episode_acks'][0]['status'] === 'duplicate', 'sync does not duplicate'); unset($sync['episodes']);
    // 4.0.25 (ACT-0033): el 422 del sync dice que elemento, campo y regla (Problem.errors[0]) para que el agente aparte solo
    // ese elemento y envie el resto; nunca el valor. El agente de esta prueba es 4.0.0: el campo extra no le cambia nada.
    $poison = $episode; $poison['event_id'] = Util::uuid(); $poison['window_title'] = str_repeat('Z', 1025);
    $sync['episodes'] = [$episode, $poison];
    $p = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 422, 'poison episode rejects the sync');
    check(($p['code'] ?? null) === 'validation_failed' && count($p['errors'] ?? []) === 1, '422 lists one error');
    check(($p['errors'][0]['pointer'] ?? null) === '/episodes/1/window_title' && ($p['errors'][0]['code'] ?? null) === 'length', '422 error names element, field and rule');
    check(!str_contains(json_encode($p), 'ZZZZ'), '422 never echoes the rejected value');
    $sync['episodes'] = [$episode];
    expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'remaining element goes through after the agent sets the bad one aside'); unset($sync['episodes']);
    $sync['policy_version'] = '1';
    $p = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 422, 'envelope field rejected');
    check(($p['errors'][0]['pointer'] ?? null) === '/policy_version', 'envelope 422 points to the envelope field');
    $sync['policy_version'] = 1;
    $p = expect(request('POST', '/client/sync', $sync, $key, $bearer), 422, 'missing idempotency still 422');
    check(!isset($p['errors']), 'header 422 carries no body pointer');
    $conflict = $episode; $conflict['process_name'] = 'other.exe';
    $ack = expect(request('POST', '/client/episodes:batch', ['episodes' => [$conflict]], $key, $bearer, Util::uuid()), 200, 'event hash conflict')['acks'][0]; check($ack['code'] === 'event_conflict', 'same UUID different body rejected');
    expect(request('POST', '/client/episodes:batch', ['episodes' => [$episode, $episode]], $key, $bearer, Util::uuid()), 422, 'duplicate UUID envelope rejected');
    $bad = $episode; $bad['event_id'] = Util::uuid(); $bad['active_seconds'] = 61;
    $good = $episode; $good['event_id'] = Util::uuid(); $good['time_category'] = 'lunch'; $good['started_at'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($episode['started_at']) - 1);
    $acks = expect(request('POST', '/client/episodes:batch', ['episodes' => [$bad, $good]], $key, $bearer, Util::uuid()), 200, 'partial batch')['acks']; check($acks[0]['status'] === 'rejected' && $acks[1]['status'] === 'accepted', 'individual errors preserve valid events');
    // Regresion 2026-10-01: el mismo tramo con un id nuevo (agentes <= 4.0.13) se confirma sin guardarse dos veces.
    $twin = $episode; $twin['event_id'] = Util::uuid();
    check(expect(request('POST', '/client/episodes:batch', ['episodes' => [$twin]], $key, $bearer, Util::uuid()), 200, 'identical episode new id')['acks'][0]['status'] === 'duplicate', 'identical episode deduplicated');
    $count = $db->one('SELECT COUNT(*) n FROM episodes WHERE tenant_id=? AND device_id=?', [$tenant, $device]); check((int) $count['n'] === 2, 'exactly two stored episodes');
    check((int) $db->one('SELECT COUNT(*) n FROM episode_ingest_keys WHERE tenant_id=? AND device_id=?', [$tenant, $device])['n'] === 2, 'ledger agrees');
    $category = fn (string $id) => $db->one('SELECT time_category FROM episodes WHERE tenant_id=? AND device_id=? AND event_id=?', [$tenant, $device, Util::bin($id)]);
    check(($category($good['event_id'])['time_category'] ?? null) === 'lunch' && array_key_exists('time_category', $category($episode['event_id']) ?: []) && $category($episode['event_id'])['time_category'] === null, 'time_category stored when sent, NULL when absent');
    echo "PASS bounded batch, ledger dedupe, partial ACK and cross-route retries\n";

    $command = Util::uuid();
    $db->run('INSERT INTO device_command (tenant_id,id,device_id,sequence,type,reason,created_at,expires_at) VALUES (?,?,?,1,\'refresh_policy\',\'smoke\',UTC_TIMESTAMP(6)-INTERVAL 1 SECOND,UTC_TIMESTAMP(6)+INTERVAL 5 MINUTE)', [$tenant, Util::bin($command), $device]);
    check(count(expect(request('GET', '/client/commands', null, $key, $bearer), 200, 'commands GET')['data']) === 1, 'own pending command');
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'sync command delivery'); check($s['commands'][0]['id'] === $command, 'sync delivers pending');
    $result = ['event_id' => Util::uuid(), 'status' => 'succeeded', 'at' => Util::now(), 'code' => 'OK'];
    $path = '/client/commands/' . $command . '/result';
    check(expect(request('POST', $path, $result, $key, $bearer, Util::uuid()), 200, 'command result')['status'] === 'accepted', 'command accepted');
    check(expect(request('POST', $path, $result, $key, $bearer, Util::uuid()), 200, 'command result repeat')['status'] === 'duplicate', 'command duplicate');
    $contradiction = $result; $contradiction['event_id'] = Util::uuid(); $contradiction['status'] = 'failed';
    expect(request('POST', $path, $contradiction, $key, $bearer, Util::uuid()), 409, 'terminal conflict');
    expect(request('POST', '/client/commands/' . Util::uuid() . '/result', $result, $key, $bearer, Util::uuid()), 404, 'unknown command');
    $otherKey = keypair(); $other = enroll($db, $user, $otherKey);
    expect(request('POST', $path, $result, $otherKey, $other['access_token'], Util::uuid()), 404, 'same tenant other device command rejected');
    check($db->one('SELECT status FROM device_command WHERE tenant_id=? AND id=?', [$tenant, Util::bin($command)])['status'] === 'succeeded', 'command persisted');
    echo "PASS commands, ownership and terminal transitions\n";

    $log = ['event_id' => Util::uuid(), 'at' => Util::now(), 'level' => 'info', 'code' => 'SYNC_OK', 'component' => 'agent', 'fields' => (object) ['attempt' => 1]];
    $logs = expect(request('POST', '/client/logs', ['entries' => [$log]], $key, $bearer, Util::uuid()), 200, 'structured logs'); check($logs['acks'][0]['status'] === 'accepted', 'log accepted');
    $badLog = $log; $badLog['message'] = 'PIN=1234';
    expect(request('POST', '/client/logs', ['entries' => [$badLog]], $key, $bearer, Util::uuid()), 422, 'free-form secret log rejected');
    $report = ['event_id' => Util::uuid(), 'observed_at' => Util::now(), 'report_hash' => hash('sha256', '[]'), 'controls' => []];
    expect(request('POST', '/client/security/report', $report, $key, $bearer, Util::uuid()), 200, 'security report');
    check(expect(request('POST', '/client/security/report', $report, $key, $bearer, Util::uuid()), 200, 'security dedupe')['status'] === 'duplicate', 'security duplicate');
    $checkin = ['event_id' => Util::uuid(), 'occurred_at' => Util::now(), 'direction' => 'in', 'site_id' => Util::id($user['site_id'])];
    $ci = expect(request('POST', '/client/check-ins', $checkin, $key, $bearer, Util::uuid()), 201, 'check-in'); check($ci['user_id'] === Util::id($user['id']), 'member from token');
    $ci2 = expect(request('POST', '/client/check-ins', $checkin, $key, $bearer, Util::uuid()), 201, 'check-in dedupe'); check($ci2['id'] === $ci['id'], 'check-in stable ID');
    $sync['activity'] = ['snapshot_id' => Util::uuid(), 'sequence' => 1, 'day' => (new DateTimeImmutable('now', new DateTimeZone('America/Bogota')))->format('Y-m-d'), 'active_seconds' => 50, 'idle_seconds' => 10];
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'activity snapshot'); check($s['activity_ack']['status'] === 'accepted', 'snapshot ACK');
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'activity repeat'); check($s['activity_ack']['status'] === 'duplicate', 'snapshot not summed');
    $conflictSync = $sync; $conflictSync['activity']['active_seconds']++;
    $s = expect(request('POST', '/client/sync', $conflictSync, $key, $bearer, Util::uuid()), 200, 'activity conflict preserves sync envelope');
    check($s['activity_ack']['status'] === 'rejected' && $s['activity_ack']['code'] === 'event_conflict', 'snapshot conflict ACK');
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++; $sync['activity']['active_seconds']++;
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'activity advances monotonically');
    check($s['activity_ack']['status'] === 'accepted', 'existing day accepts newer snapshot');
    $stored = fn () => $db->one('SELECT simulated_seconds,remote_seconds FROM activity_snapshots WHERE tenant_id=? AND device_id=? AND day=?', [$tenant, $device, $sync['activity']['day']]);
    check($stored() === ['simulated_seconds' => null, 'remote_seconds' => null], 'snapshot without simulated/remote stores NULL (agent < 4.0.22)');
    // 4.0.22: simulado va dentro del inactivo y remoto dentro del activo; un valor mayor se recorta, no rechaza el dia.
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++; $sync['activity']['simulated_seconds'] = 7; $sync['activity']['remote_seconds'] = 3;
    check(expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'activity with simulated')['activity_ack']['status'] === 'accepted', 'snapshot with simulated/remote accepted');
    check(array_map('intval', $stored()) === ['simulated_seconds' => 7, 'remote_seconds' => 3], 'simulated/remote stored');
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++; $sync['activity']['simulated_seconds'] = 500; $sync['activity']['remote_seconds'] = 500;
    check(expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'activity with oversized simulated')['activity_ack']['status'] === 'accepted', 'oversized simulated/remote accepted');
    check(array_map('intval', $stored()) === ['simulated_seconds' => 10, 'remote_seconds' => 51], 'simulated capped to idle, remote to active');
    unset($sync['activity']['simulated_seconds'], $sync['activity']['remote_seconds']);
    // 4.0.24: bloqueado va aparte de activo e inactivo (sin el, NULL); su desglose no pasa de su total.
    $locked = fn () => $db->one('SELECT locked_seconds,work_hours_locked_seconds,lunch_locked_seconds,after_hours_locked_seconds FROM activity_snapshots WHERE tenant_id=? AND device_id=? AND day=?', [$tenant, $device, $sync['activity']['day']]);
    check(array_filter($locked(), static fn ($v) => $v !== null) === [], 'snapshot without locked stores NULL (agent < 4.0.24)');
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++;
    $sync['activity'] += ['locked_seconds' => 100, 'work_hours_locked_seconds' => 60, 'lunch_locked_seconds' => 0, 'after_hours_locked_seconds' => 40];
    check(expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'activity with locked')['activity_ack']['status'] === 'accepted', 'snapshot with locked accepted');
    check(array_map('intval', $locked()) === ['locked_seconds' => 100, 'work_hours_locked_seconds' => 60, 'lunch_locked_seconds' => 0, 'after_hours_locked_seconds' => 40], 'locked and split stored');
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++; $sync['activity']['work_hours_locked_seconds'] = 200;
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'locked split over total');
    check($s['activity_ack']['status'] === 'rejected' && $s['activity_ack']['code'] === 'breakdown_exceeds_total', 'locked split over total rejected');
    // Redondeo: activo + inactivo + bloqueado hasta 120 s sobre el dia se acepta recortando el bloqueado; mas, se rechaza.
    $sync['activity']['work_hours_locked_seconds'] = 60; $sync['activity']['locked_seconds'] = 86400;
    check(expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'locked rounding')['activity_ack']['status'] === 'accepted', 'locked rounding accepted');
    check((int) $locked()['locked_seconds'] === 86400 - 51 - 10, 'locked capped to the rest of the day');
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++; $sync['activity']['idle_seconds'] = 30000; $sync['activity']['locked_seconds'] = 60000;
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'active + idle + locked over a day');
    check($s['activity_ack']['status'] === 'rejected' && $s['activity_ack']['code'] === 'invalid_range', 'active + idle + locked over a day rejected');
    $sync['activity']['idle_seconds'] = 10;
    unset($sync['activity']['locked_seconds'], $sync['activity']['work_hours_locked_seconds'], $sync['activity']['lunch_locked_seconds'], $sync['activity']['after_hours_locked_seconds']);
    // Sesion abierta todo el dia: el redondeo puede sumar 86401; un dia imposible (mas de 24 h + margen) se rechaza.
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++; $sync['activity']['active_seconds'] = 60000; $sync['activity']['idle_seconds'] = 26401;
    check(expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'full day with rounding')['activity_ack']['status'] === 'accepted', 'full day plus rounding accepted');
    $sync['activity']['snapshot_id'] = Util::uuid(); $sync['activity']['sequence']++; $sync['activity']['idle_seconds'] = 30000;
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'impossible day');
    check($s['activity_ack']['status'] === 'rejected' && $s['activity_ack']['code'] === 'invalid_range', 'more than a day rejected');
    unset($sync['activity']);
    snapshotRace($db, $tenant, $device, $user['id']);
    expect(request('GET', '/client/releases/' . Util::uuid(), null, $key, $bearer), 404, 'unassigned release');
    echo "PASS logs, security, check-ins and monotonic activity snapshots\n";

    $foreignUser = secondTenant($db); $foreignKey = keypair(); $foreign = enroll($db, $foreignUser, $foreignKey); policy($db, $foreign);
    $foreignBearer = $foreign['access_token'];
    expect(request('POST', $path, $result, $foreignKey, $foreignBearer, Util::uuid()), 404, 'other tenant command hidden');
    $foreignPolicy = expect(request('GET', '/client/policy', null, $foreignKey, $foreignBearer), 200, 'other tenant policy');
    check($foreignPolicy['tenant_id'] === $foreign['tenant_id'] && $foreignPolicy['device_id'] === $foreign['device_id'], 'policy scoped to other tenant');
    $foreignCheckin = $checkin; $foreignCheckin['event_id'] = Util::uuid();
    expect(request('POST', '/client/check-ins', $foreignCheckin, $foreignKey, $foreignBearer, Util::uuid()), 404, 'foreign site reference rejected');
    expect(request('POST', '/client/sync', $sync, $key, $foreignBearer, Util::uuid()), 401, 'cross-tenant token key mix rejected');
    $foreignSync = expect(request('POST', '/client/sync', ['protocol_version' => 1, 'sequence' => 1, 'policy_version' => null, 'release_id' => null], $foreignKey, $foreignBearer, $idem), 200, 'idempotency key isolated by tenant');
    check($foreignSync['policy']['tenant_id'] === $foreign['tenant_id'], 'replay cannot disclose another tenant');
    echo "PASS hard boundary across two actual tenants\n";

    $cursorCommands = [];
    foreach ([2, 3] as $sequence) {
        $cid = Util::uuid(); $cursorCommands[] = $cid;
        $db->run('INSERT INTO device_command (tenant_id,id,device_id,sequence,type,reason,created_at,expires_at) VALUES (?,?,?,?,\'refresh_policy\',\'smoke\',UTC_TIMESTAMP(6)-INTERVAL 1 SECOND,UTC_TIMESTAMP(6)+INTERVAL 5 MINUTE)', [$tenant, Util::bin($cid), $device, $sequence]);
    }
    $page = expect(request('GET', '/client/commands?limit=1', null, $key, $bearer), 200, 'command page');
    check(count($page['data']) === 1 && $page['next_cursor'] !== null, 'bounded command cursor');
    $pagePath = '/client/commands?limit=1&cursor=' . rawurlencode($page['next_cursor']);
    $next = expect(request('GET', $pagePath, null, $key, $bearer), 200, 'command next page');
    check(count($next['data']) === 1 && $next['data'][0]['id'] !== $page['data'][0]['id'] && $next['next_cursor'] === null, 'stable keyset page');
    expect(request('GET', $pagePath, null, $foreignKey, $foreignBearer), 404, 'foreign cursor rejected');
    expect(request('POST', '/client/commands/' . $cursorCommands[0] . '/result', ['event_id' => Util::uuid(), 'status' => 'succeeded', 'at' => Util::now()], $key, $bearer, Util::uuid()), 200, 'optional result code supported');

    $releaseKey = keypair(); $keyFile = Config::get('RELEASE_KEYS_FILE');
    check($keyFile !== '' && str_contains(str_replace('\\', '/', $keyFile), '/backend-v4/.validation/') && !is_file($keyFile), 'isolated release trust fixture path');
    file_put_contents($keyFile, Util::json(['smoke-release' => $releaseKey[1]]));
    $manifest = ['id' => Util::uuid(), 'version' => '4.0.1', 'channel' => 'stable', 'sequence' => 1, 'min_agent_version' => '4.0.0', 'architecture' => 'x64', 'artifact_url' => 'https://example.test/keeper.msi', 'size_bytes' => 12345, 'sha256' => hash('sha256', 'fixture-artifact'), 'key_id' => 'smoke-release', 'published_at' => Util::now()];
    $jwsInput = Util::b64(Util::json(['alg' => 'ES256', 'kid' => 'smoke-release'])) . '.' . Util::b64(Util::json($manifest));
    openssl_sign($jwsInput, $der, $releaseKey[0], OPENSSL_ALGO_SHA256);
    $jws = $jwsInput . '.' . Util::b64(rawSignature($der));
    $platform = Util::bin('00000000-0000-4000-8000-000000000001');
    $db->run('INSERT INTO client_releases (tenant_id,id,version,channel,sequence,min_agent_version,architecture,artifact_url,size_bytes,sha256,key_id,manifest_jws,published_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)', [$platform, Util::bin($manifest['id']), $manifest['version'], $manifest['channel'], $manifest['sequence'], $manifest['min_agent_version'], $manifest['architecture'], $manifest['artifact_url'], $manifest['size_bytes'], hex2bin($manifest['sha256']), $manifest['key_id'], $jws, Util::sqlTime($manifest['published_at'])]);
    $db->run('INSERT INTO release_deployments (tenant_id,release_id,ring,percentage,enabled) VALUES (?, ?,\'stable\',100,TRUE)', [$tenant, Util::bin($manifest['id'])]);
    $db->run('UPDATE devices SET specs=? WHERE tenant_id=? AND id=?', ['{"architecture":"x64"}', $tenant, $device]);
    $release = expect(request('GET', '/client/releases/' . $manifest['id'], null, $key, $bearer), 200, 'signed release');
    check($release['manifest_jws'] === $jws, 'manifest preserved');
    $s = expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 200, 'release via sync'); check($s['release']['id'] === $manifest['id'], 'eligible release delivered');
    $known = $sync; $known['release_id'] = $manifest['id'];
    $s = expect(request('POST', '/client/sync', $known, $key, $bearer, Util::uuid()), 200, 'known release'); check($s['release'] === null, 'unchanged release omitted');
    expect(request('GET', '/client/releases/' . $manifest['id'], null, $foreignKey, $foreignBearer), 404, 'unassigned tenant release');
    file_put_contents($keyFile, '{}');
    expect(request('GET', '/client/releases/' . $manifest['id'], null, $key, $bearer), 503, 'untrusted manifest withheld');
    $db->run('UPDATE release_deployments SET enabled=FALSE WHERE tenant_id=? AND release_id=?', [$tenant, Util::bin($manifest['id'])]);
    echo "PASS bounded cursors and trusted release manifests\n";

    expect(request('POST', '/client/episodes:batch', ['episodes' => array_fill(0, 201, $episode)], $key, $bearer, Util::uuid()), 422, 'batch item cap');
    expect(request('POST', '/client/logs', ['entries' => [], 'padding' => str_repeat('x', 33000)], $key, $bearer, Util::uuid()), 413, 'body byte cap');
    $stringVersion = $sync; $stringVersion['policy_version'] = '1';
    expect(request('POST', '/client/sync', $stringVersion, $key, $bearer, Util::uuid()), 422, 'policy version strictly integer');
    $pendingKey = keypair(); $pendingTicket = enrollment($db, $foreignUser, $pendingKey);
    $pending = [];
    for ($n = 0; $n < 3; $n++) { $pending[] = expect(request('POST', '/client/auth/challenges', ['enrollment_ticket' => $pendingTicket]), 200, 'outstanding challenge'); }
    expect(request('POST', '/client/auth/challenges', ['enrollment_ticket' => $pendingTicket]), 429, 'outstanding challenge cap');
    $db->run('UPDATE device_challenges SET created_at=UTC_TIMESTAMP(6)-INTERVAL 61 SECOND,expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE tenant_id=? AND nonce_hash=?', [$foreignUser['tenant_id'], hash('sha256', $pending[0]['nonce'], true)]);
    $pendingBody = ['enrollment_ticket' => $pendingTicket, 'public_key' => $pendingKey[1], 'hostname' => 'pending', 'agent_version' => '4.0.0'];
    expect(request('POST', '/client/login', $pendingBody, $pendingKey, null, null, $pending[0]['nonce']), 401, 'expired server nonce');
    echo "PASS body limits, strict schemas, outstanding cap and nonce TTL\n";

    $db->run('UPDATE device_sessions SET created_at=UTC_TIMESTAMP(6)-INTERVAL 55 MINUTE,expires_at=UTC_TIMESTAMP(6)+INTERVAL 5 MINUTE WHERE tenant_id=? AND token_hash=?', [$tenant, hash('sha256', $bearer, true)]);
    $renewKey = Util::uuid(); $renew = request('POST', '/client/sync', $sync, $key, $bearer, $renewKey);
    $renewed = expect($renew, 200, 'token renewal'); check(isset($renewed['token']), 'less than ten minutes renews');
    $renew2 = request('POST', '/client/sync', $sync, $key, $bearer, $renewKey); expect($renew2, 200, 'renewal replay'); check(withoutServerTime($renew[3]) === withoutServerTime($renew2[3]), 'same renewed token replay');
    $stored = $db->one('SELECT response_ciphertext FROM idempotency_keys WHERE tenant_id=? AND idempotency_key=?', [$tenant, Util::bin($renewKey)]); check(!str_contains($stored['response_ciphertext'], $renewed['token']['access_token']), 'persisted response encrypted');
    $db->run('UPDATE device_sessions SET created_at=UTC_TIMESTAMP(6)-INTERVAL 61 MINUTE,expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE tenant_id=? AND token_hash=?', [$tenant, hash('sha256', $bearer, true)]);
    expect(request('POST', '/client/sync', $sync, $key, $bearer, Util::uuid()), 401, 'expired token');
    $bearer = $renewed['token']['access_token'];
    $challenge = expect(request('POST', '/client/auth/challenges', ['device_id' => $token['device_id']]), 200, 'registered challenge');
    $login = ['device_id' => $token['device_id'], 'public_key' => $key[1], 'agent_version' => '4.0.0', 'hostname' => 'smoke-device'];
    $evilKey = keypair(); $evilLogin = $login; $evilLogin['public_key'] = $evilKey[1];
    expect(request('POST', '/client/login', $evilLogin, $evilKey, null, null, $challenge['nonce']), 401, 'GUID plus replacement key denied');
    expect(request('POST', '/client/login', $login, $key, null, null, $challenge['nonce']), 200, 'registered-key login');
    expect(request('POST', '/client/login', $login, $key, null, null, $challenge['nonce']), 401, 'login challenge replay');
    $db->run('UPDATE tenants SET status=\'suspended\' WHERE tenant_id=?', [$tenant]);
    expect(request('GET', '/client/policy', null, $key, $bearer), 401, 'tenant deactivation immediate');
    $db->run('UPDATE tenants SET status=\'active\' WHERE tenant_id=?', [$tenant]);
    $db->run('UPDATE users SET auth_version=auth_version+1 WHERE tenant_id=? AND id=?', [$tenant, $user['id']]);
    expect(request('GET', '/client/policy', null, $key, $bearer), 401, 'membership revocation version');
    check((int) $db->one('SELECT COUNT(*) n FROM audit_log WHERE tenant_id=? AND actor_type=\'device\'', [$tenant])['n'] >= 6, 'tenant actor audit');
    echo "PASS renewal encryption, expiry, GUID attack and immediate revocation\n";

    $recoveryKey = keypair();
    $recoveryTicket = enrollment($db, $foreignUser, $recoveryKey, Util::bin($foreign['device_id']));
    $challenge = expect(request('POST', '/client/auth/challenges', ['enrollment_ticket' => $recoveryTicket]), 200, 'recovery challenge');
    $recovery = expect(request('POST', '/client/login', ['enrollment_ticket' => $recoveryTicket, 'public_key' => $recoveryKey[1], 'hostname' => 'recovered', 'agent_version' => '4.0.0'], $recoveryKey, null, null, $challenge['nonce']), 200, 'signed recovery');
    check($recovery['device_id'] === $foreign['device_id'] && $recovery['tenant_id'] === $foreign['tenant_id'], 'recovery preserves device ownership');
    expect(request('GET', '/client/policy', null, $foreignKey, $foreignBearer), 401, 'recovery revokes old bearer');
    expect(request('GET', '/client/policy', null, $recoveryKey, $recovery['access_token']), 200, 'new recovery key valid');
    $challenge = expect(request('POST', '/client/auth/challenges', ['device_id' => $foreign['device_id']]), 200, 'challenge after recovery');
    expect(request('POST', '/client/login', ['device_id' => $foreign['device_id'], 'public_key' => $foreignKey[1], 'hostname' => 'old', 'agent_version' => '4.0.0'], $foreignKey, null, null, $challenge['nonce']), 401, 'old key cannot renew');
    echo "PASS recovery and revocation of prior key\n";

    $limiter = new Keeper\RateLimiter();
    $bucket = ['device', 'smoke-' . Util::uuid(), 1, 1]; $limiter->take([$bucket]);
    try { $limiter->take([$bucket]); throw new RuntimeException('Missing 429'); }
    catch (Keeper\ApiError $e) { check($e->status === 429 && (int) $e->headers['Retry-After'] > 0, 'atomic rate gate'); }
    echo "PASS rate-limit counters\n";
    rateRecovery();
    uriReferences();
    policyCompilerTests($db);
    adminTests($db);
    k3DashboardTests($db);
    panelArchitectureTests($db);
    externalTests($db);
    externalAuthTests($db);
    integrationsTests($db);
    activityMigrationTests($db);
    hardeningTests($db);
    unlockPinTests($db);
    intakeTests($db);
    panelAccountsTests($db);
    scheduleDayHoursTests($db);
    dataSyncTests($db);
    oneImportTests($db);
    companyGroupTests($db);
    roleRulesTests($db);
    roleCutoffTests($db);
    doorEventTests($db);
    dataSyncDoorTests($db);
    absenceTests($db);
    daySplitTests($db);
    simulatedInputTests($db);
    lockedSystemTests($db);
    appClassificationTests($db);
    appUsageTests($db);
    appNamesTests($db);
    windowTitlesTests($db);
    pageSitesTests($db);
    productivityFormulaTests($db);
    holidaySplitTests($db);
    daySummaryTests($db);
    policyExceptionTests();
    opsTests($db);
    groupStructureTests($db);
    tenantArchiveTests($db);
    myAccessTests($db);
    tenantPurgeTests($db);
    orgUnitDeleteTests($db);
    siteCityTests($db);
    featureCatalogTests($db);
    featureStorageTests($db);
    featureEnforcementTests($db);
    featureAdminTests($db);
    featureMenuTests($db);
    planResolutionTests($db);
    planCompileTests($db);
    planApiTests($db);
    planJobsTests($db);
    newTenantDefaultPlanTests($db);
    captureIngestTests($db);
    captureFlagsTests($db);
    agentUpgradeRecompileTests($db);
    featureExternalAndCommandTests($db);
    planCommandTests($db);
    portalTests($db); portalExternalIdTests($db); portalKeyTests($db); portalScoreTests($db); screenshotTests($db);
    accessMigrationTests($db);
    accessScopeTests($db);
    accessEvaluationTests($db);
    accessCaseTests($db);
    accessDelegationTests($db);
    accessRoleTests($db);
    batchUsersTests($db);
    onboardingTests($db);
    retentionTests($db);
    cronRunsTests($db);
    episodeTitleLimitTests();
    deadlockRetryTests($db);
    tenantProvisionTests($db);
    notificationTests($db);
    sourceHealthTests($db);
    protectionEvaluateTests();
    protectionApiTests($db);
    effectiveRulesComposeTests();
    usbSingleSettingComposeTests();
    effectiveRulesApiTests($db);
    computerRenameTests($db);
    commandCancelTests($db);
    timeChangeLockTests($db);
    locationTests($db);
    // Al final y con el cupo de prelogin repuesto: sus 4 logins de fixture lo agotaban para panelAccountsTests.
    windowsSecurityTests($db);
    supervisorTests($db);
    engineTests($db); engineDeviceTests($db); firmRulesTests($db);
    engineHealthTests($db);
    powerScheduleAdminTests($db);
    powerScheduleSyncTests($db);
    relocationTests($db);
    legacyK3Tests($db);
    // Al final: recalcula todos los dias de la base para comparar el calculo nuevo con el anterior.
    productivityBatchTests($db);
    // Concurrencia de la autenticacion de equipos (procesos aparte y el servidor HTTP); usa el fixture del calculo.
    authLockTests($db);
    panelReadLockTests($db);
    noDataTests($db);
    noDataPercentTests($db);
    echo "SMOKE PASS: $checks assertions\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e instanceof PDOException ? 'Database fixture failure SQLSTATE=' . $e->getCode() . ' driver=' . ($e->errorInfo[1]??0) . "\n" : $e->getMessage() . "\n");
    foreach ($e->getTrace() as $frame) { fwrite(STDERR,basename($frame['file']??'').':'.($frame['line']??0)."\n"); }
    exit(1);
}
