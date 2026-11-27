<?php
declare(strict_types=1);
use Keeper\{AccessScope,Config,Database,Features,PolicyCompiler,PortalKeys,ScreenshotStore,TenantPurge,Util,Validator};

// Pantallazos (decisiones de Koichi 2026-11-27). Plan: docs/superpowers/plans/2026-11-27-pantallazos.md
function screenshotTests(Database $db): void
{
    screenshotSchemaTests($db);
    screenshotPolicyTests($db);
    screenshotUploadTests($db);
    screenshotMeasureTests($db);
    screenshotRetentionTests($db);
    screenshotReadTests($db);
    screenshotSummaryTests($db);
}

/** Fila minima de screenshots para probar el esquema. */
function screenshotRow(Database $db, string $tenant, string $device, array $over = []): array
{
    $row = ['tenant_id' => $tenant, 'id' => Util::bin(Util::uuid()), 'device_id' => $device, 'user_id' => null, 'event_id' => Util::bin(Util::uuid()),
        'taken_at' => '2026-11-27 15:00:00', 'day' => '2026-11-27', 'monitor' => 0, 'width' => 1280, 'height' => 720, 'quality' => 60, 'grayscale' => 0,
        'interval_minutes' => 10, 'bytes' => 1000, 'sha256' => random_bytes(32), 'received_at' => '2026-11-27 15:00:05', 'expires_at' => '2026-12-07 15:00:00'] + [];
    $row = $over + $row;
    $db->run('INSERT INTO screenshots (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')', array_values($row));
    return $row;
}

function screenshotSchemaTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $device = Util::bin(Util::uuid());
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities) VALUES (?,?,?,'PC-SHOT','4.0.31','test','test',1024,'[]')", [$t, $device, $a['id']]);
    foreach (['screenshots', 'screenshot_measures'] as $table) {
        check((bool) $db->one('SELECT 1 x FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table]), "table $table exists");
    }
    $first = screenshotRow($db, $t, $device);
    $fails = function (callable $f): bool { try { $f(); return false; } catch (PDOException) { return true; } };
    check($fails(fn () => screenshotRow($db, $t, $device, ['interval_minutes' => 20])), 'only 10, 15 or 30 minutes');
    check($fails(fn () => screenshotRow($db, $t, $device, ['event_id' => $first['event_id']])), 'the same capture and monitor is stored once');
    check(!$fails(fn () => screenshotRow($db, $t, $device, ['event_id' => $first['event_id'], 'monitor' => 1])), 'the second monitor of the same capture is its own row');
    check((bool) $db->one("SELECT code FROM permissions WHERE code='pantallazos.ver'"), 'the permission to see screenshots exists');
    // La funcion no se enciende en la migracion (secondTenant enciende todas para las pruebas): la enciende Koichi por plan.
    check(!preg_match('/INSERT[^;]*tenant_features/i', (string) file_get_contents(dirname(__DIR__) . '/migrations/0080_screenshots.sql')), 'the migration turns screenshots on for nobody');
    check((bool) $db->one("SELECT i.feature_code FROM person_plan_items i JOIN person_plans p ON p.tenant_id=i.tenant_id AND p.id=i.plan_id WHERE p.name='Completo' AND i.feature_code='pantallazos'"), 'the Completo plan includes screenshots (it has every person function)');
    echo 'PASS screenshot schema (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Valores de la regla de pantallazos para las pruebas. */
function screenshotSettings(array $over = []): array
{
    return $over + ['mode' => 'measure', 'interval_minutes' => 10, 'width' => 1280, 'quality' => 60, 'grayscale' => false, 'skip_idle' => true,
        'variants' => [['width' => 1600, 'quality' => 60, 'grayscale' => false]]];
}

/** Plan de persona de la plataforma con todas las funciones de persona; sin pantallazos si $with es false. */
function screenshotPlan(Database $db, bool $with = true): string
{
    $platform = Util::bin('00000000-0000-4000-8000-000000000001'); $plan = Util::bin(Util::uuid());
    $db->run("INSERT INTO person_plans (tenant_id,id,name,badge_label) VALUES (?,?,?,'P')", [$platform, $plan, 'Con pantallazos ' . substr(Util::uuid(), 0, 8)]);
    foreach (Features::codes() as $f) { if (Features::CATALOG[$f]['level'] === 'person' && ($with || $f !== 'pantallazos')) { $db->run('INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,?)', [$platform, $plan, $f]); } }
    return $plan;
}

function screenshotPolicyTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $admin = adminFixture($db, [], [], true); $admin['tenant'] = $t;
    $plan = screenshotPlan($db); $platform = Util::bin('00000000-0000-4000-8000-000000000001');
    $mine = secondTenantMember($db, $a); $other = secondTenantMember($db, $a);
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$platform, $plan, $t, $mine['id']]);
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$platform, screenshotPlan($db, false), $t, $other['id']]);
    $body = fn (string $type, string $target, array $s) => ['name' => 'Pantallazos ' . substr(Util::uuid(), 0, 8), 'target_type' => $type, 'target_id' => Util::id($target), 'enabled' => true,
        'rules' => [], 'screenshots' => $s];
    $created = expect(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings())), 201, 'a firm screenshot rule');
    check(($created['screenshots']['mode'] ?? null) === 'measure', 'the rule answers with its screenshot settings');
    $doc = fn (array $u) => compilerDocument($db, (new PolicyCompiler($db))->recompile(Util::id($u['device']), Util::id($t)));
    check(!isset($doc($mine)->screenshots), 'an agent 4.0.30 never gets screenshots');
    $db->run("UPDATE devices SET agent_version='4.0.31' WHERE tenant_id=? AND id IN (?,?)", [$t, $mine['device'], $other['device']]);
    $got = $doc($mine)->screenshots ?? null;
    check(($got->mode ?? null) === 'measure' && $got->interval_minutes === 10 && $got->width === 1280 && count($got->variants) === 1, 'a 4.0.31 agent of the firm gets the firm settings');
    check(!isset($doc($other)->screenshots), 'without the function in her plan there is no capture');
    expect(adminRequest($admin, 'POST', '/policies', $body('user', $mine['id'], screenshotSettings(['mode' => 'send', 'interval_minutes' => 30]))), 201, 'a person rule');
    $got = $doc($mine)->screenshots ?? null;
    check(($got->mode ?? null) === 'send' && $got->interval_minutes === 30, 'the person rule beats the firm rule');
    expect(adminRequest($admin, 'POST', '/policies', $body('user', $mine['id'], screenshotSettings(['mode' => 'off']))), 201, 'a later person rule that turns it off');
    check(!isset($doc($mine)->screenshots), 'off removes the section');
    check(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings(['interval_minutes' => 20])))[0] === 422, 'only 10, 15 or 30 minutes');
    check(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings(['width' => 2400])))[0] === 422, 'width up to 1920');
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='pantallazos'", [$t]);
    $r = adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings()));
    check($r[0] === 403 && ($r[1]['detail'] ?? '') === 'feature_not_contracted:pantallazos', 'without the function contracted the rule is refused');
    check(adminRequest($admin, 'POST', '/policies', $body('firm', $a['firm_id'], screenshotSettings(['mode' => 'off'])))[0] === 201, 'turning it off never needs the function');
    echo 'PASS screenshot policy (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** JPEG de prueba del tamano pedido (GD). */
function screenshotJpeg(int $w, int $h, int $quality = 60, int $seed = 1): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, 250, 250, 250));
    for ($i = 0; $i < 40; $i++) { imagestring($img, 5, 10 + ($i * 37 + $seed * 13) % max(1, $w - 200), 10 + $i * 16 % max(1, $h - 20), 'Linea de prueba ' . $i . ' / ' . $seed, imagecolorallocate($img, 20, 20, 20)); }
    ob_start(); imagejpeg($img, null, $quality); imagedestroy($img);
    return (string) ob_get_clean();
}

