<?php
declare(strict_types=1);
use Keeper\{AccessScope,Config,Database,PortalKeys,PortalSubject,Util,Validator};

// Llave del Portal (servidor a servidor, 2026-11-26). Plan: docs/superpowers/plans/2026-11-26-portal-llave-servidor.md
function portalKeyTests(Database $db): void
{
    portalKeyCreateTests($db);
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
