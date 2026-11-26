<?php
declare(strict_types=1);
use Keeper\{AccessScope,Config,Database,Features,Portal,Util,Validator};

// Encargo 4 (2026-10-13): puerta del Portal. /portal/v1/<ruta> = la misma operacion de /v1/<ruta> con token de persona.
function portalRequest(string $method, string $path, mixed $body = null, ?string $token = null, array $headers = [], string $prefix = '/portal/v1'): array
{
    $uri = Config::get('ORIGIN') . $prefix . $path;
    if ($body !== null) { $headers['content-type'] = 'application/json'; }
    if ($token !== null) { $headers['authorization'] = 'Bearer ' . $token; }
    $received = [];
    $curl = curl_init($uri);
    curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($headers), $headers),
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$received): int { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $received[strtolower($k)] = trim($v); } return strlen($line); }]);
    if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, Util::json($body)); }
    $response = curl_exec($curl);
    if ($response === false) { throw new RuntimeException('HTTP connection failed'); }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
    $json = $response === '' ? null : json_decode($response, true, 64, JSON_THROW_ON_ERROR);
    if ($status >= 400) { (new Validator())->named('Problem', json_decode($response)); }
    return [$status, $json, $received, $response];
}

/** Repone el cupo de intentos de login del Portal de un correo y de la IP local (las pruebas entran muchas veces seguidas). */
function portalResetQuota(string $email): void
{
    foreach (['portal-auth:' . hash('sha256', '127.0.0.1|' . strtolower($email)), 'portal-auth-ip:' . hash('sha256', '127.0.0.1')] as $identity) {
        $key = hash('sha256', 'bootstrap:' . $identity);
        @unlink(Config::get('RATE_DIR') . '/' . substr($key, 0, 2) . '/' . $key . '.json');
    }
}
function portalLogin(string $email, string $password): array
{
    portalResetQuota($email);
    return portalRequest('POST', '/login', ['email' => $email, 'password' => $password]);
}

/** external_id (pedido del Portal, 2026-11-25): la referencia de la fuente duena de personas o firmas; solo por /portal/v1. */
function portalExternalIdTests(Database $db): void
{
    $before = $GLOBALS['checks']; $o = accessOrg($db); $t = $o['tenant'];
    accessResetPreloginQuota();
    $all = accessAccount($db, $o, 'coord2', ['usuarios.ver', 'organizacion.ver'], AccessScope::all());
    $own = accessAccount($db, $o, 'agTorre', ['usuarios.ver', 'organizacion.ver'], AccessScope::own());
    foreach (['coord2', 'agTorre'] as $k) { $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$t, $o[$k]['id']]); }
    $tok = expect(portalLogin($all['email'], $all['password']), 200, 'external id login')['access_token'];
    $ownTok = expect(portalLogin($own['email'], $own['password']), 200, 'external id own login')['access_token'];
    $source = function (string $name) use ($db, $t): string {
        $id = Util::bin(Util::uuid()); $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext) VALUES (?,?,?,'rest','x')", [$t, $id, $name]); return $id;
    };
    $link = fn (string $type, string $entity, string $src, string $ext) => $db->run("INSERT INTO entity_links (tenant_id,entity_type,entity_id,source_id,external_id,link_method) VALUES (?,?,?,?,?,'manual')", [$t, $type, $entity, $src, $ext]);
    $own1 = fn (string $domain, string $src) => $db->run('INSERT INTO data_domain_owners (tenant_id,domain,source_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE source_id=VALUES(source_id)', [$t, $domain, $src]);
    $firm = $o['base']['firm_id'];
    $users = fn (string $token): array => array_column(expect(portalRequest('GET', '/users?limit=100', null, $token), 200, 'portal users')['data'], null, 'display_name');
    $units = fn (): array => array_column(expect(portalRequest('GET', '/organization?limit=100', null, $tok), 200, 'portal organization')['data'], null, 'id');
    $one = $source('AZC One'); $other = $source('Otra fuente');
    // Vinculada pero sin fuente duena: no se sabe de quien es el numero.
    $link('user', $o['bl1']['id'], $one, 'emp-7'); $link('user', $o['bl1']['id'], $other, 'emp-99'); $link('user', $o['bl2']['id'], $other, 'emp-7'); $link('org_unit', $firm, $one, 'firma-3'); $link('org_unit', $o['med'], $one, 'sede-1');
    $u = $users($tok); check($u['bl1']['external_id'] === null && array_key_exists('external_id', $u['zafra']) && $units()[Util::id($firm)]['external_id'] === null, 'without an owner source there is no external id');
    $own1('personas', $one); $own1('firmas', $one); $own1('sedes', $one);
    $u = $users($tok); $n = $units();
    check($u['bl1']['external_id'] === 'emp-7' && $u['bl2']['external_id'] === null && $u['zafra']['external_id'] === null, 'external id only from the source that owns people');
    check($n[Util::id($firm)]['external_id'] === 'firma-3' && !array_filter($n, fn ($x) => $x['kind'] !== 'firm' && array_key_exists('external_id', $x)), 'external id of firms only');
    $g = expect(portalRequest('GET', '/users/' . Util::id($o['bl1']['id']), null, $tok), 200, 'portal user');
    check($g['external_id'] === 'emp-7', 'external id in the person detail'); (new Validator())->named('User', json_decode(Util::json($g))); (new Validator())->named('OrgUnit', json_decode(Util::json($n[Util::id($firm)])));
    check(array_keys($users($ownTok)) === ['agTorre'], 'the scope still applies');
    // Otra fuente pasa a ser la duena de personas: cambia el numero, no se mezclan.
    $own1('personas', $other); $u = $users($tok); check($u['bl1']['external_id'] === 'emp-99' && $u['bl2']['external_id'] === 'emp-7', 'the owner decides which number');
    // Fuera del Portal no sale: panel e integraciones siguen igual.
    $panel = expect(adminRequest($all, 'GET', '/users?limit=100'), 200, 'panel users')['data']; $punits = expect(adminRequest($all, 'GET', '/organization?limit=100'), 200, 'panel organization')['data'];
    check(!array_filter([...$panel, ...$punits], fn ($x) => array_key_exists('external_id', $x)), 'the panel does not carry it');
    echo 'PASS portal external id (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function portalEffectivePlanTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $tenant = $o['tenant']; $tid = Util::id($tenant);
    $foreign = secondTenant($db); $foreignTid = Util::id($foreign['tenant_id']);
    $platform = sharedPlatform($db); $platformId = Util::bin(Keeper\AdminAuth::PLATFORM);
    accessResetPreloginQuota();
    $team = accessAccount($db, $o, 'coord2', ['reportes.ver'], new AccessScope('team'));
    $own = accessAccount($db, $o, 'agTorre', ['reportes.ver'], AccessScope::own());
    $denied = accessAccount($db, $o, 'juan', ['usuarios.ver'], AccessScope::all());
    $other = adminFixture($db, $foreign, ['reportes.ver']);
    foreach ([$o['coord2'], $o['agTorre'], $o['juan'], $foreign] as $u) {
        $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$u['tenant_id'], $u['id']]);
    }
    $tokens = [];
    foreach (['team' => $team, 'own' => $own, 'denied' => $denied, 'other' => $other, 'platform' => $platform] as $key => $account) {
        $tokens[$key] = expect(portalLogin($account['email'], $account['password']), 200, 'effective plan login ' . $key)['access_token'];
    }
    $plans = [];
    foreach (['default' => ['presencia', 'productividad'], 'own' => ['productividad', 'usb'], 'foreign' => ['usb']] as $key => $functions) {
        $id = Util::bin(Util::uuid()); $name = 'Portal effective ' . $key;
        $db->run('INSERT INTO person_plans (tenant_id,id,name) VALUES (?,?,?)', [$platformId, $id, $name]);
        foreach ($functions as $function) { $db->run('INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,?)', [$platformId, $id, $function]); }
        $plans[$key] = ['plan_id' => Util::id($id), 'name' => $name, 'functions' => $functions];
    }
    $db->run('UPDATE tenants SET default_plan_tenant_id=?,default_plan_id=? WHERE tenant_id=?', [$platformId, Util::bin($plans['default']['plan_id']), $tenant]);
    $db->run('UPDATE tenants SET default_plan_tenant_id=?,default_plan_id=? WHERE tenant_id=?', [$platformId, Util::bin($plans['foreign']['plan_id']), $foreign['tenant_id']]);
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id=?', [$platformId, Util::bin($plans['own']['plan_id']), $tenant, $o['agTorre']['id']]);
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='usb'", [$tenant]);
    $ownPlan = $plans['own']; $ownPlan['functions'] = ['productividad'];
    $path = fn (string $id) => '/users/' . Util::id($id) . '/effective-plan';
    $v = new Validator(); $op = $v->contract['paths']['/users/{id}/effective-plan']['get'];
    check($op['operationId'] === 'getUserEffectivePlan' && $op['x-permission'] === $v->contract['paths']['/users/{id}/activity']['get']['x-permission'], 'effective plan uses the activity permission');
    check($op['security'] === $v->contract['paths']['/users/{id}/activity']['get']['security'], 'effective plan uses both activity authentication channels');
    $cases = 0;
    $read = function (array $account, string $token, string $route, int $status, ?array $expected, string $label, array $headers = []) use ($v, $op, &$cases): void {
        $portal = portalRequest('GET', $route, null, $token, $headers);
        $panel = adminRequest($account, 'GET', $route, null, $headers);
        $a = expect($portal, $status, 'effective plan portal ' . $label);
        $b = expect($panel, $status, 'effective plan panel ' . $label);
        if ($status === 200) {
            $expected['function_details'] = array_map(fn (string $f) => ['code' => $f, 'name' => Features::CATALOG[$f]['name']], $expected['functions']);
            $v->check($op['responses']['200']['content']['application/json']['schema'], json_decode($portal[3]));
            check($a === $expected && $b === $expected, 'effective plan exact DTO and channel parity: ' . $label);
        } else {
            $code = $status === 404 ? 'resource_not_found' : 'permission_denied';
            check($a['code'] === $code && $b['code'] === $code && !array_key_exists('plan_id', $a) && !array_key_exists('plan_id', $b), 'effective plan denial without plan data: ' . $label);
        }
        $cases++;
    };
    foreach ([['own', $own, $o['agTorre']['id'], 200, $ownPlan], ['own', $own, $o['ag808']['id'], 404, null],
        ['team', $team, $o['coord2']['id'], 200, $plans['default']], ['team', $team, $o['ag808']['id'], 200, $plans['default']],
        ['team', $team, $o['jur808']['id'], 200, $plans['default']], ['team', $team, $o['zafra']['id'], 404, null],
        ['denied', $denied, $o['juan']['id'], 403, null]] as [$key, $account, $user, $status, $expected]) {
        $read($account, $tokens[$key], $path($user), $status, $expected, $key . ' ' . Util::id($user));
        $activity = '/users/' . Util::id($user) . '/activity?from=2026-09-10&to=2026-09-11';
        check(portalRequest('GET', $activity, null, $tokens[$key])[0] === $status && adminRequest($account, 'GET', $activity)[0] === $status, 'effective plan scope and permission match activity');
    }
    $read($platform, $tokens['platform'], $path($o['agTorre']['id']), 200, $ownPlan, 'platform tenant A', ['x-tenant-id' => $tid]);
    $read($platform, $tokens['platform'], $path($foreign['id']), 200, $plans['foreign'], 'platform tenant B', ['x-tenant-id' => $foreignTid]);
    $read($other, $tokens['other'], $path($foreign['id']), 200, $plans['foreign'], 'tenant B own person');
    $read($team, $tokens['team'], $path($foreign['id']), 404, null, 'tenant A cannot read B');
    $read($other, $tokens['other'], $path($o['agTorre']['id']), 404, null, 'tenant B cannot read A');
    $read($team, $tokens['team'], $path($foreign['id']), 404, null, 'foreign tenant header', ['x-tenant-id' => $foreignTid]);
    $read($team, $tokens['team'], $path($o['coord2']['id']) . '?tenant=' . $foreignTid, 404, null, 'foreign tenant query');
    $read($platform, $tokens['platform'], $path($foreign['id']), 404, null, 'platform wrong tenant A', ['x-tenant-id' => $tid]);
    $read($platform, $tokens['platform'], $path($o['agTorre']['id']), 404, null, 'platform wrong tenant B', ['x-tenant-id' => $foreignTid]);
    $read($team, $tokens['team'], $path(Util::bin(Util::uuid())), 404, null, 'unknown person');
    $db->run('UPDATE person_plans SET active=FALSE WHERE tenant_id=? AND id=?', [$platformId, Util::bin($plans['own']['plan_id'])]);
    $read($own, $tokens['own'], $path($o['agTorre']['id']), 200, $plans['default'], 'inactive own plan falls back');
    $db->run('UPDATE tenants SET default_plan_tenant_id=NULL,default_plan_id=NULL WHERE tenant_id=?', [$tenant]);
    $empty = ['plan_id' => null, 'name' => null, 'functions' => []];
    $read($own, $tokens['own'], $path($o['agTorre']['id']), 200, $empty, 'no effective plan for self');
    $read($team, $tokens['team'], $path($o['ag808']['id']), 200, $empty, 'no assigned or default plan');
    $read($other, $tokens['other'], $path($foreign['id']), 200, $plans['foreign'], 'tenant B unaffected');
    Keeper\PersonPlans::markRecompile($db, $tenant);
    $pending = $db->one('SELECT * FROM admin_policy_recompiles WHERE tenant_id=?', [$tenant]);
    $policies = $db->run('SELECT * FROM effective_policies WHERE tenant_id=? ORDER BY device_id,policy_version', [$tenant])->fetchAll();
    $read($platform, $tokens['platform'], $path($o['ag808']['id']), 200, $empty, 'read only with pending policies', ['x-tenant-id' => $tid]);
    check($pending === $db->one('SELECT * FROM admin_policy_recompiles WHERE tenant_id=?', [$tenant]), 'effective plan leaves pending compilation untouched');
    check($policies === $db->run('SELECT * FROM effective_policies WHERE tenant_id=? ORDER BY device_id,policy_version', [$tenant])->fetchAll(), 'effective plan leaves compiled policies untouched');
    $db->run('DELETE FROM admin_policy_recompiles WHERE tenant_id=?', [$tenant]);
    expect(portalRequest('GET', $path($o['agTorre']['id'])), 401, 'effective plan requires portal authentication');
    expect(portalRequest('GET', $path($o['agTorre']['id']), null, null, ['x-tenant-id' => $tid], '/v1'), 401, 'effective plan requires panel authentication');
    echo 'PASS portal effective plan (' . ($GLOBALS['checks'] - $before) . ' assertions; ' . $cases . " paired cases)\n";
}

