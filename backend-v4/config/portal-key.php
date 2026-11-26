<?php
declare(strict_types=1);
// Llave del Portal (servidor a servidor, 2026-11-26). La corre Koichi en el servidor como el usuario keeper: el token y el
// secreto salen una vez por esta terminal y no se guardan legibles en ningun otro lado.
//   php config/portal-key.php create --tenant=<uuid> --name="Portal LawyerDesk"
//   php config/portal-key.php list --tenant=<uuid>
//   php config/portal-key.php revoke --tenant=<uuid> --id=<uuid>
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{Database,PortalKeys,Util,Validator};
$args = [];
foreach (array_slice($argv, 2) as $a) {
    if (!preg_match('/^--(tenant|name|id)=(.*)$/sD', $a, $m)) { fwrite(STDERR, "argumento desconocido: $a\n"); exit(2); }
    $args[$m[1]] = $m[2];
}
try {
    $v = new Validator(); $v->check(['type' => 'string', 'format' => 'uuid'], $args['tenant'] ?? '');
    $tenant = Util::bin(strtolower($args['tenant'])); $keys = new PortalKeys(new Database());
    switch ($argv[1] ?? '') {
        case 'create':
            $k = $keys->create($tenant, $args['name'] ?? 'Portal LawyerDesk');
            echo "Llave creada. Copia el token y el secreto en el Portal ahora: no se vuelven a mostrar.\n";
            echo 'id:      ' . $k['id'] . "\ntoken:   " . $k['token'] . "\nsecreto: " . $k['secret'] . "\nvence:   " . $k['expires_at'] . "\n";
            exit(0);
        case 'list':
            echo Util::json($keys->list($tenant)) . "\n"; exit(0);
        case 'revoke':
            $v->check(['type' => 'string', 'format' => 'uuid'], $args['id'] ?? '');
            echo $keys->revoke($tenant, Util::bin(strtolower($args['id']))) ? "revocada\n" : "no habia una llave activa con ese id\n"; exit(0);
        default:
            fwrite(STDERR, "uso: create|list|revoke --tenant=<uuid> [--name=...] [--id=<uuid>]\n"); exit(2);
    }
} catch (Throwable $e) { fwrite(STDERR, 'portal_key_failed: ' . get_class($e) . ': ' . $e->getMessage() . "\n"); exit(1); }
