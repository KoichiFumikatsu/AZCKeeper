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

    /** GET /users/{id}/screenshots y GET /screenshots/{id}: con el permiso, la funcion y el alcance del que pide. */
    public function read(string $op, ?string $id, array $c, AdminAccess $access, Request $r): array
    {
        $tenant = $c['tenant_id']; $day = (string) $_GET['day'];
        if ($op === 'listUserScreenshots') {
            $u = $access->user($id);
            $rows = $this->db->run('SELECT id,taken_at,monitor,width,height,bytes FROM screenshots WHERE tenant_id=? AND user_id=? AND day=? AND expires_at>UTC_TIMESTAMP(6) ORDER BY taken_at,monitor LIMIT 500', [$tenant, $u['id'], $day])->fetchAll();
            return AdminApi::response(['user_id' => Util::id($u['id']), 'day' => $day, 'data' => array_map(static fn (array $s): array => ['id' => Util::id($s['id']), 'taken_at' => Util::time($s['taken_at']),
                'monitor' => (int) $s['monitor'], 'width' => (int) $s['width'], 'height' => (int) $s['height'], 'bytes' => (int) $s['bytes']], $rows)], 200, ['Cache-Control' => 'no-store']);
        }
        $s = $this->db->one('SELECT id,user_id,day FROM screenshots WHERE tenant_id=? AND id=? AND expires_at>UTC_TIMESTAMP(6)', [$tenant, $id]);
        if (!$s || $s['user_id'] === null || $s['day'] !== $day) { throw new ApiError(404, 'resource_not_found'); }
        $access->user($s['user_id']);
        $jpeg = (new ScreenshotStore())->get($tenant, $s['id']);
        (new Audit($this->db))->record($c, $r, 'screenshot.viewed', 'screenshot', $s['id'], ['user_id', 'day']);
        return ['status' => 200, 'json' => $jpeg, 'headers' => ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=300']];
    }

    /** GET /engine/screenshot-measures: tamanos medidos por variante y espacio guardado por persona (dias = minutos). */
    public function measures(array $c): array
    {
        $tenant = $c['tenant_id']; $from = (string) $_GET['from']; $to = (string) $_GET['to'];
        $days = (strtotime($to) - strtotime($from)) / 86400;
        if ($days < 1 || $days > 31) { throw new ApiError(422, 'invalid_range'); }
        $zone = new \DateTimeZone($this->db->one('SELECT timezone FROM tenants WHERE tenant_id=?', [$tenant])['timezone']);
        $a = Util::sqlTime((new \DateTimeImmutable($from, $zone))->format('c')); $b = Util::sqlTime((new \DateTimeImmutable($to, $zone))->format('c'));
        $rows = $this->db->run('SELECT width,quality,grayscale,interval_minutes,COUNT(*) n,COUNT(DISTINCT user_id) people,COUNT(DISTINCT user_id,DATE(taken_at)) person_days,AVG(bytes) avg_bytes,MAX(bytes) max_bytes,AVG(encode_ms) ms
            FROM screenshot_measures WHERE tenant_id=? AND taken_at>=? AND taken_at<? GROUP BY width,quality,grayscale,interval_minutes ORDER BY width,quality,grayscale,interval_minutes', [$tenant, $a, $b])->fetchAll();
        $out = [];
        foreach ($rows as $v) {
            $n = (int) $v['n'];
            $p95 = (int) $this->db->one('SELECT bytes FROM screenshot_measures WHERE tenant_id=? AND taken_at>=? AND taken_at<? AND width=? AND quality=? AND grayscale=? AND interval_minutes=? ORDER BY bytes LIMIT 1 OFFSET ' . (int) floor(0.95 * ($n - 1)),
                [$tenant, $a, $b, $v['width'], $v['quality'], $v['grayscale'], $v['interval_minutes']])['bytes'];
            $perDay = round($n / max(1, (int) $v['person_days']), 2); $avg = (int) round((float) $v['avg_bytes']);
            $out[] = ['width' => (int) $v['width'], 'quality' => (int) $v['quality'], 'grayscale' => (bool) $v['grayscale'], 'interval_minutes' => (int) $v['interval_minutes'], 'measures' => $n,
                'people' => (int) $v['people'], 'person_days' => (int) $v['person_days'], 'avg_bytes' => $avg, 'p95_bytes' => $p95, 'max_bytes' => (int) $v['max_bytes'], 'avg_encode_ms' => (int) round((float) $v['ms']),
                'images_per_person_day' => $perDay, 'stored_per_person_bytes' => (int) round($avg * $perDay * (int) $v['interval_minutes'])];
        }
        return AdminApi::response(['from' => $from, 'to' => $to, 'variants' => $out], 200, ['Cache-Control' => 'no-store']);
    }

    private function receipt(string $id, string $event, int $monitor, string $expires, int $status): array
    {
        return AdminApi::response(['id' => Util::id($id), 'event_id' => Util::id($event), 'monitor' => $monitor, 'expires_at' => Util::time($expires)], $status, ['Cache-Control' => 'no-store']);
    }
}