// Plan efectivo de varias personas (2026-11-17): una peticion por pagina de personas en lugar de una por persona (el
// limite de la cuenta es de 120 por minuto). Cada persona sale igual que en GET /users/{id}/effective-plan.
function portalEffectivePlansTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $tenant = $o['tenant']; $tid = Util::id($tenant);
    $foreign = secondTenant($db); $foreignTid = Util::id($foreign['tenant_id']);
    $platformId = Util::bin(Keeper\AdminAuth::PLATFORM);
    accessResetPreloginQuota();
    $accounts = ['all' => accessAccount($db, $o, 'zafra', ['reportes.ver'], AccessScope::all()), 'team' => accessAccount($db, $o, 'coord2', ['reportes.ver'], new AccessScope('team')),
        'own' => accessAccount($db, $o, 'agTorre', ['reportes.ver'], AccessScope::own()), 'denied' => accessAccount($db, $o, 'juan', ['usuarios.ver'], AccessScope::all()), 'platform' => sharedPlatform($db)];
    foreach (['zafra', 'coord2', 'agTorre', 'juan'] as $key) { $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$tenant, $o[$key]['id']]); }
    $tokens = [];
    foreach ($accounts as $who => $a) { $tokens[$who] = expect(portalLogin($a['email'], $a['password']), 200, 'effective plans login ' . $who)['access_token']; }
    $v = new Validator(); $op = $v->contract['paths']['/users/effective-plans']['get']; $single = $v->contract['paths']['/users/{id}/effective-plan']['get'];
    check($op['operationId'] === 'listUserEffectivePlans' && $op['x-permission'] === $single['x-permission'] && $op['security'] === $single['security'], 'batch uses the permission and doors of the single read');

    // Plan propio (productividad+usb, el cliente no compro usb), plan por defecto propio de la prueba y una persona inactiva.
    $plan = function (string $name, array $functions) use ($db, $platformId): string {
        $id = Util::bin(Util::uuid());
        $db->run('INSERT INTO person_plans (tenant_id,id,name) VALUES (?,?,?)', [$platformId, $id, $name . ' ' . substr(Util::uuid(), 0, 8)]);
        foreach ($functions as $f) { $db->run('INSERT INTO person_plan_items (tenant_id,plan_id,feature_code) VALUES (?,?,?)', [$platformId, $id, $f]); }
        return $id;
    };
    $default = $plan('Lote por defecto', ['presencia', 'productividad']); $own = $plan('Lote propio', ['productividad', 'usb']);
    $db->run('UPDATE tenants SET default_plan_tenant_id=?,default_plan_id=? WHERE tenant_id=?', [$platformId, $default, $tenant]);
    $db->run('UPDATE users SET plan_tenant_id=?,plan_id=? WHERE tenant_id=? AND id IN (?,?)', [$platformId, $own, $tenant, $o['agTorre']['id'], $o['bl2']['id']]);
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$tenant, $o['bl1']['id']]);
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='usb'", [$tenant]);

    $batch = fn (array $ids) => '/users/effective-plans?user_ids=' . implode(',', array_map(fn ($id) => Util::id($id), $ids));
    $pairs = 0;
    // Las dos puertas con la misma cuenta; con 200 cada persona igual a su lectura individual (y en el orden pedido).
    $both = function (string $who, string $path, int $status, string $label, array $headers = []) use ($accounts, $tokens, $v, $op, &$pairs): array {
        $portal = portalRequest('GET', $path, null, $tokens[$who], $headers); $panel = adminRequest($accounts[$who], 'GET', $path, null, $headers);
        $a = expect($portal, $status, 'portal ' . $label); $b = expect($panel, $status, 'panel ' . $label);
        if ($status === 200) { $v->check($op['responses']['200']['content']['application/json']['schema'], json_decode($portal[3])); }
        check($status === 200 ? $a === $b : [$a['code'], $a['detail'] ?? null] === [$b['code'], $b['detail'] ?? null] && !isset($a['data']) && !isset($b['data']), 'batch answers like the panel: ' . $label);
        $pairs++;
        return $a;
    };
    $singles = function (string $who, array $ids, array $data, string $label, array $headers = []) use ($tokens): void {
        $want = [];
        foreach ($ids as $id) { $want[Util::id($id)] ??= ['user_id' => Util::id($id)] + expect(portalRequest('GET', '/users/' . Util::id($id) . '/effective-plan', null, $tokens[$who], $headers), 200, 'single read ' . $label); }
        check($data === array_values($want), 'batch = one single read per person, in the order asked: ' . $label);
    };
    $people = array_map(fn ($key) => $o[$key]['id'], ['jur808', 'base', 'zafra', 'bl1', 'bl2', 'juan', 'ag808', 'agTorre', 'coord2']);
    $asked = [...$people, $o['zafra']['id']]; // un id repetido cuenta una vez
    $all = $both('all', $batch($asked), 200, 'whole company')['data'];
    $singles('all', $asked, $all, 'whole company');
    $byId = array_column($all, null, 'user_id');
    check($byId[Util::id($o['agTorre']['id'])]['functions'] === ['productividad'] && $byId[Util::id($o['zafra']['id'])]['functions'] === ['presencia', 'productividad'], 'own plan and client default, limited to what the client bought');
    check($byId[Util::id($o['bl1']['id'])]['plan_id'] === Util::id($default) && $byId[Util::id($o['bl1']['id'])]['functions'] === [], 'inactive person keeps the plan without functions');
    check(count($all) === 9 && array_column($all, 'user_id') === array_map(fn ($id) => Util::id($id), $people), 'one entry per person, in the order asked');

    // Alcance: el equipo de coord2 (coord2, ag808, jur808); propio. Alguien de fuera en la lista: 404 para toda la peticion.
    $team = [$o['ag808']['id'], $o['coord2']['id'], $o['jur808']['id']];
    $singles('team', $team, $both('team', $batch($team), 200, 'team')['data'], 'team');
    $both('team', $batch([...$team, $o['zafra']['id']]), 404, 'team plus someone outside');
    $singles('own', [$o['agTorre']['id']], $both('own', $batch([$o['agTorre']['id']]), 200, 'self')['data'], 'self');
    $both('own', $batch([$o['agTorre']['id'], $o['ag808']['id']]), 404, 'self plus someone else');
    check($both('denied', $batch([$o['juan']['id']]), 403, 'role without reportes.ver')['code'] === 'permission_denied', 'batch needs the permission of the single read');

    // Otra empresa: su persona en la lista, X-Tenant-ID o ?tenant= ajenos, o una persona inexistente: 404.
    $both('all', $batch([$o['zafra']['id'], $foreign['id']]), 404, 'person of another tenant');
    $both('all', $batch([$o['zafra']['id']]), 404, 'foreign tenant header', ['x-tenant-id' => $foreignTid]);
    $both('all', $batch([$o['zafra']['id']]) . '&tenant=' . $foreignTid, 404, 'foreign tenant query');
    $both('all', $batch([$o['zafra']['id'], Util::bin(Util::uuid())]), 404, 'unknown person');
    $both('platform', $batch([$o['zafra']['id'], $foreign['id']]), 404, 'platform: person of the other tenant', ['x-tenant-id' => $tid]);
    $singles('platform', [$foreign['id']], $both('platform', $batch([$foreign['id']]), 200, 'platform in tenant B', ['x-tenant-id' => $foreignTid])['data'], 'platform in tenant B', ['x-tenant-id' => $foreignTid]);
    $singles('platform', $team, $both('platform', $batch($team), 200, 'platform in tenant A', ['x-tenant-id' => $tid])['data'], 'platform in tenant A', ['x-tenant-id' => $tid]);
    foreach (['', 'no-es-uuid', Util::uuid() . ',', Util::uuid() . ',,' . Util::uuid()] as $bad) {
        check($both('all', '/users/effective-plans?user_ids=' . rawurlencode($bad), 422, 'malformed user_ids')['code'] === 'validation_failed', 'user_ids must be uuids separated by commas');
    }
    check($both('all', '/users/effective-plans', 422, 'without user_ids')['code'] === 'validation_failed', 'user_ids is required');

    // Una peticion para 100 personas (una pagina completa del listado): igual a 100 lecturas individuales.
    $hundred = [];
    for ($n = 0; $n < 100; $n++) {
        $id = Util::bin(Util::uuid()); $hundred[] = $id; $b = $o['base'];
        $db->run('INSERT INTO users (tenant_id,id,display_name,firm_id,site_id,area_id,position_id,schedule_id,status,plan_tenant_id,plan_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$tenant, $id, 'Lote ' . $n, $b['firm_id'], $b['site_id'], $b['area_id'], $b['position_id'], $b['schedule_id'], $n % 10 === 9 ? 'inactive' : 'active', $n % 3 === 0 ? $platformId : null, $n % 3 === 0 ? $own : null]);
    }
    $portalHundred = portalRequest('GET', $batch($hundred), null, $tokens['all']);
    $page = expect($portalHundred, 200, 'one request for 100 people')['data'];
    check(count($page) === 100 && $page === expect(adminRequest($accounts['all'], 'GET', $batch($hundred)), 200, 'panel 100 people')['data'], '100 people in one request, the same in both doors');
    $singles('all', $hundred, $page, '100 people');

    // Solo lectura: no ejecuta recompilaciones pendientes. Sin token, 401.
    Keeper\PersonPlans::markRecompile($db, $tenant);
    $pending = $db->one('SELECT * FROM admin_policy_recompiles WHERE tenant_id=?', [$tenant]);
    $both('all', $batch($team), 200, 'read with pending policies');
    check($pending === $db->one('SELECT * FROM admin_policy_recompiles WHERE tenant_id=?', [$tenant]), 'batch leaves pending compilation untouched');
    $db->run('DELETE FROM admin_policy_recompiles WHERE tenant_id=?', [$tenant]);
    expect(portalRequest('GET', $batch($team)), 401, 'batch requires portal authentication');
    // Funcion no contratada (productividad cubre reportes.ver): la misma negativa que la lectura individual.
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='productividad'", [$tenant]);
    check(($both('all', $batch($team), 403, 'feature off')['detail'] ?? null) === 'feature_not_contracted:productividad'
        && (portalRequest('GET', '/users/' . Util::id($o['zafra']['id']) . '/effective-plan', null, $tokens['all'])[1]['detail'] ?? null) === 'feature_not_contracted:productividad', 'feature gate equal to the single read');
    echo 'PASS portal effective plans batch (' . ($GLOBALS['checks'] - $before) . ' assertions; ' . $pairs . " paired requests)\n";
}

