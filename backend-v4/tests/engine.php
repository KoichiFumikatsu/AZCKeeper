<?php
declare(strict_types=1);
use Keeper\{AccessScope,AdminAuth,Database,Portal,Util,Validator};

// Motor (fase 1, plan 2026-11-25): lecturas de varias empresas, alcance y entrega de una persona, y como cuenta cada ventana.
function engineContractTests(): void
{
    $before = $GLOBALS['checks'];
    $v = new Validator(); $marked = [];
    foreach ($v->contract['paths'] as $path => $ops) {
        foreach ($ops as $method => $op) { if (is_array($op) && ($op['x-multi-tenant'] ?? false)) { $marked[$op['operationId']] = [$method, $path]; } }
    }
    check(isset($marked['getSupervisorOverview']), 'Supervisor is multi tenant by mark, not by name');
    foreach ($marked as $op => [$method, $path]) {
        check($method === 'get', "$op: a multi tenant operation only reads");
        if (str_starts_with($path, '/engine/')) {
            $o = $v->contract['paths'][$path]['get'];
            check(($o['x-platform-only'] ?? false) === true && $o['security'] === [['adminSession' => []]] && !Portal::allowed('GET', $path), "$op: platform only, never by the Portal");
        }
    }
    echo 'PASS engine contract (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function engineTests(Database $db): void
{
    engineContractTests();
}
