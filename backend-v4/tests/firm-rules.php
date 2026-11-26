<?php
declare(strict_types=1);
use Keeper\{Database,PolicyCompiler,PolicyComposer,Util};

// Reglas y apagados por firma (fase 4, parte A, plan 2026-11-26): la firma va entre el area y la persona.

function firmRulesTests(Database $db): void
{
    firmSchemaTests($db);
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