// Administracion de planes desde el Portal (decision del dueno 2026-11-17): el equipo interno de la plataforma decide que
// ve cada cliente segun el plan que pago. Lecturas con el permiso del panel; escrituras por el Portal solo superadmin.
function portalPlanAdminTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $tenant = $o['tenant']; $tid = Util::id($tenant);
    $foreign = secondTenant($db); $foreignTid = Util::id($foreign['tenant_id']);
    $platformId = Util::bin(Keeper\AdminAuth::PLATFORM);
    accessResetPreloginQuota();
    // Cliente con lo que su rol puede tener de planes (planes.asignar): empresas.gestionar es solo de plataforma y el
    // trigger role_permissions_platform_insert no deja ponerlo en un rol de cliente.
    $accounts = ['platform' => sharedPlatform($db), 'client' => accessAccount($db, $o, 'zafra', ['planes.asignar', 'usuarios.ver', 'reportes.ver', 'empresas.ver'], AccessScope::all()),
        'plain' => accessAccount($db, $o, 'juan', ['usuarios.ver'], AccessScope::all())];
    foreach (['zafra', 'juan'] as $key) { $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$tenant, $o[$key]['id']]); }
    $tokens = [];
    foreach ($accounts as $who => $a) { $tokens[$who] = expect(portalLogin($a['email'], $a['password']), 200, 'plan admin login ' . $who)['access_token']; }
    $in = ['x-tenant-id' => $tid];
    $pairs = 0;
    // Lecturas por las dos puertas con la misma cuenta: mismo estado; con 200 la misma respuesta.
    $both = function (string $who, string $path, int $status, string $label, array $headers = []) use ($accounts, $tokens, &$pairs): array {
        $portal = expect(portalRequest('GET', $path, null, $tokens[$who], $headers), $status, 'portal ' . $label);
        $panel = expect(adminRequest($accounts[$who], 'GET', $path, null, $headers), $status, 'panel ' . $label);
        check($status === 200 ? $portal === $panel : [$portal['code'], $portal['detail'] ?? null] === [$panel['code'], $panel['detail'] ?? null], 'portal answers like the panel: ' . $label);
        $pairs++;
        return $portal;
    };
    // Ninguna respuesta lleva secretos (contrasenas, tokens, hashes, claves).
    $keys = function (mixed $v) use (&$keys): array { $out = []; foreach (is_array($v) ? $v : [] as $k => $x) { if (is_string($k)) { $out[] = $k; } array_push($out, ...$keys($x)); } return $out; };
    $clean = fn (array $body, string $label) => check(preg_grep('/pass|secret|token|hash|csrf|cookie|key/i', $keys($body)) === [], 'no secrets in ' . $label);
    $reads = ['features' => '/features', 'plans' => '/person-plans', 'available' => '/person-plans/available', 'client features' => '/tenants/' . $tid . '/features', 'plan usage' => '/tenants/' . $tid . '/plan-usage'];

    // Superadmin: las cinco lecturas, iguales a las del panel.
    $seen = [];
    foreach ($reads as $name => $path) { $seen[$name] = $both('platform', $path, 200, 'platform ' . $name, $in); $clean($seen[$name], 'read ' . $name); }
    $personCodes = array_values(array_filter(Features::codes(), fn ($c) => Features::CATALOG[$c]['level'] === 'person')); sort($personCodes);
    $full = array_values(array_filter($seen['plans']['data'], fn ($p) => $p['name'] === Keeper\PersonPlans::FULL_PLAN))[0];
    check(array_column($seen['features']['data'], 'code') === Features::codes(), 'portal lists the function catalog');
    // Plan por defecto (decision del dueno: «plan completo y luego se va acotando»): Completo, con todo lo de persona.
    check($full['features'] === $personCodes && $full['active'] && $seen['client features']['default_plan_id'] === $full['id'], 'the client default is Completo, with every person-level function');
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='borrado'", [$tenant]);
    $noOwn = expect(portalRequest('GET', '/users/effective-plans?user_ids=' . Util::id($o['bl1']['id']), null, $tokens['platform'], $in), 200, 'person without own plan')['data'][0];
    check($noOwn['plan_id'] === $full['id'] && $noOwn['functions'] === array_values(array_diff($personCodes, ['borrado'])), 'a person without own plan gets every person-level function the client contracted');

    // Superadmin escribe por el Portal; cada escritura queda auditada como en el panel (canal portal) y sin secretos.
    $audit = fn (string $t, string $action, string $resource) => $db->one('SELECT action,resource_type,changed_fields,outcome,actor_id,channel FROM audit_log WHERE tenant_id=? AND action=? AND resource_id=? ORDER BY at DESC,id DESC LIMIT 1', [$t, $action, $resource]);
    $sameAudit = function (?array $portal, ?array $panel, string $label): void {
        $strip = fn (?array $r) => array_diff_key((array) $r, ['channel' => 1]);
        check($portal !== null && $panel !== null && $portal['channel'] === 'portal' && $panel['channel'] === null && $portal['outcome'] === 'allowed' && $strip($portal) === $strip($panel), 'portal write audited like the panel: ' . $label);
    };
    $name = 'Portal plan ' . substr(Util::uuid(), 0, 8);
    $created = expect(portalRequest('POST', '/person-plans', ['name' => $name, 'badge_label' => 'Portal', 'features' => ['productividad', 'usb'], 'active' => true], $tokens['platform']), 201, 'platform creates a plan through the portal');
    $other = expect(adminRequest($accounts['platform'], 'POST', '/person-plans', ['name' => $name . ' panel', 'badge_label' => 'Panel', 'features' => ['productividad'], 'active' => true]), 201, 'platform creates a plan in the panel');
    check($created['features'] === ['productividad', 'usb'] && $created['people'] === 0 && $created['version'] === 1, 'plan created through the portal');
    check(in_array($created['id'], array_column(expect(adminRequest($accounts['platform'], 'GET', '/person-plans'), 200, 'panel plans')['data'], 'id'), true), 'the panel sees the plan created in the portal');
    $sameAudit($audit($platformId, 'createPersonPlan', Util::bin($created['id'])), $audit($platformId, 'createPersonPlan', Util::bin($other['id'])), 'createPersonPlan');
    $body = ['name' => $name, 'badge_label' => 'Portal', 'features' => ['presencia', 'productividad', 'usb'], 'active' => true];
    expect(portalRequest('PATCH', '/person-plans/' . $created['id'], $body, $tokens['platform']), 428, 'editing a plan needs If-Match in the portal too');
    $edited = expect(portalRequest('PATCH', '/person-plans/' . $created['id'], $body, $tokens['platform'], ['if-match' => '"1"']), 200, 'platform edits a plan through the portal');
    check($edited['features'] === ['presencia', 'productividad', 'usb'] && $edited['version'] === 2, 'plan edited through the portal');
    $portalPatch = $audit($platformId, 'patchPersonPlan', Util::bin($created['id']));
    expect(portalRequest('PATCH', '/person-plans/' . $created['id'], $body, $tokens['platform'], ['if-match' => '"1"']), 412, 'stale If-Match in the portal');
    $edited = expect(adminRequest($accounts['platform'], 'PATCH', '/person-plans/' . $created['id'], $body, ['if-match' => '"2"']), 200, 'platform edits the plan in the panel');
    $sameAudit($portalPatch, $audit($platformId, 'patchPersonPlan', Util::bin($created['id'])), 'patchPersonPlan');
    $narrow = array_values(array_diff($seen['client features']['features'], ['usb']));
    $features = ['package_id' => $seen['client features']['package_id'], 'features' => $narrow, 'default_plan_id' => $created['id']];
    $put = expect(portalRequest('PUT', '/tenants/' . $tid . '/features', $features, $tokens['platform']), 200, 'platform changes the client functions through the portal');
    check($put['features'] === $narrow && $put['default_plan_id'] === $created['id'], 'client functions and default plan changed through the portal');
    $portalPut = $audit($tenant, 'putTenantFeatures', $tenant);
    expect(adminRequest($accounts['platform'], 'PUT', '/tenants/' . $tid . '/features', $features, $in), 200, 'platform changes the client functions in the panel');
    $sameAudit($portalPut, $audit($tenant, 'putTenantFeatures', $tenant), 'putTenantFeatures');
    $person = expect(portalRequest('GET', '/users/' . Util::id($o['ag808']['id']), null, $tokens['platform'], $in), 200, 'person through the portal');
    $assigned = expect(portalRequest('PUT', '/users/' . $person['id'] . '/plan', ['plan_id' => $full['id']], $tokens['platform'], $in + ['if-match' => '"' . $person['version'] . '"']), 200, 'platform assigns a person plan through the portal');
    check($assigned['plan_id'] === $full['id'], 'person plan assigned through the portal');
    $portalAssign = $audit($tenant, 'setUserPlan', $o['ag808']['id']);
    $assigned = expect(adminRequest($accounts['platform'], 'PUT', '/users/' . $person['id'] . '/plan', ['plan_id' => $full['id']], $in + ['if-match' => '"' . $assigned['version'] . '"']), 200, 'platform assigns the person plan in the panel');
    $sameAudit($portalAssign, $audit($tenant, 'setUserPlan', $o['ag808']['id']), 'setUserPlan');
    foreach (['created plan' => $created, 'edited plan' => $edited, 'client functions' => $put, 'assigned plan' => $assigned] as $label => $response) { $clean($response, $label); }
    $usage = $both('platform', $reads['plan usage'], 200, 'usage after the changes', $in);
    check($usage['default_plan_id'] === $created['id'] && in_array($full['id'], array_column($usage['data'], 'plan_id'), true), 'usage follows the new default and the assigned plan');
    $after = array_column(expect(portalRequest('GET', '/users/effective-plans?user_ids=' . $person['id'] . ',' . Util::id($o['bl1']['id']), null, $tokens['platform'], $in), 200, 'effective plans after the changes')['data'], 'functions', 'user_id');
    check($after[$person['id']] === array_values(array_diff($personCodes, ['usb'])) && $after[Util::id($o['bl1']['id'])] === ['presencia', 'productividad'], 'effective plans follow the plans changed through the portal');

    // Cuenta del cliente con planes.asignar: toda escritura de planes por el Portal es 403 portal_self_only (tambien su
    // propio plan) y no cambia nada; en el panel sigue como antes (asigna planes; catalogo y funciones, solo plataforma).
    $zafra = expect(adminRequest($accounts['client'], 'GET', '/users/' . Util::id($o['zafra']['id'])), 200, 'client own person');
    $writes = ['create plan' => ['POST', '/person-plans', ['name' => 'Cliente ' . substr(Util::uuid(), 0, 8), 'badge_label' => 'X', 'features' => ['productividad'], 'active' => true], []],
        'edit plan' => ['PATCH', '/person-plans/' . $created['id'], $body, ['if-match' => '"' . $edited['version'] . '"']],
        'client functions' => ['PUT', '/tenants/' . $tid . '/features', ['package_id' => null, 'features' => Features::codes(), 'default_plan_id' => $full['id']], []],
        'person plan' => ['PUT', '/users/' . $person['id'] . '/plan', ['plan_id' => null], ['if-match' => '"' . $assigned['version'] . '"']],
        'own plan' => ['PUT', '/users/' . $zafra['id'] . '/plan', ['plan_id' => $full['id']], ['if-match' => '"' . $zafra['version'] . '"']]];
    $state = fn () => [$db->run('SELECT * FROM person_plans WHERE tenant_id=? ORDER BY id', [$platformId])->fetchAll(), $db->run('SELECT * FROM person_plan_items WHERE tenant_id=? ORDER BY plan_id,feature_code', [$platformId])->fetchAll(),
        $db->run('SELECT * FROM tenant_features WHERE tenant_id=? ORDER BY feature_code', [$tenant])->fetchAll(), $db->run('SELECT id,plan_id,version FROM users WHERE tenant_id=? ORDER BY id', [$tenant])->fetchAll(),
        $db->one('SELECT default_plan_id,feature_package_id,version FROM tenants WHERE tenant_id=?', [$tenant]), $db->one('SELECT COUNT(*) n FROM audit_log')['n']];
    $snapshot = $state();
    foreach ($writes as $label => [$method, $path, $payload, $headers]) {
        $r = portalRequest($method, $path, $payload, $tokens['client'], $headers);
        check($r[0] === 403 && $r[1]['code'] === 'permission_denied' && ($r[1]['detail'] ?? null) === 'portal_self_only', 'client account cannot write plans through the portal: ' . $label);
    }
    check($state() === $snapshot, 'denied portal writes change nothing');
    foreach (['create plan', 'edit plan', 'client functions'] as $label) {
        [$method, $path, $payload, $headers] = $writes[$label];
        $r = adminRequest($accounts['client'], $method, $path, $payload, $headers);
        check($r[0] === 403 && $r[1]['code'] === 'permission_denied' && !isset($r[1]['detail']), 'panel keeps platform-only plan writes: ' . $label);
    }
    check(expect(adminRequest($accounts['client'], 'PUT', $writes['person plan'][1], ['plan_id' => null], $writes['person plan'][3]), 200, 'client assigns a plan in the panel')['plan_id'] === null, 'the panel still lets planes.asignar assign plans');
    // Sus lecturas: las mismas del panel (la lista de planes asignables con planes.asignar; lo demas es de plataforma).
    foreach (['features', 'plans', 'client features', 'plan usage'] as $name) {
        check($both('client', $reads[$name], 403, 'client ' . $name)['code'] === 'permission_denied', 'client reads follow the panel: ' . $name);
    }
    $available = $both('client', $reads['available'], 200, 'client available plans');
    check(in_array($created['id'], array_column($available['data'], 'id'), true) && $available['default_plan_id'] === $created['id'], 'client reads the assignable plans');
    $both('plain', $reads['available'], 403, 'available plans without planes.asignar');

    // Otra empresa: 404 en la ruta o en X-Tenant-ID (antes que la negativa de escritura); la persona de otra empresa, 404.
    foreach (['features' => '/tenants/' . $foreignTid . '/features', 'usage' => '/tenants/' . $foreignTid . '/plan-usage'] as $name => $path) { $both('client', $path, 404, 'client: ' . $name . ' of another tenant'); }
    $both('client', $reads['available'], 404, 'client: foreign tenant header', ['x-tenant-id' => $foreignTid]);
    expect(portalRequest('PUT', '/tenants/' . $foreignTid . '/features', $writes['client functions'][2], $tokens['client']), 404, 'client: change another tenant');
    expect(portalRequest('PUT', $writes['own plan'][1], ['plan_id' => null], $tokens['client'], ['x-tenant-id' => $foreignTid, 'if-match' => '"1"']), 404, 'client: person plan with a foreign header');
    expect(portalRequest('PUT', '/users/' . Util::id($foreign['id']) . '/plan', ['plan_id' => null], $tokens['platform'], $in + ['if-match' => '"1"']), 404, 'platform: person of another tenant');
    expect(portalRequest('GET', $reads['client features'], null, $tokens['platform'], ['x-tenant-id' => $foreignTid]), 404, 'platform: route and header must agree');
    expect(portalRequest('PUT', '/tenants/' . Util::uuid() . '/features', $features, $tokens['platform']), 404, 'platform: unknown tenant');
    $both('platform', '/tenants/' . $foreignTid . '/features', 200, 'platform reads tenant B', ['x-tenant-id' => $foreignTid]);

    // Solo lo pedido: los paquetes de funciones siguen cerrados en el Portal.
    foreach ([['GET', '/feature-packages'], ['POST', '/feature-packages'], ['PATCH', '/feature-packages/' . Util::uuid()]] as [$method, $path]) {
        check(portalRequest($method, $path, null, $tokens['platform'])[0] === 404, "portal keeps $method $path closed");
    }
    // CORS: la consulta previa del navegador admite PUT y PATCH con If-Match (las escrituras exigen If-Match).
    $origin = 'https://planes-' . substr(Util::uuid(), 0, 8) . '.example.test';
    $db->run('INSERT INTO portal_origins (tenant_id,id,origin) VALUES (?,?,?)', [$platformId, Util::bin(Util::uuid()), $origin]);
    foreach (['PATCH' => '/person-plans/' . $created['id'], 'PUT' => '/users/' . $person['id'] . '/plan'] as $method => $path) {
        $pre = portalRequest('OPTIONS', $path, null, null, ['origin' => $origin, 'access-control-request-method' => $method, 'access-control-request-headers' => 'authorization, content-type, if-match']);
        $list = fn (string $h) => array_map('trim', explode(',', $pre[2][$h] ?? ''));
        check($pre[0] === 204 && ($pre[2]['access-control-allow-origin'] ?? '') === $origin && in_array($method, $list('access-control-allow-methods'), true) && in_array('If-Match', $list('access-control-allow-headers'), true), "preflight allows $method with If-Match");
    }
    $db->run('DELETE FROM portal_origins WHERE origin=?', [$origin]);
    expect(portalRequest('GET', '/person-plans'), 401, 'plan administration needs a portal token');
    echo 'PASS portal plan administration (' . ($GLOBALS['checks'] - $before) . ' assertions; ' . $pairs . " paired reads)\n";
}