/** POST firmado de un equipo con cuerpo crudo (no JSON). Firma como requestHandle: metodo, URL con consulta, tipo, hash, Bearer e idempotencia. */
function requestBinary(string $path, string $raw, array $identity, string $token, string $type = 'image/jpeg', ?string $idem = null): array
{
    $uri = Config::get('ORIGIN') . '/v1' . $path;
    $headers = ['content-type' => $type, 'content-digest' => 'sha-256=:' . base64_encode(hash('sha256', $raw, true)) . ':', 'authorization' => 'Bearer ' . $token, 'idempotency-key' => $idem ?? Util::uuid()];
    $fields = ['@method' => 'POST', '@target-uri' => $uri] + $headers;
    $now = time();
    $input = '(' . implode(' ', array_map(fn ($v) => '"' . $v . '"', array_keys($fields))) . ');created=' . $now . ';expires=' . ($now + 60) . ';nonce="' . Util::b64(random_bytes(24)) . '";keyid="' . Util::b64(thumb($identity[1])) . '";alg="ecdsa-p256-sha256"';
    $lines = [];
    foreach ($fields as $k => $v) { $lines[] = '"' . $k . '": ' . $v; }
    $lines[] = '"@signature-params": ' . $input;
    openssl_sign(implode("\n", $lines), $der, $identity[0], OPENSSL_ALGO_SHA256);
    $headers['signature-input'] = 'sig1=' . $input;
    $headers['signature'] = 'sig1=:' . base64_encode(rawSignature($der)) . ':';
    $received = new ArrayObject();
    $curl = curl_init($uri);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => $raw,
        CURLOPT_HTTPHEADER => array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($headers), $headers),
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use ($received): int { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $received[strtolower(trim($k))] = trim($v); } return strlen($line); }]);
    return requestResult($curl, $received, curl_exec($curl));
}

/** Equipo 4.0.31 enrolado de una persona con pantallazos en su plan: [tenant, key, token, device, user]. */
function screenshotDevice(Database $db): array
{
    $a = secondTenant($db); $t = $a['tenant_id'];
    $key = keypair(); $token = enroll($db, $a, $key); policy($db, $token);
    $device = Util::bin($token['device_id']);
    $db->run("UPDATE devices SET agent_version='4.0.31' WHERE tenant_id=? AND id=?", [$t, $device]);
    $user = $db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$t, $device])['user_id'];
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [Util::bin('00000000-0000-4000-8000-000000000001'), screenshotPlan($db), $t, $user]);
    return [$t, $key, $token, $device, $user, $a];
}

function screenshotUploadTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    [$t, $key, $token, $device, $user] = screenshotDevice($db);
    $query = fn (array $o = []) => '?' . http_build_query($o + ['event_id' => Util::uuid(), 'taken_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'monitor' => 0, 'width' => 1280, 'height' => 720,
        'quality' => 60, 'grayscale' => 'false', 'interval' => 10]);
    $up = fn (string $q, string $raw, string $type = 'image/jpeg') => requestBinary('/client/screenshots' . $q, $raw, $key, $token['access_token'], $type);
    $jpeg = screenshotJpeg(1280, 720); $q = $query();
    [$s, $j] = $up($q, $jpeg);
    check($s === 201 && isset($j['id'], $j['expires_at']), 'a screenshot is received ' . $s);
    $row = $db->one('SELECT * FROM screenshots WHERE tenant_id=? AND id=?', [$t, Util::bin($j['id'])]);
    check($row['user_id'] === $user && $row['sha256'] === hash('sha256', $jpeg, true) && (int) $row['bytes'] === strlen($jpeg) && (int) $row['interval_minutes'] === 10, 'its row has the person, the size and the interval');
    check(abs(strtotime($row['expires_at'] . ' UTC') - strtotime($row['taken_at'] . ' UTC') - 10 * 86400) < 2, 'it is kept as many days as the interval has minutes');
    $file = (new ScreenshotStore())->file($t, Util::bin($j['id']));
    check(is_file($file) && !str_starts_with((string) file_get_contents($file), "\xFF\xD8"), 'the file on disk is encrypted, not a JPEG');
    check((new ScreenshotStore())->get($t, Util::bin($j['id'])) === $jpeg, 'and decrypts to the same image');
    [$s, $j2] = $up($q, $jpeg);
    check($s === 200 && $j2['id'] === $j['id'], 'the same capture again is a repetition, not a new row');
    [$s, $j3] = $up($q, screenshotJpeg(1280, 720, 60, 2));
    check($s === 409, 'the same capture with another image is a conflict ' . $s);
    $png = (function () { $i = imagecreatetruecolor(1280, 720); ob_start(); imagepng($i); return (string) ob_get_clean(); })();
    check($up($query(), $png, 'image/png')[0] === 415, 'only JPEG');
    check($up($query(['width' => 1600]), $jpeg)[0] === 422, 'the declared size must match the image');
    check($up($query(['interval' => 20]), $jpeg)[0] === 422, 'only 10, 15 or 30 minutes');
    check($up($query(['taken_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]), $jpeg)[0] === 422, 'not from the future');
    check($up($query(), str_repeat('x', 614401))[0] === 413, 'at most 600 KB');
    $db->run('UPDATE users SET plan_tenant_id=NULL,plan_id=NULL WHERE tenant_id=? AND id=?', [$t, $user]);
    $db->run('UPDATE tenants SET default_plan_tenant_id=NULL,default_plan_id=NULL WHERE tenant_id=?', [$t]);
    $r = $up($query(), $jpeg);
    check($r[0] === 403 && ($r[1]['detail'] ?? '') === 'feature_not_contracted:pantallazos', 'a person without the function cannot send screenshots ' . $r[0]);
    echo 'PASS screenshot upload (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function screenshotMeasureTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    [$t, $key, $token, $device, $user] = screenshotDevice($db);
    $seq = 0;
    $sync = fn (array $measures) => request('POST', '/client/sync', ['protocol_version' => 1, 'sequence' => ++$seq, 'policy_version' => 1, 'release_id' => null, 'screenshot_measures' => $measures],
        $key, $token['access_token'], Util::uuid());
    $m = fn (array $o = []) => $o + ['event_id' => Util::uuid(), 'taken_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 120), 'monitor' => 0, 'source_width' => 1920, 'source_height' => 1080,
        'width' => 1280, 'quality' => 60, 'grayscale' => false, 'bytes' => 81234, 'encode_ms' => 35, 'interval_minutes' => 10];
    $batch = [$m(), $m(['width' => 1600, 'bytes' => 120456]), $m(['monitor' => 1, 'grayscale' => true, 'bytes' => 52000])];
    $r = expect($sync($batch), 200, 'sync with measures');
    check(array_column($r['screenshot_measure_acks'] ?? [], 'status') === ['accepted', 'accepted', 'accepted'], 'each measure is acknowledged');
    $count = fn () => (int) $db->one('SELECT COUNT(*) n FROM screenshot_measures WHERE tenant_id=? AND device_id=?', [$t, $device])['n'];
    check($count() === 3, 'three measures stored');
    $r = expect($sync($batch), 200, 'the same measures again');
    check(array_column($r['screenshot_measure_acks'], 'status') === ['duplicate', 'duplicate', 'duplicate'] && $count() === 3, 'a repeated measure is a duplicate, not a new row');
    $r = expect($sync([$m(['width' => 500]), $m()]), 200, 'a bad measure does not stop the sync');
    check(array_column(expect($sync([$m(['interval_minutes' => 20])]), 200, 'a measure with another interval')['screenshot_measure_acks'], 'status') === ['rejected'], 'measures only at 10, 15 or 30 minutes');
    check(array_column($r['screenshot_measure_acks'], 'status') === ['rejected', 'accepted'] && $count() === 4, 'only the bad measure is rejected');
    $r = expect($sync([]), 200, 'a sync without measures');
    check(!isset($r['screenshot_measure_acks']) || $r['screenshot_measure_acks'] === [], 'nothing to acknowledge without measures');
    $db->run('UPDATE users SET plan_tenant_id=NULL,plan_id=NULL WHERE tenant_id=? AND id=?', [$t, $user]);
    $db->run('UPDATE tenants SET default_plan_tenant_id=NULL,default_plan_id=NULL WHERE tenant_id=?', [$t]);
    $r = expect($sync([$m()]), 200, 'a measure of a person without the function');
    check(array_column($r['screenshot_measure_acks'], 'status') === ['accepted'] && $count() === 4, 'it is acknowledged and dropped (the agent stops resending it)');
    echo 'PASS screenshot measures (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Sube un pantallazo de 1280x720 del equipo y devuelve su id binario. */
function screenshotUpload(array $key, array $token, int $seed = 1, int $interval = 10): string
{
    $q = '?' . http_build_query(['event_id' => Util::uuid(), 'taken_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'monitor' => 0, 'width' => 1280, 'height' => 720, 'quality' => 60, 'grayscale' => 'false', 'interval' => $interval]);
    [$s, $j] = requestBinary('/client/screenshots' . $q, screenshotJpeg(1280, 720, 60, $seed), $key, $token['access_token']);
    check($s === 201, 'screenshot uploaded for the test ' . $s);
    return Util::bin($j['id']);
}

function screenshotRetentionTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    [$t, $key, $token, $device, $user] = screenshotDevice($db);
    $store = new ScreenshotStore();
    $old = screenshotUpload($key, $token, 1); $new = screenshotUpload($key, $token, 2);
    $db->run('UPDATE screenshots SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE tenant_id=? AND id=?', [$t, $old]);
    $db->run('INSERT INTO screenshot_measures (tenant_id,id,device_id,user_id,event_id,taken_at,monitor,source_width,source_height,width,quality,grayscale,bytes,encode_ms,interval_minutes) VALUES (?,?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 31 DAY,0,1920,1080,1280,60,0,1000,10,10),(?,?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 2 DAY,0,1920,1080,1280,60,0,1000,10,10)',
        [$t, Util::bin(Util::uuid()), $device, $user, Util::bin(Util::uuid()), $t, Util::bin(Util::uuid()), $device, $user, Util::bin(Util::uuid())]);
    [$code, , $err] = retentionCli(['--tenant=' . Util::id($t)]);
    check($code === 0, 'the nightly cleanup runs ' . $err);
    check(!is_file($store->file($t, $old)) && !$db->one('SELECT id FROM screenshots WHERE tenant_id=? AND id=?', [$t, $old]), 'an expired screenshot loses its file and its row');
    check(is_file($store->file($t, $new)) && (bool) $db->one('SELECT id FROM screenshots WHERE tenant_id=? AND id=?', [$t, $new]), 'a valid one stays');
    check((int) $db->one('SELECT COUNT(*) n FROM screenshot_measures WHERE tenant_id=? AND device_id=?', [$t, $device])['n'] === 1, 'measures older than 30 days are deleted');
    // Borrar la empresa borra su carpeta de pantallazos.
    $db->run('UPDATE tenants SET archived_at=UTC_TIMESTAMP(6) WHERE tenant_id=?', [$t]);
    $db->transaction(fn () => (new TenantPurge($db))->purge($t));
    check(!is_dir(dirname($store->file($t, $new), 2)), 'deleting the company deletes its screenshot folder');
    echo 'PASS screenshot retention (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function screenshotReadTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant']; $store = new ScreenshotStore();
    // Pantallazo guardado directo (las personas de accessOrg no tienen equipo enrolado): fila + archivo cifrado.
    $shot = function (string $k, string $day, string $taken) use ($db, $o, $t, $store): string {
        $device = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$k]['id']])['id'];
        $jpeg = screenshotJpeg(1280, 720, 60, crc32($k . $day));
        $row = screenshotRow($db, $t, $device, ['user_id' => $o[$k]['id'], 'day' => $day, 'taken_at' => $taken, 'bytes' => strlen($jpeg), 'sha256' => hash('sha256', $jpeg, true), 'expires_at' => '2099-01-01 00:00:00']);
        $store->put($t, $row['id'], $jpeg);
        return $row['id'];
    };
    $juan = $shot('juan', '2026-09-10', '2026-09-10 15:00:00'); $early = $shot('juan', '2026-08-30', '2026-08-30 15:00:00');
    $ag = $shot('ag808', '2026-09-10', '2026-09-10 15:10:00'); $zafra = $shot('zafra', '2026-09-10', '2026-09-10 15:05:00');
    portalKeyMoveToNewFirm($db, $o, ['zafra'], 'Firma B', '2026-09-02 12:00:00');
    $id = fn (string $k): string => Util::id($o[$k]['id']);
    // Motor (plataforma)
    $platform = adminFixture($db, [], [], true); $platform['tenant'] = $t;
    $list = expect(adminRequest($platform, 'GET', '/users/' . $id('juan') . '/screenshots?day=2026-09-10'), 200, 'platform list');
    check(count($list['data']) === 1 && $list['data'][0]['id'] === Util::id($juan) && $list['data'][0]['width'] === 1280, 'the day list has the screenshot');
    [$s, , $h, $raw] = adminRequest($platform, 'GET', '/screenshots/' . Util::id($juan) . '?day=2026-09-10');
    check($s === 200 && ($h['content-type'] ?? '') === 'image/jpeg' && $raw === $store->get($t, $juan), 'the image comes back decrypted ' . $s);
    check((bool) $db->one("SELECT id FROM audit_log WHERE tenant_id=? AND action='screenshot.viewed' AND resource_id=?", [$t, $juan]), 'opening it leaves an audit row');
    check(adminRequest($platform, 'GET', '/screenshots/' . Util::id($juan) . '?day=2026-09-11')[0] === 404, 'with another day it is not found');
    $db->run('UPDATE screenshots SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE tenant_id=? AND id=?', [$t, $early]);
    check(adminRequest($platform, 'GET', '/screenshots/' . Util::id($early) . '?day=2026-08-30')[0] === 404, 'an expired screenshot is not served even before the cleanup');
    $db->run("UPDATE screenshots SET expires_at='2099-01-01 00:00:00' WHERE tenant_id=? AND id=?", [$t, $early]);
    accessResetPreloginQuota();
    $plain = accessAccount($db, $o, 'coord2', ['usuarios.ver'], AccessScope::all());
    check(adminRequest($plain, 'GET', '/users/' . $id('juan') . '/screenshots?day=2026-09-10')[0] === 403, 'without the permission there is no list');
    // Llave del Portal
    $key = (new PortalKeys($db))->create($t, 'Pantallazos');
    $firmA = 'firm=' . Util::id($o['base']['firm_id']);
    $get = fn (string $path, string $subject): array => portalKeyRequest($key, 'GET', $path, null, $subject);
    check($get('/users/' . $id('juan') . '/screenshots?day=2026-09-10', $firmA)[0] === 200, 'the firm lists its person');
    [$s, , $h] = $get('/screenshots/' . Util::id($juan) . '?day=2026-09-10', $firmA);
    check($s === 200 && ($h['content-type'] ?? '') === 'image/jpeg', 'the firm opens its person screenshot');
    check(($get('/screenshots/' . Util::id($zafra) . '?day=2026-09-10', $firmA)[1]['detail'] ?? null) === 'subject_scope', 'not the screenshot of someone of another firm');
    check(($get('/screenshots/' . Util::id($early) . '?day=2026-08-30', $firmA)[1]['detail'] ?? null) === 'before_firm_entry', 'not from before the person joined the firm');
    $boss = 'boss=' . $id('coord2');
    check($get('/screenshots/' . Util::id($ag) . '?day=2026-09-10', $boss)[0] === 200 && ($get('/screenshots/' . Util::id($juan) . '?day=2026-09-10', $boss)[1]['detail'] ?? null) === 'subject_scope', 'the boss sees his team, not others');
    check(($get('/users/' . $id('juan') . '/screenshots?day=2026-09-10', 'person=' . $id('juan'))[1]['detail'] ?? null) === 'subject_route', 'a person never gets her screenshots');
    $logged = $db->one("SELECT subject_kind FROM portal_requests WHERE tenant_id=? AND key_id=? AND operation='getScreenshot' AND outcome='delivered' AND target_user_id=? LIMIT 1", [$t, Util::bin($key['id']), $o['juan']['id']]);
    check(($logged['subject_kind'] ?? null) === 'firm', 'the Portal request log names the person of the screenshot');
    echo 'PASS screenshot reads (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function screenshotSummaryTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    [$t, $key, $token, $device, $user, $a] = screenshotDevice($db);
    $other = secondTenantMember($db, $a);
    // Dos personas, dos dias, una variante de 1280 (4 imagenes por persona y dia, 100 KB promedio) y otra de 1600.
    $put = function (string $u, string $dev, string $day, int $width, int $bytes) use ($db, $t): void {
        $db->run('INSERT INTO screenshot_measures (tenant_id,id,device_id,user_id,event_id,taken_at,monitor,source_width,source_height,width,quality,grayscale,bytes,encode_ms,interval_minutes) VALUES (?,?,?,?,?,?,0,1920,1080,?,60,0,?,20,10)',
            [$t, Util::bin(Util::uuid()), $dev, $u, Util::bin(Util::uuid()), "$day 15:00:00", $width, $bytes]);
    };
    foreach ([[$user, $device], [$other['id'], $other['device']]] as [$u, $dev]) {
        foreach (['2026-11-25', '2026-11-26'] as $day) {
            foreach ([80000, 90000, 110000, 120000] as $b) { $put($u, $dev, $day, 1280, $b); }
            $put($u, $dev, $day, 1600, 150000);
        }
    }
    $admin = adminFixture($db, [], [], true); $admin['tenant'] = $t;
    $r = expect(adminRequest($admin, 'GET', '/engine/screenshot-measures?from=2026-11-25&to=2026-11-27'), 200, 'measure summary');
    $v = array_column($r['variants'], null, 'width');
    check($v[1280]['measures'] === 16 && $v[1280]['people'] === 2 && $v[1280]['person_days'] === 4, 'counts per variant');
    check($v[1280]['avg_bytes'] === 100000 && $v[1280]['max_bytes'] === 120000 && $v[1280]['p95_bytes'] === 120000, 'average, p95 and maximum size');
    check((float) $v[1280]['images_per_person_day'] === 4.0, 'images per person and day');
    // Dias guardados = minutos del intervalo: lo guardado por persona no depende de la frecuencia (100 KB x 4 x 10).
    check($v[1280]['stored_per_person_bytes'] === 4000000 && $v[1600]['stored_per_person_bytes'] === 1500000, 'space kept per person');
    check(adminRequest($admin, 'GET', '/engine/screenshot-measures?from=2026-11-25&to=2026-12-31')[0] === 422, 'at most 31 days');
    accessResetPreloginQuota();
    $client = adminFixture($db, adminMember($db, $a), ['pantallazos.ver']);
    check(adminRequest($client, 'GET', '/engine/screenshot-measures?from=2026-11-25&to=2026-11-27')[0] === 403, 'only the platform sees the summary');
    echo 'PASS screenshot summary (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
