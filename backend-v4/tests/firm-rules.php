<?php
declare(strict_types=1);
use Keeper\{Database,PolicyCompiler,PolicyComposer,Util};

// Reglas y apagados por firma (fase 4, parte A, plan 2026-11-26): la firma va entre el area y la persona.

function firmRulesTests(Database $db): void
{
    firmSchemaTests($db); firmComposeTests($db);
}

function firmSchemaTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $a = secondTenant($db); $t = $a['tenant_id'];
    $policy = compilerPublish($db, $t, [compilerRule('deny', ['*'], 0, 'usb')]);
    $id = Util::bin(Util::uuid());
    $db->run("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id) VALUES (?,?,?,1,'firm',?)", [$t, $id, $policy, $a['firm_id']]);
    check($db->one('SELECT scope_target FROM policy_assignments WHERE tenant_id=? AND id=?', [$t, $id])['scope_target'] === $a['firm_id'], 'a firm rule targets its firm');
    $fails = function (string $sql, array $args) use ($db): bool { try { $db->run($sql, $args); return false; } catch (\PDOException) { return true; } };
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,priority) VALUES (?,?,?,1,'firm',1)", [$t, Util::bin(Util::uuid()), $policy]), 'a firm rule needs its firm');
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id,priority) VALUES (?,?,?,1,'firm',?,2)", [$t, Util::bin(Util::uuid()), $policy, $a['site_id']]), 'a site is not a firm');
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,site_id,firm_id,priority) VALUES (?,?,?,1,'site',?,?,3)", [$t, Util::bin(Util::uuid()), $policy, $a['site_id'], $a['firm_id']]), 'a site rule carries no firm');
    check($fails("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id) VALUES (?,?,?,1,'firm',?)", [$t, Util::bin(Util::uuid()), $policy, $a['firm_id']]), 'one rule per firm and priority');
    echo 'PASS firm schema (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function firmComposeTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $rule = fn (string $effect, string $target) => (object) ['id' => Util::uuid(), 'kind' => 'web', 'effect' => $effect, 'targets' => [$target], 'schedule_id' => null, 'priority' => 0];
    $at = fn (string $scope, array $rules) => ['id' => Util::uuid(), 'scope' => $scope, 'priority' => 0, 'rules' => $rules, 'management_hosts' => []];
    $input = fn (array $a) => ['tenant_id' => Util::uuid(), 'device_id' => Util::uuid(), 'reported_version' => 0, 'functions' => ['web'], 'assignments' => $a, 'work_schedule' => null, 'rule_schedules' => []];
    $doc = PolicyComposer::compose($input([$at('area', [$rule('allow', 'youtube.com')]), $at('firm', [$rule('deny', 'youtube.com'), $rule('deny', 'facebook.com')]), $at('user', [$rule('allow', 'facebook.com')])]), $prov, $explain);
    $by = []; foreach ($explain['entries'] as $e) { $by[$e['kind'] . ':' . $e['target']] = $e; } $c = $explain['candidates'];
    check($c[$by['web:youtube.com']['winners'][0]]['level'] === 'firm' && $c[$by['web:facebook.com']['winners'][0]]['level'] === 'user', 'the firm beats the area and loses to the person');
    check(array_column($doc->rules, 'targets') === [['youtube.com']], 'only the firm block reaches the device');
    check(!in_array('firm', array_column($doc->composition, 'level'), true), 'agents up to 4.0.30 never see a firm level ' . json_encode(array_column($doc->composition, 'level')));
    // Con la base: la regla de la firma llega a quien esta en ella y no a otra firma.
    $a = secondTenant($db); $t = $a['tenant_id'];
    $mine = secondTenantMember($db, $a); $other = Util::bin(Util::uuid());
    $db->run("INSERT INTO org_units (tenant_id,id,kind,name) VALUES (?,?,'firm','Otra firma')", [$t, $other]);
    $theirs = secondTenantMember($db, $a);
    $db->run('UPDATE users SET firm_id=? WHERE tenant_id=? AND id=?', [$other, $t, $theirs['id']]);
    $p = compilerPublish($db, $t, [compilerRule('deny', ['*'], 0, 'usb')]);
    $db->run("INSERT INTO policy_assignments (tenant_id,id,policy_id,policy_version,scope,firm_id) VALUES (?,?,?,1,'firm',?)", [$t, Util::bin(Util::uuid()), $p, $a['firm_id']]);
    $kinds = fn (array $u) => array_column(compilerDocument($db, (new PolicyCompiler($db))->recompile(Util::id($u['device']), Util::id($t)))->rules, 'kind');
    check(in_array('usb', $kinds($mine), true), 'a person of the firm gets the firm rule');
    check(!in_array('usb', $kinds($theirs), true), 'a person of another firm does not');
    echo 'PASS firm compose (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Persona nueva de la empresa de $a, en su misma firma, con un equipo activo. Devuelve su fila de users mas 'device'. */
function secondTenantMember(Database $db, array $a): array
{
    $u = adminMember($db, $a); $device = Util::bin(Util::uuid());
    $db->run("INSERT INTO devices (tenant_id,id,user_id,hostname,agent_version,os_edition,cpu,ram_bytes,capabilities,last_seen_at) VALUES (?,?,?,?,'4.0.30','test','test',1024,'[]',UTC_TIMESTAMP(6))", [$a['tenant_id'], $device, $u['id'], 'PC-' . substr(Util::id($device), 0, 8)]);
    return $u + ['device' => $device];
}