// Datos procesados (2026-11-14): puertas, cumplimiento, cobertura, controles de un equipo y clasificacion de apps salen
// tambien por /portal/v1, con el mismo permiso, funcion y alcance del panel y sin reglas propias del Portal.
function portalProcessedDataTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant'];
    $foreign = secondTenant($db); $foreignTid = Util::id($foreign['tenant_id']);
    accessResetPreloginQuota();
    $perms = ['organizacion.ver', 'cumplimiento.ver', 'cobertura.ver', 'equipos.ver', 'reportes.ver'];
    $accounts = ['all' => accessAccount($db, $o, 'zafra', $perms, AccessScope::all()), 'team' => accessAccount($db, $o, 'coord2', $perms, new AccessScope('team')),
        'denied' => accessAccount($db, $o, 'juan', ['usuarios.ver'], AccessScope::all())];
    $tokens = [];
    foreach (['all' => 'zafra', 'team' => 'coord2', 'denied' => 'juan'] as $who => $person) {
        $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$t, $o[$person]['id']]);
        $tokens[$who] = expect(portalLogin($accounts[$who]['email'], $accounts[$who]['password']), 200, 'processed data login ' . $who)['access_token'];
    }

    // Cada dato para una persona del equipo de coord2 (ag808) y para una de fuera (zafra).
    $device = fn (string $key) => $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$key]['id']])['id'];
    $door = Util::bin(Util::uuid());
    $db->run("INSERT INTO doors (tenant_id,id,site_id,name,source_ref) VALUES (?,?,?,'Puerta Portal','portal-door')", [$t, $door, $o['med']]);
    $passAt = gmdate('Y-m-d H:i:s', time() - 3600);
    $passDay = (new DateTimeImmutable($passAt . ' UTC'))->setTimezone(new DateTimeZone($db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$t])['timezone']))->format('Y-m-d');
    $today = gmdate('Y-m-d'); $range = '?from=' . $today . '&to=' . gmdate('Y-m-d', time() + 86400);
    $app = Util::bin(Util::uuid());
    $db->run("INSERT INTO suspicious_apps (tenant_id,id,app_pattern,category,description,active) VALUES (?,?,'anydesk','remote_desktop','',TRUE)", [$t, $app]);
    $controls = Util::json([['control_id' => 'WebEnforcer', 'state' => 'applied', 'observed_at' => Util::now()], ['control_id' => 'UsbEnforcer', 'state' => 'failed', 'observed_at' => Util::now(), 'error_code' => 'driver_blocked']]);
    $report = 'INSERT INTO security_reports (tenant_id,device_id,event_id,observed_at,report_hash,controls) VALUES (?,?,?,UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,?,?)';
    $ids = [];
    foreach (['ag808', 'zafra'] as $key) {
        $new = array_map(fn () => Util::bin(Util::uuid()), ['pass' => 1, 'alert' => 1, 'detection' => 1, 'report' => 1]);
        $db->run("INSERT INTO check_ins (tenant_id,id,event_id,source_identity,user_id,door_id,site_id,source,direction,occurred_at,body_hash) VALUES (?,?,?,'test:portal',?,?,?,'door','in',?,?)",
            [$t, $new['pass'], $new['pass'], $o[$key]['id'], $door, $o['med'], $passAt, random_bytes(32)]);
        $db->run("INSERT INTO dual_job_alerts (tenant_id,id,user_id,day,alert_type,severity,evidence,source) VALUES (?,?,?,?,'remote_desktop','high','{}','worker')", [$t, $new['alert'], $o[$key]['id'], $today]);
        $db->run('INSERT INTO suspicious_app_detections (tenant_id,id,user_id,user_assignment_id,device_id,app_id,day,process_name,active_seconds,first_activity,last_activity) VALUES (?,?,?,?,?,?,?,?,600,?,?)',
            [$t, $new['detection'], $o[$key]['id'], $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $o[$key]['id']])['id'], $device($key), $app, $today, 'anydesk.exe', $passAt, $passAt]);
        $db->run($report, [$t, $device($key), $new['report'], random_bytes(32), $controls]);
        foreach ($new as $kind => $id) { $ids[$kind][$key] = Util::id($id); }
    }
    $db->run("INSERT INTO app_classification (tenant_id,id,process_name,category,label) VALUES (?,?,'portal-prueba','productive','Prueba Portal')", [$t, Util::bin(Util::uuid())]);
    $foreignDevice = Util::bin(Util::uuid());
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,'PC-otra-empresa','4.0','test','test',1024,'[]',UTC_TIMESTAMP(6))", [$foreign['tenant_id'], $foreignDevice, $foreign['id']]);
    $db->run($report, [$foreign['tenant_id'], $foreignDevice, Util::bin(Util::uuid()), random_bytes(32), $controls]);

    // Las dos puertas con la misma cuenta: mismo estado; con 200 la misma respuesta, con error el mismo codigo y detalle.
    $pairs = 0;
    $both = function (string $who, string $path, int $status, string $label, array $headers = []) use ($accounts, $tokens, &$pairs): array {
        $portal = expect(portalRequest('GET', $path, null, $tokens[$who], $headers), $status, 'portal ' . $label);
        $panel = expect(adminRequest($accounts[$who], 'GET', $path, null, $headers), $status, 'panel ' . $label);
        check($status === 200 ? $portal === $panel : [$portal['code'], $portal['detail'] ?? null] === [$panel['code'], $panel['detail'] ?? null], 'portal answers like the panel: ' . $label);
        $pairs++;
        return $portal;
    };
    $has = function (array $rows, string $field, array $want): bool { $got = array_column($rows, $field); sort($got); sort($want); return $got === $want; };
    $routes = ['doors' => '/doors', 'door daily' => '/doors/daily?date=' . $passDay, 'door passes' => '/doors/passes?date=' . $passDay,
        'dual job alerts' => '/reports/dual-job-alerts' . $range, 'suspicious apps' => '/reports/suspicious-apps' . $range, 'compliance signals' => '/reports/compliance-signals',
        'install coverage' => '/devices/install-coverage?limit=100', 'device security' => '/devices/' . Util::id($device('ag808')) . '/security', 'app classification' => '/app-classification'];

    // Alcance de toda la empresa: las nueve lecturas, iguales a las del panel y con los datos de las dos personas.
    $seen = [];
    foreach ($routes as $name => $path) { $seen[$name] = $both('all', $path, 200, 'all scope ' . $name); }
    check(array_column($seen['doors']['data'], 'id') === [Util::id($door)], 'portal lists the company doors');
    check($seen['door daily']['totals'] === ['people' => 2, 'door_only' => 2, 'passes' => 2, 'waiting_passes' => 0] && $has($seen['door daily']['data'], 'user_id', [Util::id($o['ag808']['id']), Util::id($o['zafra']['id'])]), 'portal door daily facts');
    check($has($seen['door passes']['data'], 'id', array_values($ids['pass'])), 'portal door passes');
    check($has($seen['dual job alerts']['data'], 'id', array_values($ids['alert'])), 'portal dual job alerts of the whole company');
    check($has($seen['suspicious apps']['data'], 'id', array_values($ids['detection'])), 'portal suspicious apps of the whole company');
    check(array_column($seen['compliance signals']['data'], 'code') === array_keys(Keeper\ComplianceWorker::SIGNALS), 'portal compliance signal catalog');
    check(count($seen['install coverage']['data']) === (int) $db->one("SELECT COUNT(*) n FROM users WHERE tenant_id=? AND status='active'", [$t])['n'], 'portal install coverage of the whole company');
    check($seen['device security']['event_id'] === $ids['report']['ag808'] && count($seen['device security']['controls']) === 2, 'portal device security report');
    check((array_column($seen['app classification']['apps'], 'company_category', 'key')['portal-prueba'] ?? null) === 'productive', 'portal app classification of the company');
    // Ni el reporte de controles ni la cobertura traen los campos de la ficha del equipo que el Portal no muestra.
    foreach (Keeper\AdminApi::PORTAL_HIDDEN_DEVICE_FIELDS as $field) {
        check(!array_key_exists($field, $seen['device security']) && !array_key_exists($field, $seen['install coverage']['data'][0]), "portal security report and coverage carry no $field");
    }

    // Alcance de equipo (coord2, ag808 y jur808): lo que es por persona se acota igual; lo de toda la empresa, scope_denied.
    foreach (['doors', 'door daily', 'door passes', 'app classification'] as $name) {
        check(($both('team', $routes[$name], 403, 'team scope ' . $name)['detail'] ?? null) === 'scope_denied', "whole-company data needs scope all in both doors: $name");
    }
    check(array_column($both('team', $routes['dual job alerts'], 200, 'team dual job alerts')['data'], 'id') === [$ids['alert']['ag808']], 'portal dual job alerts follow the team scope');
    check(array_column($both('team', $routes['suspicious apps'], 200, 'team suspicious apps')['data'], 'id') === [$ids['detection']['ag808']], 'portal suspicious apps follow the team scope');
    check($both('team', $routes['compliance signals'], 200, 'team compliance signals') === $seen['compliance signals'], 'signal catalog does not depend on the scope');
    check($has($both('team', $routes['install coverage'], 200, 'team install coverage')['data'], 'user_id', array_map(fn ($key) => Util::id($o[$key]['id']), ['coord2', 'ag808', 'jur808'])), 'portal install coverage follows the team scope');
    check($both('team', $routes['device security'], 200, 'team device security') === $seen['device security'], 'team member device security');
    $both('team', '/devices/' . Util::id($device('zafra')) . '/security', 404, 'device security outside the team');
    $both('team', $routes['dual job alerts'] . '&user_id=' . Util::id($o['zafra']['id']), 404, 'dual job alerts of a person outside the team');

    // Rol sin el permiso: la misma negativa que en el panel.
    foreach ($routes as $name => $path) { check($both('denied', $path, 403, 'no permission ' . $name)['code'] === 'permission_denied', "role without the permission is denied in both doors: $name"); }

    // Otra empresa: no existe (404), venga en X-Tenant-ID, en el id del equipo, en la persona o en la sede del filtro.
    foreach ($routes as $name => $path) { $both('all', $path, 404, 'foreign tenant header ' . $name, ['x-tenant-id' => $foreignTid]); }
    $both('all', '/devices/' . Util::id($foreignDevice) . '/security', 404, 'device security of another tenant');
    $both('all', $routes['dual job alerts'] . '&user_id=' . Util::id($foreign['id']), 404, 'dual job alerts of a person of another tenant');
    $both('all', '/devices/install-coverage?site_id=' . Util::id($foreign['site_id']), 404, 'install coverage of a site of another tenant');
    expect(portalRequest('GET', '/doors'), 401, 'processed data needs a portal token');

    // Solo lectura: las escrituras de estos modulos, la cuarentena de puertas y la ubicacion (funcion pendiente) siguen cerradas.
    $person = Util::id($o['ag808']['id']);
    foreach ([['POST', '/doors'], ['PATCH', '/doors/' . Util::id($door)], ['GET', '/doors/quarantine'], ['PATCH', '/reports/dual-job-alerts/' . $ids['alert']['ag808']],
        ['PATCH', '/reports/suspicious-apps/' . $ids['detection']['ag808']], ['PUT', '/users/' . $person . '/install-coverage'], ['PUT', '/app-classification'], ['POST', '/app-classification/overrides'],
        ['GET', '/users/' . $person . '/locations'], ['GET', '/devices/' . Util::id($device('ag808')) . '/locations'], ['GET', '/organization/' . Util::id($o['med']) . '/location']] as [$method, $path]) {
        check(portalRequest($method, $path, null, $tokens['all'])[0] === 404, "portal keeps $method $path closed");
    }

    // Funcion no contratada: la misma negativa en las dos puertas (Features::forOperation no cambia).
    foreach (['puertas' => 'doors', 'cumplimiento' => 'dual job alerts', 'cobertura' => 'install coverage', 'productividad' => 'app classification'] as $feature => $name) {
        $db->run('DELETE FROM tenant_features WHERE tenant_id=? AND feature_code=?', [$t, $feature]);
        check(($both('all', $routes[$name], 403, 'feature off ' . $name)['detail'] ?? null) === 'feature_not_contracted:' . $feature, "feature gate unchanged in both doors: $feature");
    }
    echo 'PASS portal processed data (' . ($GLOBALS['checks'] - $before) . ' assertions; ' . $pairs . " paired requests)\n";
}

