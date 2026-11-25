<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Que se entrega al Portal (/portal/v1) de una persona, dato por dato (motor, ficha). Solo lectura. La ruta de cada fila es
 * la de la lista blanca del Portal (Portal::ROUTES); una fila sin ruta no se entrega.
 */
final class PersonDelivery
{
    /** Codigo, ruta del Portal (null: no existe) y de que depende. */
    private const ROWS = [
        ['activity', '/users/{id}/activity', 'device_data'], ['day', '/users/{id}/day-summary', 'device_data'], ['windows', '/users/{id}/windows', 'device_data'],
        ['timeline', '/users/{id}/timeline', 'device_data'], ['presence', '/reports/presence', 'device_data'], ['device', '/devices/{id}', 'device'],
        ['security', '/devices/{id}/security', 'security'], ['doors', '/doors/passes', 'door'], ['absences', '/absences', 'absence'],
        ['plan', '/users/{id}/effective-plan', 'always'], ['location', null, 'closed'], ['agent_log', null, 'closed'], ['returns', null, 'closed'],
    ];

    public function __construct(private Database $db, private array $c, private AdminAccess $access) {}

    public function dispatch(string $id): array
    {
        $this->access->user($id); $f = $this->facts($id); $data = [];
        foreach (self::ROWS as [$code, $route, $kind]) {
            [$state, $reason, $at] = self::state($kind, $f);
            $data[] = ['code' => $code, 'route' => $state === 'not_delivered' ? null : $route, 'state' => $state, 'reason' => $reason, 'at' => $at === null ? null : Util::time($at)];
        }
        return AdminApi::response(['user_id' => Util::id($id), 'data' => $data], 200, ['Cache-Control' => 'no-store']);
    }

    private function facts(string $id): array
    {
        $tenant = $this->c['tenant_id'];
        $device = $this->db->one("SELECT id,last_seen_at FROM devices WHERE tenant_id=? AND user_id=? AND status='active' ORDER BY last_seen_at IS NULL,last_seen_at DESC,id LIMIT 1", [$tenant, $id]) ?: null;
        $midnight = Util::sqlTime((new \DateTimeImmutable('today', new \DateTimeZone($this->c['timezone'])))->format('c'));
        return ['device' => $device !== null, 'seen' => $device['last_seen_at'] ?? null, 'sending' => ($device['last_seen_at'] ?? '') >= $midnight,
            'report' => $device === null ? null : $this->db->one('SELECT MAX(observed_at) v FROM security_reports WHERE tenant_id=? AND device_id=?', [$tenant, $device['id']])['v'],
            'door' => $this->db->one("SELECT MAX(occurred_at) v FROM check_ins WHERE tenant_id=? AND user_id=? AND source='door'", [$tenant, $id])['v'],
            'absences' => (bool) $this->db->one('SELECT 1 x FROM absences WHERE tenant_id=? LIMIT 1', [$tenant])];
    }

    /** @return array{0:string,1:string,2:?string} estado, motivo e instante del ultimo dato */
    private static function state(string $kind, array $f): array
    {
        return match ($kind) {
            'always' => ['delivered', 'now', null],
            'closed' => ['not_delivered', 'no_route', null],
            'device_data' => !$f['device'] ? ['no_data', 'no_device', null] : ($f['sending'] ? ['delivered', 'every_10_min', $f['seen']] : ['no_data', 'silent', $f['seen']]),
            'device' => !$f['device'] ? ['not_delivered', 'no_device', null] : ['delivered', 'now', $f['seen']],
            'security' => $f['report'] !== null ? ['delivered', 'hourly', $f['report']] : ['no_data', $f['device'] ? 'no_report' : 'no_device', null],
            'door' => $f['door'] === null ? ['no_data', 'no_pass', null] : ['delivered', 'every_10_min', $f['door']],
            'absence' => $f['absences'] ? ['delivered', 'now', null] : ['missing', 'none_received', null],
        };
    }
}
