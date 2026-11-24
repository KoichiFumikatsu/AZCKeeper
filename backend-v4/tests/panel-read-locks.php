<?php
declare(strict_types=1);
use Keeper\{AdminAuth,ApiError,Config,Database,RateLimiter,Request,Util};

// 2026-11-24 (devkeep): GET /reports/apps tardo minutos y, como toda peticion del panel tomaba la fila del cliente
// (tenants) en exclusivo durante toda su transaccion, ningun equipo pudo sincronizar ni autenticarse (238 envios con 504) y
// las demas pantallas esperaron. Una lectura del panel no bloquea al cliente, a la cuenta ni a la sesion; una escritura si.

/** Peticion del panel armada en el proceso (lo que leen AdminAuth::identity y ::context). */
function panelLockRequest(array $admin, string $method, string $route): Request
{
    $r = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
    Closure::bind(function () use ($admin, $method, $route): void {
        $this->method = $method; $this->route = $route; $this->path = '/v1' . $route; $this->resourceId = null; $this->subResourceId = null; $this->portal = false; $this->body = null;
        $this->operation = ['operationId' => 'panelLockTest']; $this->requestId = Util::uuid();
        $this->headers = ['x-tenant-id' => Util::id($admin['tenant']), 'x-csrf-token' => $admin['csrf'], 'origin' => Config::get('ORIGIN')];
    }, $r, Request::class)();
    return $r;
}

function panelLockContext(Database $c, array $admin, string $method): array
{
    $_COOKIE['__Host-keeper_admin'] = $admin['cookie'];
    try { return (new AdminAuth($c, new RateLimiter()))->context(panelLockRequest($admin, $method, '/users')); }
    finally { unset($_COOKIE['__Host-keeper_admin']); }
}

function panelReadLockTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $u = secondTenant($db); $t = $u['tenant_id'];
    $key = keypair(); $device = enroll($db, $u, $key); policy($db, $device);
    $company = adminFixture($db, $u, ['usuarios.ver', 'equipos.ver', 'reportes.ver', 'empresas.ver']);
    $super = sharedPlatform($db); $super['tenant'] = $t;
    $session = static fn (array $a): array => $db->one('SELECT * FROM admin_sessions WHERE token_hash=?', [hash('sha256', $a['cookie'], true)]);

    // (a) El incidente: una lectura del panel abierta (informe lento) y un equipo del mismo cliente que autentica.
    foreach (['superadmin' => $super, 'company account' => $company] as $label => $admin) {
        // La primera lectura de una cuenta en un cliente crea su principal (una sola vez); aqui ya existe.
        expect(adminRequest($admin, 'GET', '/me/access'), 200, "$label: first read");
        $panel = authLockConn(5); $agent = authLockConn(1);
        $panel->pdo->beginTransaction();
        $ctx = panelLockContext($panel, $admin, 'GET');
        check($ctx['tenant_id'] === $t, "$label: panel read authenticated, transaction kept open");
        $agent->pdo->beginTransaction();
        [$c, $err, $ms] = authLockTry(fn () => authLockAuth($agent)->authenticate(authLockRequest($device['access_token']), false));
        $agent->pdo->rollBack();
        check($err === null && $c !== null && $ms < 500, "$label: a device authenticates while a panel read is open ($err, $ms ms)");
        // Otra peticion de la misma sesion (las pantallas piden varias a la vez) tampoco espera.
        $other = authLockConn(1); $other->pdo->beginTransaction();
        [$c, $err, $ms] = authLockTry(fn () => panelLockContext($other, $admin, 'GET'));
        $other->pdo->rollBack();
        check($err === null && $c !== null && $ms < 500, "$label: a second read of the same session does not wait ($err, $ms ms)");
        $panel->pdo->rollBack();
    }

    // (b) De punta a punta: con un envio del equipo abierto (tenants compartido) y la sesion tomada por otra peticion.
    $busy = authLockConn(5); $busy->pdo->beginTransaction();
    $busy->one('SELECT tenant_id FROM tenants WHERE tenant_id=? LOCK IN SHARE MODE', [$t]);
    $busy->one('SELECT id FROM admin_sessions WHERE token_hash=? FOR UPDATE', [hash('sha256', $company['cookie'], true)]);
    foreach (['/users?limit=1', '/tenants/' . Util::id($t), '/tenants/' . Util::id($t) . '/devices?limit=1', '/users/' . Util::id($u['id']), '/devices/' . $device['device_id']] as $path) {
        $t0 = microtime(true); $res = adminRequest($company, 'GET', $path); $ms = (int) round(1000 * (microtime(true) - $t0));
        check($res[0] === 200 && $ms < 3000, "GET $path answers while the tenant and session rows are held (HTTP {$res[0]}, $ms ms)");
    }
    $busy->pdo->rollBack();

    // (c) Una lectura de ficha no toma la fila que muestra.
    $hold = authLockConn(5); $hold->pdo->beginTransaction();
    $hold->one('SELECT id FROM devices WHERE tenant_id=? AND id=? FOR UPDATE', [$t, Util::bin($device['device_id'])]);
    $hold->one('SELECT id FROM users WHERE tenant_id=? AND id=? FOR UPDATE', [$t, $u['id']]);
    foreach (['/users/' . Util::id($u['id']), '/devices/' . $device['device_id']] as $path) {
        $t0 = microtime(true); $res = adminRequest($company, 'GET', $path); $ms = (int) round(1000 * (microtime(true) - $t0));
        check($res[0] === 200 && $ms < 3000, "GET $path reads while its row is held by a device send (HTTP {$res[0]}, $ms ms)");
    }
    $hold->pdo->rollBack();

    // (d) Una escritura sigue tomando al cliente en exclusivo: espera a los envios en curso y los envios la esperan.
    $write = authLockConn(5); $agent = authLockConn(1);
    $write->pdo->beginTransaction(); panelLockContext($write, $company, 'PATCH');
    $agent->pdo->beginTransaction();
    [, $err, $ms] = authLockTry(fn () => authLockAuth($agent)->authenticate(authLockRequest($device['access_token']), false));
    $agent->pdo->rollBack(); $write->pdo->rollBack();
    check($err === '1205', "a panel write still holds the tenant row ($err, $ms ms)");

    // (e) La sesion sigue viva con el uso: una lectura correcta renueva la inactividad; una fallida no.
    $age = static fn () => $db->run('UPDATE admin_sessions SET created_at=UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,expires_at=UTC_TIMESTAMP(6)+INTERVAL 6 HOUR,last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 10 MINUTE,idle_expires_at=UTC_TIMESTAMP(6)+INTERVAL 5 MINUTE WHERE token_hash=?', [hash('sha256', $company['cookie'], true)]);
    $age(); $old = $session($company);
    expect(adminRequest($company, 'GET', '/users/' . Util::uuid()), 404, 'unknown person');
    check($session($company)['idle_expires_at'] === $old['idle_expires_at'], 'a failed read does not renew the session');
    expect(adminRequest($company, 'GET', '/users?limit=1'), 200, 'read renews session');
    $new = $session($company);
    check($new['idle_expires_at'] > $old['idle_expires_at'] && $new['last_seen_at'] > $old['last_seen_at'], 'a successful read renews the idle expiry');
    // Se renueva como mucho cada 30 s (AdminAuth::TOUCH_SECONDS): una pantalla con diez lecturas escribe la sesion una vez.
    expect(adminRequest($company, 'GET', '/users?limit=1'), 200, 'second read');
    check($session($company)['last_seen_at'] === $new['last_seen_at'], 'reads seconds apart do not rewrite the session');
    $age(); expect(adminRequest($company, 'GET', '/auth/csrf'), 200, 'csrf renews too');
    check($session($company)['idle_expires_at'] > $old['idle_expires_at'], 'csrf read renews the idle expiry');

    // (f) Lo que debe seguir cerrando la puerta, sin bloqueos de por medio.
    $db->run('UPDATE admin_sessions SET last_seen_at=UTC_TIMESTAMP(6)-INTERVAL 10 MINUTE,idle_expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE token_hash=?', [hash('sha256', $company['cookie'], true)]);
    expect(adminRequest($company, 'GET', '/users?limit=1'), 401, 'idle session rejected');
    $age();
    $db->run('UPDATE admin_accounts SET auth_version=auth_version+1 WHERE tenant_id=? AND id=?', [$t, $session($company)['admin_id']]);
    expect(adminRequest($company, 'GET', '/users?limit=1'), 401, 'old account version rejected');
    $db->run('UPDATE admin_accounts SET auth_version=auth_version-1 WHERE tenant_id=? AND id=?', [$t, $session($company)['admin_id']]);
    $db->run('UPDATE admin_sessions SET revoked_at=UTC_TIMESTAMP(6) WHERE token_hash=?', [hash('sha256', $company['cookie'], true)]);
    expect(adminRequest($company, 'GET', '/users?limit=1'), 401, 'revoked session rejected');

    // (g) Sin la fila del cliente de por medio, dos primeras lecturas de una cuenta no chocan al crear su principal.
    $v = secondTenant($db); $super['tenant'] = $v['tenant_id'];
    $count = static fn () => (int) $db->one("SELECT COUNT(*) n FROM principals WHERE tenant_id=? AND kind='admin' AND admin_tenant_id=?", [$v['tenant_id'], Util::bin(AdminAuth::PLATFORM)])['n'];
    check($count() === 0, 'superadmin has no principal in a new tenant');
    $one = authLockConn(5); $two = authLockConn(5);
    $first = panelLockContext($one, $super, 'GET'); $second = panelLockContext($two, $super, 'GET');
    check($first['principal_id'] === $second['principal_id'] && $count() === 1, 'one principal per account');
    $again = (new AdminAuth($two, new RateLimiter()))->insertPrincipal(['tenant_id' => $v['tenant_id'], 'admin_tenant_id' => $first['admin_tenant_id'], 'admin_id' => $first['admin_id']]);
    check($again === $first['principal_id'] && $count() === 1, 'a lost race returns the principal the other read created');
    echo 'PASS panel read locks (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
