<?php
declare(strict_types=1);
use Keeper\{AccessScope,Config,Database,PortalKeys,PortalSubject,Util,Validator};

// Llave del Portal (servidor a servidor, 2026-11-26). Plan: docs/superpowers/plans/2026-11-26-portal-llave-servidor.md
function portalKeyTests(Database $db): void
{
    portalKeyCreateTests($db);
    portalKeySignatureTests($db);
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
    $json = $response === '' ? null : json_decode($response, true, 64, JSON_THROW_ON_ERROR);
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
