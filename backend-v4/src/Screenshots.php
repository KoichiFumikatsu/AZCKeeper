<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Pantallazos (decisiones de Koichi 2026-11-27, plan docs/superpowers/plans/2026-11-27-pantallazos.md). El agente sube
 * un JPEG por monitor y captura (POST /client/screenshots); los datos van en la consulta, que la firma cubre. Se guardan
 * tantos dias como minutos tiene el intervalo. Solo de personas con la funcion pantallazos.
 */
final class Screenshots
{
    /** Una captura mas vieja que esto no se acepta (el agente guarda como mucho 128 MiB en su cola). */
    public const MAX_AGE_DAYS = 30;

    public function __construct(private Database $db) {}

    public function upload(array $c, Request $r): array
    {
        $tenant = $c['tenant_id']; $device = $c['device_id'];
        $width = (int) $_GET['width']; $height = (int) $_GET['height']; $monitor = (int) $_GET['monitor']; $interval = (int) $_GET['interval'];
        $info = @getimagesizefromstring($r->raw);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG || $info[0] !== $width || $info[1] !== $height) { throw new ApiError(422, 'validation_failed', [], 'screenshot_image_mismatch'); }
        $taken = new \DateTimeImmutable($_GET['taken_at']); $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($taken > $now->modify('+5 minutes') || $taken < $now->modify('-' . self::MAX_AGE_DAYS . ' days')) { throw new ApiError(422, 'validation_failed', [], 'screenshot_taken_at'); }
        $d = $this->db->one('SELECT d.user_id,t.timezone FROM devices d JOIN tenants t ON t.tenant_id=d.tenant_id WHERE d.tenant_id=? AND d.id=?', [$tenant, $device]);
        if ($d['user_id'] === null || !in_array('pantallazos', PersonPlans::functions($this->db, $tenant, $d['user_id']), true)) { throw new ApiError(403, 'permission_denied', [], 'feature_not_contracted:pantallazos'); }
        $event = Util::bin(strtolower($_GET['event_id'])); $sha = hash('sha256', $r->raw, true);
        $old = $this->db->one('SELECT id,sha256,expires_at FROM screenshots WHERE tenant_id=? AND device_id=? AND event_id=? AND monitor=?', [$tenant, $device, $event, $monitor]);
        if ($old) {
            if (!hash_equals($old['sha256'], $sha)) { throw new ApiError(409, 'idempotency_conflict'); }
            return $this->receipt($old['id'], $event, $monitor, $old['expires_at'], 200);
        }
        $utc = $taken->setTimezone(new \DateTimeZone('UTC'));
        $day = $taken->setTimezone(new \DateTimeZone($d['timezone']))->format('Y-m-d');
        $expires = $utc->modify('+' . $interval . ' days')->format('Y-m-d H:i:s.u');
        $id = Util::bin(Util::uuid()); $store = new ScreenshotStore();
        $store->put($tenant, $id, $r->raw);
        try {
            $this->db->run('INSERT INTO screenshots (tenant_id,id,device_id,user_id,event_id,taken_at,day,monitor,width,height,quality,grayscale,interval_minutes,bytes,sha256,received_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),?)',
                [$tenant, $id, $device, $d['user_id'], $event, $utc->format('Y-m-d H:i:s.u'), $day, $monitor, $width, $height, (int) $_GET['quality'], (int) ($_GET['grayscale'] === 'true'), $interval, strlen($r->raw), $sha, $expires]);
        } catch (\Throwable $e) { $store->delete($tenant, $id); throw $e; }
        return $this->receipt($id, $event, $monitor, $expires, 201);
    }

    private function receipt(string $id, string $event, int $monitor, string $expires, int $status): array
    {
        return AdminApi::response(['id' => Util::id($id), 'event_id' => Util::id($event), 'monitor' => $monitor, 'expires_at' => Util::time($expires)], $status, ['Cache-Control' => 'no-store']);
    }
}