// Filtro por firma (2026-11-14): el Portal muestra a cada firma su equipo y /reports/apps es un agregado que no se puede
// filtrar despues. firm_id acota a las personas de esa firma, dentro del alcance de la cuenta, igual por las dos puertas.
function portalFirmFilterTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $t = $o['tenant'];
    $foreign = secondTenant($db);
    accessResetPreloginQuota();
    $accounts = ['all' => accessAccount($db, $o, 'zafra', ['reportes.ver'], AccessScope::all()), 'team' => accessAccount($db, $o, 'coord2', ['reportes.ver'], new AccessScope('team'))];
    $tokens = [];
    foreach (['all' => 'zafra', 'team' => 'coord2'] as $who => $person) {
        $db->run('UPDATE users SET portal_login_enabled=TRUE WHERE tenant_id=? AND id=?', [$t, $o[$person]['id']]);
        $tokens[$who] = expect(portalLogin($accounts[$who]['email'], $accounts[$who]['password']), 200, 'firm filter login ' . $who)['access_token'];
    }
    // Firma A (la de accessOrg): ag808 (equipo de coord2) y juan (fuera). Firma B: jur808 (equipo de coord2) y zafra (fuera).
    $firmA = $o['base']['firm_id']; $firmB = Util::bin(Util::uuid());
    $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm','Firma B')", [$t, $firmB]);
    foreach (['jur808', 'zafra'] as $key) {
        $db->run('UPDATE users SET firm_id=? WHERE tenant_id=? AND id=?', [$firmB, $t, $o[$key]['id']]);
        $db->run('UPDATE user_assignments SET firm_id=? WHERE tenant_id=? AND user_id=?', [$firmB, $t, $o[$key]['id']]);
    }
    // Un uso de 6 minutos (5 activos, 1 inactivo) de una aplicacion propia por persona, hace tres horas: ya paso a cualquier hora del dia.
    $start = time() - 3 * 3600;
    foreach (['ag808' => 'firma-a-equipo.exe', 'juan' => 'firma-a-fuera.exe', 'jur808' => 'firma-b-equipo.exe', 'zafra' => 'firma-b-fuera.exe'] as $key => $process) {
        $device = $db->one('SELECT id FROM devices WHERE tenant_id=? AND user_id=?', [$t, $o[$key]['id']])['id']; $da = Util::bin(Util::uuid());
        $db->run("INSERT INTO device_assignments (tenant_id,id,device_id,user_id,starts_at,reason) VALUES (?,?,?,?,UTC_TIMESTAMP(6)-INTERVAL 3 DAY,'test')", [$t, $da, $device, $o[$key]['id']]);
        $db->run('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,active_seconds,idle_seconds,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,300,60,?)',
            [$t, $device, Util::bin(Util::uuid()), $o[$key]['id'], $da, $db->one('SELECT id FROM user_assignments WHERE tenant_id=? AND user_id=?', [$t, $o[$key]['id']])['id'],
                gmdate('Y-m-d', $start), gmdate('Y-m-d H:i:s', $start), gmdate('Y-m-d H:i:s', $start + 360), $process, random_bytes(32)]);
    }
    $today = new DateTimeImmutable('today', new DateTimeZone($db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$t])['timezone']));
    calculateDays($db, $t, [$today->modify('-2 days')->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d'), $today->format('Y-m-d')]);
    $apps = '/reports/apps?from=' . $today->modify('-2 days')->format('Y-m-d') . '&to=' . $today->modify('+1 day')->format('Y-m-d');
    // Las dos puertas con la misma cuenta: mismo estado; con 200 la misma respuesta, con error el mismo codigo.
    $both = function (string $who, string $query, int $status, string $label) use ($accounts, $tokens, $apps): array {
        $portal = expect(portalRequest('GET', $apps . $query, null, $tokens[$who]), $status, 'portal ' . $label);
        $panel = expect(adminRequest($accounts[$who], 'GET', $apps . $query), $status, 'panel ' . $label);
        check($status === 200 ? $portal === $panel : $portal['code'] === $panel['code'], 'portal answers like the panel: ' . $label);
        return $portal;
    };
    $names = function (array $report): array { $list = array_column($report['data'], 'process_name'); sort($list); return $list; };
    $a = '&firm_id=' . Util::id($firmA); $b = '&firm_id=' . Util::id($firmB);

    // Toda la empresa: sin firm_id sale todo, como antes; cada firma deja fuera lo que solo uso la otra.
    $whole = $both('all', '', 200, 'apps without firm');
    check($names($whole) === ['firma-a-equipo.exe', 'firma-a-fuera.exe', 'firma-b-equipo.exe', 'firma-b-fuera.exe'] && $whole['total_seconds'] === 1440, 'without firm_id the report counts every firm, as before');
    $onlyA = $both('all', $a, 200, 'apps of firm A'); $onlyB = $both('all', $b, 200, 'apps of firm B');
    check($names($onlyA) === ['firma-a-equipo.exe', 'firma-a-fuera.exe'] && $onlyA['total_seconds'] === 720, 'firm A leaves out the apps used only in firm B');
    check($names($onlyB) === ['firma-b-equipo.exe', 'firma-b-fuera.exe'] && $onlyB['total_seconds'] === 720, 'firm B leaves out the apps used only in firm A');
    check(array_sum(array_column($onlyB['data'], 'percent_total')) == 100, 'percentages are over the filtered firm');
    // Con otro filtro se cruzan: la firma B no tiene a nadie de «Agentes de servicio» con uso (jur808 y zafra son de Jurídica).
    check($both('all', $b . '&area_id=' . Util::id($o['agentes']), 200, 'firm and area')['data'] === [], 'firm_id intersects with the other filters');

    // Alcance de equipo (coord2, ag808 y jur808): la firma solo acota dentro del alcance, nunca lo amplia.
    check($names($both('team', '', 200, 'team apps without firm')) === ['firma-a-equipo.exe', 'firma-b-equipo.exe'], 'team scope without firm_id');
    check($names($both('team', $a, 200, 'team apps of firm A')) === ['firma-a-equipo.exe'], 'team scope with firm A never shows people outside the team');
    check($names($both('team', $b, 200, 'team apps of firm B')) === ['firma-b-equipo.exe'], 'team scope with firm B never shows people outside the team');

    // Una firma que no es de este cliente no existe (404): la de otro cliente, una inventada o una unidad que no es firma.
    foreach (['firm of another tenant' => $foreign['firm_id'], 'unknown firm' => Util::bin(Util::uuid()), 'unit that is not a firm' => $o['juridica']] as $label => $id) {
        foreach (['all', 'team'] as $who) { check($both($who, '&firm_id=' . Util::id($id), 404, "$label ($who)")['code'] === 'resource_not_found', "firm_id 404 in both doors: $label ($who)"); }
    }
    check($both('all', '&firm_id=no-es-uuid', 422, 'malformed firm')['code'] === 'validation_failed', 'firm_id must be a uuid');
    echo 'PASS portal firm filter (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function portalTests(Database $db): void
{
    portalEffectivePlanTests($db);
    portalEffectivePlansTests($db);
    portalPlanAdminTests($db);
    portalProcessedDataTests($db);
    portalFirmFilterTests($db);
    $before = $GLOBALS['checks'];
    $o = accessOrg($db); $tid = Util::id($o['tenant']);
    $perms = ['usuarios.ver', 'usuarios.editar', 'equipos.ver', 'presencia.ver', 'reportes.ver', 'horarios.ver', 'reglas.ver'];
    accessResetPreloginQuota();
    $team = accessAccount($db, $o, 'coord2', $perms, new AccessScope('team'));
    $own = accessAccount($db, $o, 'agTorre', $perms, AccessScope::own());
    $all = accessAccount($db, $o, 'zafra', $perms, AccessScope::all());
    $flag = fn (string $key, bool $on) => $db->run('UPDATE users SET portal_login_enabled=? WHERE tenant_id=? AND id=?', [(int) $on, $o['tenant'], $o[$key]['id']]);

    // Contrato: la lista blanca del codigo es exactamente lo que el contrato marca con portalBearer o portalKey (la llave
    // del Portal, 2026-11-26: GET /portal/v1/firms es solo de la llave).
    $declared = [];
    foreach ((new Validator())->contract['paths'] as $path => $ops) {
        foreach ($ops as $method => $op) { if (is_array($op) && array_intersect(['portalBearer', 'portalKey'], array_merge(...array_map('array_keys', $op['security'] ?? [[]])))) { $declared[] = strtoupper($method) . ' ' . $path; } }
    }
    $code = array_merge(Portal::ROUTES, array_values(array_filter(Portal::SESSION, fn ($r) => !in_array($r, ['POST /portal/v1/login', 'POST /portal/v1/refresh'], true))));
    sort($declared); sort($code);
    check($declared === $code, 'portal whitelist matches the contract (portalBearer)');

    // Login: credenciales malas, persona sin interruptor, correcto.
    $bad = portalLogin($team['email'], 'wrong-password');
    check($bad[0] === 401 && $bad[1]['code'] === 'invalid_credentials', 'portal login rejects a wrong password');
    $off = portalLogin($team['email'], $team['password']);
    check($off[0] === 403 && $off[1]['code'] === 'portal_not_enabled', 'person without the portal switch gets 403');
    $flag('coord2', true); $flag('agTorre', true); $flag('zafra', true);
    $s = expect(portalLogin($team['email'], $team['password']), 200, 'portal login');
    check($s['expires_in'] === 900 && $s['token_type'] === 'Bearer' && strlen($s['access_token']) === 43 && strlen($s['refresh_token']) === 43, 'portal tokens issued');
    check($s['user']['id'] === Util::id($o['coord2']['id']) && $s['user']['tenant_id'] === $tid, 'login returns the person');
    check($db->one('SELECT COUNT(*) n FROM portal_tokens WHERE token_hash=?', [hash('sha256', $s['access_token'], true)])['n'] === 1
        && !$db->one('SELECT 1 x FROM portal_tokens WHERE token_hash=?', [$s['access_token']]), 'only the token hash is stored');
    $tok = $s['access_token'];

    // Quien soy.
    $me = expect(portalRequest('GET', '/me', null, $tok), 200, 'portal me');
    check($me['user_id'] === Util::id($o['coord2']['id']) && $me['scope']['kind'] === 'team' && $me['tenant']['id'] === $tid && isset($me['tenant']['branding']['display_name']), 'me reports person, scope and brand');
    check(in_array('usuarios.ver', $me['permissions'], true) && in_array('presencia', $me['features'], true), 'me reports permissions and functions');
    $access = expect(portalRequest('GET', '/me/access', null, $tok), 200, 'portal my access');
    check(array_column($access['permissions'], 'scopes', 'code')['usuarios.ver'] === ['team'], 'my access through the portal');
    // 2026-11-17 (Koichi): cada permiso trae su nombre legible y su grupo del catalogo, para listarlos sin codigos.
    $labels = array_column($db->run('SELECT code,label,resource FROM permissions')->fetchAll(), null, 'code');
    check($access['permissions'] !== [] && array_reduce($access['permissions'], fn ($ok, $p) => $ok && $p['label'] === $labels[$p['code']]['label'] && $p['resource'] === $labels[$p['code']]['resource'], true), 'my access carries each permission label and group');

    // Mismo alcance que el panel, mismos 404 fuera de el.
    $ids = fn (array $r) => (function ($x) { sort($x); return $x; })(array_column($r['data'], 'id'));
    $panelUsers = expect(adminRequest($team, 'GET', '/users?limit=100'), 200, 'panel team users');
    $portalUsers = expect(portalRequest('GET', '/users?limit=100', null, $tok), 200, 'portal team users');
    check($ids($panelUsers) === $ids($portalUsers) && count($portalUsers['data']) === 3, 'team scope identical to the panel');
    $outside = Util::id($o['zafra']['id']);
    check(adminRequest($team, 'GET', '/users/' . $outside)[0] === 404 && portalRequest('GET', '/users/' . $outside, null, $tok)[0] === 404, 'outside person 404 in both doors');
    check(portalRequest('GET', '/users/' . Util::id($o['ag808']['id']), null, $tok)[0] === 200, 'team member visible');
    $devices = expect(portalRequest('GET', '/tenants/' . $tid . '/devices?limit=100', null, $tok), 200, 'portal devices');
    check(count($devices['data']) === 3, 'devices follow the team scope');
    $portalDevice = expect(portalRequest('GET', '/devices/' . $devices['data'][0]['id'], null, $tok), 200, 'device detail through the portal');
    // Fichas de modulos §5 (2026-11-13): el Portal no recibe lo que sirve para operar el equipo (ordenes, borrado, anillo).
    foreach (Keeper\AdminApi::PORTAL_HIDDEN_DEVICE_FIELDS as $field) {
        check(!array_key_exists($field, $portalDevice), "portal device detail hides $field");
        foreach ($devices['data'] as $row) { check(!array_key_exists($field, $row), "portal device list hides $field"); }
    }
    check(isset($portalDevice['hostname'], $portalDevice['status']), 'portal device detail keeps what the person sees');
    // 2026-11-17 (Koichi): el Portal muestra el espacio total del disco del sistema en vez del cifrado.
    $disk = $db->one('SELECT disk_bytes FROM devices WHERE tenant_id=? AND id=?', [$o['tenant'], Util::bin($portalDevice['id'])])['disk_bytes'];
    check(array_key_exists('disk_bytes', $portalDevice) && $portalDevice['disk_bytes'] === ($disk === null ? null : (int) $disk), 'portal device detail carries the disk size as stored');
    foreach ($devices['data'] as $row) { check(array_key_exists('disk_bytes', $row), 'portal device list carries the disk size'); }
    check(array_key_exists('allowed_commands', expect(adminRequest($team, 'GET', '/devices/' . $devices['data'][0]['id']), 200, 'panel device detail')), 'panel device detail keeps allowed commands');
    $foreign = secondTenant($db);
    check(portalRequest('GET', '/tenants/' . Util::id($foreign['tenant_id']) . '/devices', null, $tok)[0] === 404, 'other tenant devices 404');
    // Fichas de modulos §6 (2026-11-13): el cliente ve en el Portal el resumen de proteccion de sus equipos, con el mismo alcance.
    $portalProtection = expect(portalRequest('GET', '/tenants/' . $tid . '/protection', null, $tok), 200, 'portal protection summary');
    $panelProtection = expect(adminRequest($team, 'GET', '/tenants/' . $tid . '/protection'), 200, 'panel protection summary');
    $deviceIds = fn (array $r) => (function ($x) { sort($x); return $x; })(array_column($r['data'], 'device_id'));
    check($portalProtection['totals'] === $panelProtection['totals'] && $deviceIds($portalProtection) === $deviceIds($panelProtection), 'portal protection matches the panel scope');
    check($portalProtection['data'] !== [], 'portal protection lists the team devices');
    check(portalRequest('GET', '/tenants/' . Util::id($foreign['tenant_id']) . '/protection', null, $tok)[0] === 404, 'other tenant protection 404');
    check(portalRequest('GET', '/users', null, $tok, ['x-tenant-id' => Util::id($foreign['tenant_id'])])[0] === 404, 'other tenant header 404');
    $range = '?from=2026-09-10&to=2026-09-11';
    foreach (['/dashboard', '/dashboard/problems', '/reports/people' . $range, '/reports/presence' . $range, '/reports/productivity' . $range, '/reports/apps' . $range, '/absences', '/users/' . Util::id($o['coord2']['id']) . '/activity' . $range] as $path) {
        $status = portalRequest('GET', $path, null, $tok)[0];
        check($status === adminRequest($team, 'GET', $path)[0] && $status === 200, "portal read $path = panel ($status)");
    }
    $ownS = expect(portalLogin($own['email'], $own['password']), 200, 'own login');
    $mine = expect(portalRequest('GET', '/users', null, $ownS['access_token']), 200, 'own users');
    check(array_column($mine['data'], 'id') === [Util::id($o['agTorre']['id'])], 'self scope sees only self');
    check(portalRequest('GET', '/users/' . Util::id($o['ag808']['id']), null, $ownS['access_token'])[0] === 404, 'self scope: others 404');

    // Este equipo comparte horario: aparece una sola vez (el panel sigue exigiendo alcance completo).
    $sched = expect(portalRequest('GET', '/schedules', null, $tok), 200, 'portal team schedule');
    check(array_column($sched['data'], 'id') === [Util::id($o['coord2']['schedule_id'])], 'portal schedules: shared team schedule deduplicated');
    check(adminRequest($team, 'GET', '/schedules')[0] === 403, 'panel schedules unchanged (scope all)');
    $allS = expect(portalLogin($all['email'], $all['password']), 200, 'all login');
    check(count(expect(portalRequest('GET', '/schedules', null, $allS['access_token']), 200, 'all schedules')['data']) >= 1, 'scope all lists schedules');
    // Empresas: con el mismo permiso que en el panel (empresas.ver); estas personas no lo tienen.
    check(portalRequest('GET', '/tenants', null, $allS['access_token'])[0] === adminRequest($all, 'GET', '/tenants')[0], 'person lists companies like in the panel');

    // Superadmin de plataforma (decision 2026-10-14): entra sin persona ni interruptor y ve lo del panel de la empresa elegida.
    $platform = sharedPlatform($db);
    $sp = expect(portalLogin($platform['email'], $platform['password']), 200, 'superadmin portal login');
    check($sp['user']['platform'] === true && $sp['user']['id'] === null && $sp['user']['tenant_id'] === null, 'superadmin login has no person nor company');
    $spt = $sp['access_token']; $in = ['x-tenant-id' => $tid];
    // La lista va por paginas (orden de creacion): con las pruebas de planes y del resumen del dia ya hay mas de 100 empresas.
    $seen = []; $cursor = null;
    do {
        $page = expect(portalRequest('GET', '/tenants?limit=100' . ($cursor !== null ? '&cursor=' . rawurlencode($cursor) : ''), null, $spt), 200, 'superadmin tenants');
        $seen = array_merge($seen, array_column($page['data'], 'id')); $cursor = $page['next_cursor'] ?? null;
    } while ($cursor !== null && !in_array($tid, $seen, true));
    check(in_array($tid, $seen, true), 'superadmin lists companies');
    $spMe = expect(portalRequest('GET', '/me', null, $spt, $in), 200, 'superadmin me');
    check($spMe['platform'] === true && $spMe['user_id'] === null && $spMe['tenant']['id'] === $tid && in_array('usuarios.ver', $spMe['permissions'], true), 'superadmin me in the chosen company');
    $spUsers = expect(portalRequest('GET', '/users?limit=100', null, $spt, $in), 200, 'superadmin users');
    check($ids($spUsers) === $ids(expect(portalRequest('GET', '/users?limit=100', null, $allS['access_token']), 200, 'all users')), 'superadmin sees the whole company');
    check(portalRequest('GET', '/tenants/' . $tid . '/devices', null, $spt)[0] === 200, 'superadmin company devices by route');
    check(portalRequest('GET', '/tenants/' . $tid . '/devices', null, $spt, ['x-tenant-id' => Util::id($foreign['tenant_id'])])[0] === 404, 'route and header must agree');
    check(portalRequest('GET', '/users', null, $spt, ['x-tenant-id' => Util::id($foreign['tenant_id'])])[0] === 200, 'superadmin reaches any company');
    check(portalRequest('GET', '/users', null, $spt, ['x-tenant-id' => Util::uuid()])[0] === 404, 'unknown company 404');
    $spAbs = portalRequest('POST', '/absences', ['kind' => 'permiso', 'starts_at' => '2026-09-15T13:00:00Z', 'ends_at' => '2026-09-15T15:00:00Z', 'all_day' => false, 'user_id' => Util::id($o['coord2']['id'])], $spt, $in);
    check($spAbs[0] === 403 && $spAbs[1]['detail'] === 'portal_self_only', 'superadmin cannot register absences in the portal');
    check(portalRequest('GET', '/policies', null, $spt, $in)[0] === 404, 'superadmin still limited to the portal whitelist');
    $spR = expect(portalRequest('POST', '/refresh', ['refresh_token' => $sp['refresh_token']]), 200, 'superadmin refresh');
    check(portalRequest('GET', '/me', null, $spR['access_token'], $in)[0] === 200, 'superadmin refreshed token works');
    check(portalRequest('POST', '/logout', null, $spR['access_token'])[0] === 204, 'superadmin logout');

    // Lista blanca: lo demas es 404, incluso con token valido; el panel no atiende rutas del Portal.
    // 2026-11-14: el dueño pidió ver en el Portal todos los datos procesados; cumplimiento y clasificación de apps ya no son 404 (portalProcessedDataTests).
    // 2026-11-17: la administración de planes tampoco (portalPlanAdminTests); los paquetes de funciones siguen cerrados.
    foreach ([['GET', '/data-sources'], ['GET', '/sync-runs'], ['GET', '/feature-packages'], ['GET', '/policies'], ['GET', '/roles'], ['GET', '/audit'], ['POST', '/devices/' . $devices['data'][0]['id'] . '/commands'], ['GET', '/auth/csrf'], ['PATCH', '/users/' . Util::id($o['coord2']['id'])], ['GET', '/client/policy']] as [$m, $p]) {
        check(portalRequest($m, $p, null, $tok)[0] === 404, "portal hides $m $p");
    }
    check(request('POST', '/portal/v1/login', ['email' => $team['email'], 'password' => $team['password']])[0] === 404, 'portal session not served under /v1');
    check(portalRequest('GET', '/users')[0] === 401 && portalRequest('GET', '/users', null, str_repeat('A', 43))[0] === 401, 'portal data needs a valid token');
    check(portalRequest('GET', '/users', null, null, ['cookie' => '__Host-keeper_admin=' . $team['cookie']])[0] === 401, 'panel cookie does not open the portal');

    // Escrituras: ausencia solo propia; auditada con canal portal.
    $absence = ['kind' => 'permiso', 'starts_at' => '2026-09-15T13:00:00Z', 'ends_at' => '2026-09-15T15:00:00Z', 'all_day' => false];
    $other = portalRequest('POST', '/absences', $absence + ['user_id' => Util::id($o['ag808']['id'])], $tok);
    check($other[0] === 403 && $other[1]['detail'] === 'portal_self_only', 'portal cannot register absences for someone else');
    $mineA = expect(portalRequest('POST', '/absences', $absence + ['user_id' => Util::id($o['coord2']['id'])], $tok), 201, 'own absence');
    $audit = $db->one("SELECT channel,actor_id FROM audit_log WHERE tenant_id=? AND resource_id=? AND action='createAbsence'", [$o['tenant'], Util::bin($mineA['id'])]);
    $principal = $db->one("SELECT id FROM principals WHERE tenant_id=? AND kind='admin' AND admin_id=?", [$o['tenant'], $team['id']])['id'];
    check($audit['channel'] === 'portal' && $audit['actor_id'] === $principal, 'portal writes audited with channel portal and the person principal');
    check($db->one("SELECT channel FROM audit_log WHERE tenant_id=? AND action='portal.login' ORDER BY at DESC LIMIT 1", [$o['tenant']])['channel'] === 'portal', 'portal login audited');

    // Refresh: rota; el viejo queda invalido; reutilizarlo revoca la familia.
    $r1 = expect(portalRequest('POST', '/refresh', ['refresh_token' => $s['refresh_token']]), 200, 'refresh');
    check($r1['refresh_token'] !== $s['refresh_token'] && $r1['access_token'] !== $tok, 'refresh rotates both tokens');
    check(portalRequest('GET', '/me', null, $tok)[0] === 401, 'previous access token stops working after refresh');
    check(portalRequest('GET', '/me', null, $r1['access_token'])[0] === 200, 'new access token works');
    $reuse = portalRequest('POST', '/refresh', ['refresh_token' => $s['refresh_token']]);
    check($reuse[0] === 401, 'reused refresh token rejected');
    check(portalRequest('GET', '/me', null, $r1['access_token'])[0] === 401 && portalRequest('POST', '/refresh', ['refresh_token' => $r1['refresh_token']])[0] === 401, 'reuse revokes the whole family');
    check((bool) $db->one("SELECT 1 x FROM audit_log WHERE tenant_id=? AND action='portal.refresh_reused' AND outcome='denied'", [$o['tenant']]), 'refresh reuse audited');

    // Logout.
    $s2 = expect(portalLogin($team['email'], $team['password']), 200, 'login again');
    check(portalRequest('POST', '/logout', null, $s2['access_token'])[0] === 204, 'logout');
    check(portalRequest('GET', '/me', null, $s2['access_token'])[0] === 401 && portalRequest('POST', '/refresh', ['refresh_token' => $s2['refresh_token']])[0] === 401, 'logout revokes the session');

    // Token vencido.
    $s3 = expect(portalLogin($team['email'], $team['password']), 200, 'login expiry');
    $db->run('UPDATE portal_tokens SET created_at=UTC_TIMESTAMP(6)-INTERVAL 2 HOUR,expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 HOUR WHERE token_hash=?', [hash('sha256', $s3['access_token'], true)]);
    check(portalRequest('GET', '/me', null, $s3['access_token'])[0] === 401, 'expired access token rejected');
    $s3 = expect(portalRequest('POST', '/refresh', ['refresh_token' => $s3['refresh_token']]), 200, 'refresh after expiry');

    // Invalidaciones: interruptor, persona inactiva, auth_version de la cuenta, contrasena temporal.
    $flag('coord2', false);
    check(portalRequest('GET', '/me', null, $s3['access_token'])[0] === 401, 'switch off invalidates tokens');
    $flag('coord2', true);
    check(portalRequest('GET', '/me', null, $s3['access_token'])[0] === 200, 'switch back on');
    $db->run('UPDATE admin_accounts SET must_change_password=TRUE WHERE tenant_id=? AND id=?', [$o['tenant'], $team['id']]);
    check(portalRequest('GET', '/me', null, $s3['access_token'])[1]['code'] === 'password_change_required', 'temporary password blocks data');
    $db->run('UPDATE admin_accounts SET must_change_password=FALSE WHERE tenant_id=? AND id=?', [$o['tenant'], $team['id']]);
    $db->run('UPDATE admin_accounts SET auth_version=auth_version+1 WHERE tenant_id=? AND id=?', [$o['tenant'], $team['id']]);
    check(portalRequest('GET', '/me', null, $s3['access_token'])[0] === 401, 'auth_version bump invalidates tokens');
    $s4 = expect(portalLogin($own['email'], $own['password']), 200, 'own login 2');
    $db->run("UPDATE users SET status='inactive' WHERE tenant_id=? AND id=?", [$o['tenant'], $o['agTorre']['id']]);
    check(portalRequest('GET', '/me', null, $s4['access_token'])[0] === 401, 'inactive person invalidates tokens');
    check(portalLogin($own['email'], $own['password'])[0] === 401, 'inactive person cannot log in');
    $db->run("UPDATE users SET status='active' WHERE tenant_id=? AND id=?", [$o['tenant'], $o['agTorre']['id']]);

    // Cambio de contrasena: invalida los tokens anteriores y entrega un par nuevo.
    $s5 = expect(portalLogin($team['email'], $team['password']), 200, 'login before password');
    check(portalRequest('POST', '/password', ['current_password' => 'nope-nope-nope', 'new_password' => 'Portal-Nueva-2026!'], $s5['access_token'])[0] === 401, 'password change needs the current password');
    $p = expect(portalRequest('POST', '/password', ['current_password' => $team['password'], 'new_password' => 'Portal-Nueva-2026!'], $s5['access_token']), 200, 'password change');
    check(portalRequest('GET', '/me', null, $s5['access_token'])[0] === 401 && portalRequest('POST', '/refresh', ['refresh_token' => $s5['refresh_token']])[0] === 401, 'password change invalidates previous tokens');
    check(portalRequest('GET', '/me', null, $p['access_token'])[0] === 200, 'new pair after password change works');
    check(adminRequest($team, 'GET', '/users')[0] === 401, 'password change closes panel sessions too');
    check(portalLogin($team['email'], 'Portal-Nueva-2026!')[0] === 200 && portalLogin($team['email'], $team['password'])[0] === 401, 'new password is the panel password');

    // Limite de intentos por IP + correo: bloqueo temporal con Retry-After.
    portalResetQuota($own['email']); $statuses = []; for ($n = 0; $n < 7; $n++) { $statuses[] = portalRequest('POST', '/login', ['email' => $own['email'], 'password' => 'wrong-' . $n]); }
    $last = end($statuses);
    check($last[0] === 429 && isset($last[2]['retry-after']), 'repeated failed logins are temporarily blocked');

    // Bloqueo: 10 contrasenas fallidas seguidas para un correo lo bloquean 15 min, aun con la contrasena correcta.
    $fail = function (string $email, int $n): void { for ($i = 0; $i < $n; $i++) { portalLogin($email, 'wrong-lock-' . $i); } };
    $fail($all['email'], 9);
    check(portalLogin($all['email'], $all['password'])[0] === 200, 'nine failures do not lock; a good login resets the count');
    check(!$db->one('SELECT 1 x FROM portal_login_lockouts WHERE email_hash=?', [hash('sha256', strtolower($all['email']), true)]), 'good login clears the failures');
    $fail($all['email'], 10);
    $locked = portalLogin($all['email'], $all['password']);
    check($locked[0] === 429 && $locked[1]['detail'] === 'account_locked' && (int) $locked[2]['retry-after'] > 800, 'ten failures lock the account for 15 minutes');
    $ghost = Util::uuid() . '@example.test';
    $fail($ghost, 10);
    $ghostLocked = portalLogin($ghost, 'whatever');
    check($ghostLocked[0] === 429 && $ghostLocked[1]['detail'] === 'account_locked', 'unknown emails lock the same (no account enumeration)');
    $db->run('UPDATE portal_login_lockouts SET locked_until=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE email_hash=?', [hash('sha256', strtolower($all['email']), true)]);
    check(portalLogin($all['email'], $all['password'])[0] === 200, 'the lock expires');
    $db->run('UPDATE portal_login_lockouts SET window_started_at=UTC_TIMESTAMP(6)-INTERVAL 20 MINUTE WHERE email_hash=?', [hash('sha256', strtolower($ghost), true)]);

    // CORS: solo origenes autorizados por superadmin, exactos; nunca en /v1.
    $origin = 'https://portal-' . substr(Util::uuid(), 0, 8) . '.example.test';
    check(adminRequest($platform, 'POST', '/admin/portal-origins', ['origin' => 'https://*.example.test'])[0] === 422, 'wildcard origins rejected');
    check(adminRequest($platform, 'POST', '/admin/portal-origins', ['origin' => 'http://evil.example.test'])[0] === 422, 'plain http origins rejected');
    $created = expect(adminRequest($platform, 'POST', '/admin/portal-origins', ['origin' => strtoupper($origin)]), 201, 'add origin');
    check($created['origin'] === $origin, 'origin normalized');
    check(adminRequest($platform, 'POST', '/admin/portal-origins', ['origin' => $origin])[0] === 409, 'duplicate origin');
    check(in_array($origin, array_column(expect(adminRequest($platform, 'GET', '/admin/portal-origins'), 200, 'list origins')['data'], 'origin'), true), 'origin listed');
    check(adminRequest($all, 'GET', '/admin/portal-origins')[0] === 403, 'origins are platform-only');
    $allowed = portalRequest('GET', '/me', null, $p['access_token'], ['origin' => $origin]);
    check($allowed[0] === 200 && ($allowed[2]['access-control-allow-origin'] ?? '') === $origin && ($allowed[2]['vary'] ?? '') === 'Origin', 'authorized origin gets CORS');
    $denied = portalRequest('GET', '/me', null, $p['access_token'], ['origin' => 'https://otro.example.test']);
    check($denied[0] === 200 && !isset($denied[2]['access-control-allow-origin']), 'other origins get no CORS');
    check(portalRequest('GET', '/me', null, null, ['origin' => $origin])[2]['access-control-allow-origin'] === $origin, 'errors carry CORS for authorized origins');
    $pre = portalRequest('OPTIONS', '/users', null, null, ['origin' => $origin, 'access-control-request-method' => 'GET', 'access-control-request-headers' => 'authorization']);
    check($pre[0] === 204 && $pre[2]['access-control-allow-origin'] === $origin && str_contains($pre[2]['access-control-allow-methods'], 'POST') && str_contains($pre[2]['access-control-allow-headers'], 'Authorization'), 'preflight answered');
    check(!isset(portalRequest('OPTIONS', '/users', null, null, ['origin' => 'https://otro.example.test'])[2]['access-control-allow-origin']), 'preflight from other origins gets no CORS');
    check(!isset(request('GET', '/me/access', null, null, null, null, null, ['origin' => $origin])[2]['access-control-allow-origin']), 'never CORS on /v1');
    check(adminRequest($platform, 'DELETE', '/admin/portal-origins/' . $created['id'])[0] === 204, 'remove origin');
    check(!isset(portalRequest('GET', '/me', null, $p['access_token'], ['origin' => $origin])[2]['access-control-allow-origin']), 'removed origin loses CORS');
    echo 'PASS portal (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
