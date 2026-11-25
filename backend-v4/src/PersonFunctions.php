<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Alcance de una persona (motor, ficha): que funciones tiene, si funcionan, quien lo decide y por que. Solo lectura. El
 * orden es siempre el mismo: contrato del cliente, plan, monitoreo, equipo y, al final, lo que dice la funcion misma.
 * reason es un codigo cerrado; el texto lo pone la pantalla.
 */
final class PersonFunctions
{
    /** Funciones que muestra la ficha, en su orden. */
    public const SHOWN = ['productividad', 'sitios', 'presencia', 'puertas', 'ausencias', 'ubicacion', 'web', 'usb', 'descargas', 'instalaciones', 'endurecimiento', 'comandos', 'borrado', 'cumplimiento'];
    /** Llegan de otro sistema: no dependen del equipo ni de que se monitoree a la persona. */
    private const WITHOUT_DEVICE = ['puertas', 'ausencias'];
    private const CONTROLS = ['web' => 'web', 'usb' => 'usb', 'descargas' => 'downloads', 'instalaciones' => 'installs'];

    public function __construct(private Database $db, private array $c, private AdminAccess $access) {}

    public function dispatch(string $id): array
    {
        $u = $this->access->user($id); $tenant = $this->c['tenant_id']; $f = $this->facts($u);
        $functions = [];
        foreach (self::SHOWN as $code) {
            [$state, $by, $reason, $detail] = $this->gate($code, $f) ?? $this->own($code, $f);
            $functions[] = ['code' => $code, 'name' => Features::CATALOG[$code]['name'], 'state' => $state, 'decided_by' => $by, 'reason' => $reason, 'detail' => (object) array_filter($detail, static fn ($v): bool => $v !== null)];
        }
        $boss = $u['reports_to_user_id'] === null ? null : $this->db->one('SELECT id,display_name FROM users WHERE tenant_id=? AND id=?', [$tenant, $u['reports_to_user_id']]);
        return AdminApi::response(['user_id' => Util::id($id), 'plan' => $f['plan'] === null ? null : ['id' => Util::id($f['plan']['id']), 'name' => $f['plan']['name']], 'monitoring' => $f['monitoring'],
            'employment_status' => $u['employment_status'], 'boss' => $boss ? ['id' => Util::id($boss['id']), 'name' => $boss['display_name']] : null,
            'schedule' => $this->schedule($u), 'functions' => $functions], 200, ['Cache-Control' => 'no-store']);
    }

    private function facts(array $u): array
    {
        $tenant = $this->c['tenant_id']; $plan = PersonPlans::effectivePlan($this->db, $tenant, $u['id']);
        $device = $this->db->one("SELECT id,last_seen_at FROM devices WHERE tenant_id=? AND user_id=? AND status='active' ORDER BY last_seen_at IS NULL,last_seen_at DESC,id LIMIT 1", [$tenant, $u['id']]) ?: null;
        $report = $device === null ? null : $this->db->one('SELECT controls FROM security_reports WHERE tenant_id=? AND device_id=? ORDER BY observed_at DESC,event_id DESC LIMIT 1', [$tenant, $device['id']]);
        $midnight = Util::sqlTime((new \DateTimeImmutable('today', new \DateTimeZone($this->c['timezone'])))->format('c'));
        return ['contracted' => Features::enabled($this->db, $tenant), 'plan' => $plan === null ? null : ($this->db->one('SELECT id,name FROM person_plans WHERE tenant_id=? AND id=?', [Util::bin(AdminAuth::PLATFORM), $plan]) ?: null),
            'functions' => PersonPlans::functions($this->db, $tenant, $u['id']), 'monitoring' => RoleRules::monitoring($this->db, $u), 'device' => $device,
            'sending' => $device !== null && $device['last_seen_at'] !== null && $device['last_seen_at'] >= $midnight,
            'controls' => array_column(json_decode($report['controls'] ?? '[]', true, 64, JSON_THROW_ON_ERROR), null, 'control_id'),
            'rules' => $this->rules($u['id']),
            'hardening' => $device === null ? null : ($this->db->one('SELECT state,last_step FROM device_hardening_status WHERE tenant_id=? AND device_id=?', [$tenant, $device['id']]) ?: null),
            'door' => $this->db->one("SELECT MAX(occurred_at) v FROM check_ins WHERE tenant_id=? AND user_id=? AND source='door'", [$tenant, $u['id']])['v'],
            'absences' => (bool) $this->db->one('SELECT 1 x FROM absences WHERE tenant_id=? LIMIT 1', [$tenant])];
    }

    /** Reglas que le aplican hoy (la misma lectura de la pestaña «Reglas»); null si no se pueden resolver. */
    private function rules(string $user): ?array
    {
        try { return json_decode((new EffectiveRules($this->db, $this->c, $this->access))->dispatch('getUserRules', $user)['json'], true, 64, JSON_THROW_ON_ERROR); }
        catch (ApiError $e) { if ($e->status !== 409) { throw $e; } return null; }
    }

    /** Lo que corta antes de mirar la funcion: contrato, plan, monitoreo y falta de equipo, en ese orden. */
    private function gate(string $code, array $f): ?array
    {
        if (!in_array($code, $f['contracted'], true)) { return ['inactive', 'client', 'not_contracted', []]; }
        if (Features::CATALOG[$code]['level'] === 'person' && !in_array($code, $f['functions'], true)) { return ['inactive', 'plan', 'not_in_plan', ['plan_name' => $f['plan']['name'] ?? null]]; }
        if (in_array($code, self::WITHOUT_DEVICE, true)) { return null; }
        if ($f['monitoring'] === 'excluded') { return ['inactive', 'person', 'not_monitored', []]; }
        return $f['device'] === null ? ['inactive', 'agent', 'no_device', []] : null;
    }

    private function own(string $code, array $f): array
    {
        return match ($code) {
            'productividad', 'sitios', 'presencia', 'cumplimiento' => $f['sending'] ? ['working', 'plan', 'ok', []]
                : ['partial', 'agent', 'silent', ['last_at' => $f['device']['last_seen_at'] === null ? null : Util::time($f['device']['last_seen_at'])]],
            'comandos', 'borrado' => ['working', 'plan', 'ok', []],
            'puertas' => $f['door'] === null ? ['partial', 'source', 'no_pass', []] : ['working', 'source', 'ok', ['last_at' => Util::time($f['door'])]],
            'ausencias' => $f['absences'] ? ['working', 'source', 'ok', []] : ['failing', 'source', 'none_received', []],
            'ubicacion' => $this->location($f),
            'endurecimiento' => $this->hardening($f),
            default => $this->control(self::CONTROLS[$code], $f),
        };
    }

    /** La regla que bloquea dice quien lo decidio; el ultimo reporte del agente dice si se cumple. */
    private function control(string $key, array $f): array
    {
        $def = ProtectionSummary::CONTROLS[$key];
        if ($f['rules'] === null) { return ['partial', 'nobody', 'rules_unresolved', []]; }
        $mine = array_values(array_filter($f['rules']['entries'], static fn (array $e): bool => $e['kind'] === $def['rule']));
        $blocks = array_values(array_filter($mine, static fn (array $e): bool => $e['effect'] !== 'allow'));
        if ($blocks === []) { return ['inactive', 'nobody', 'no_rule', []]; }
        // La decision mas cercana a la persona entre las que bloquean (persona y equipo mandan sobre area, sede y empresa).
        usort($blocks, static fn (array $a, array $b): int => (PolicyComposer::SCOPES[$b['winners'][0]['scope']] ?? 0) <=> (PolicyComposer::SCOPES[$a['winners'][0]['scope']] ?? 0));
        $w = $blocks[0]['winners'][0];
        $detail = ['rule_scope' => $w['scope'], 'rule_target' => $w['target_name'], 'blocked' => count($blocks), 'allowed' => count($mine) - count($blocks)];
        $control = $f['controls'][$def['agent']] ?? null; $state = $control['state'] ?? null; $code = $control['error_code'] ?? null;
        if ($state === 'failed' || $state === 'unsupported') { return ['failing', 'windows', "control_$state", $detail]; }
        if ($state === 'unknown' && $code === 'audit_not_blocking') { return ['partial', 'keeper', 'only_warns', $detail]; }
        if ($state !== 'applied') { return ['partial', 'agent', 'no_report', $detail]; }
        foreach ($f['rules']['devices'] as $d) { if ($d['device_id'] === Util::id($f['device']['id']) && !$d['up_to_date']) { return ['partial', 'agent', 'rule_pending', $detail]; } }
        return ['working', 'rule', 'applied', $detail];
    }

    private function location(array $f): array
    {
        if (!isset($f['controls']['Location'])) { return ['inactive', 'agent', $f['controls'] === [] ? 'no_report' : 'agent_old', []]; }
        if (!($f['rules']['location_tracking'] ?? false)) { return ['inactive', 'nobody', 'no_rule', []]; }
        return ($f['controls']['Location']['state'] ?? null) === 'applied' ? ['working', 'rule', 'applied', []] : ['partial', 'agent', 'rule_pending', []];
    }

    private function hardening(array $f): array
    {
        $h = $f['hardening']; $step = self::step($h['last_step'] ?? null); $code = $f['controls']['LocalAccountHardening']['error_code'] ?? null;
        return match ($h['state'] ?? 'none') {
            'hardened' => $code === 'pending_logoff' ? ['partial', 'person', 'pending_logoff', ['last_step' => $step]] : ['working', 'admin', 'done', ['last_step' => $step]],
            'recovery_required' => ['failing', 'windows', 'recovery_required', ['last_step' => $step]],
            'pending' => ['partial', 'admin', 'in_progress', ['last_step' => $step]],
            default => ['inactive', 'admin', 'waiting_order', ['last_step' => $step]],
        };
    }

    /** El agente reporta el paso como texto («step_7»); sin numero, null. */
    public static function step(?string $step): ?int { return $step !== null && preg_match('/(\d+)$/', $step, $m) ? (int) $m[1] : null; }

    /** Horario efectivo (el de la persona o, si es provisional, el predeterminado), margen de llegada y calendario de festivos. */
    private function schedule(array $u): ?array
    {
        $tenant = $this->c['tenant_id']; $id = $u['schedule_id'];
        if ($id === null || Placeholders::is($this->db, $tenant, $id, 'schedule_id')) { $id = $this->db->one('SELECT default_schedule_id FROM tenants WHERE tenant_id=?', [$tenant])['default_schedule_id'] ?? $id; }
        $s = $id === null ? null : $this->db->one('SELECT * FROM schedules WHERE tenant_id=? AND id=?', [$tenant, $id]);
        if (!$s) { return null; }
        $hm = static fn (?string $v): ?string => $v === null ? null : substr($v, 0, 5);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->c['timezone'])))->format('Y-m-d');
        $margin = $this->db->one('SELECT minutes FROM punctuality_margins WHERE tenant_id=? AND from_day<=? ORDER BY from_day DESC LIMIT 1', [$tenant, $today]);
        $any = $margin || $this->db->one('SELECT 1 x FROM punctuality_margins WHERE tenant_id=? LIMIT 1', [$tenant]);
        $calendar = $this->db->one('SELECT hc.name FROM (SELECT tenant_id,id user_id,site_id FROM users WHERE tenant_id=? AND id=?) a JOIN holiday_calendars hc ON hc.tenant_id=a.tenant_id AND hc.id=' . HolidayCalendars::effective('a'), [$tenant, $u['id']]);
        return ['id' => Util::id($s['id']), 'name' => $s['name'], 'timezone' => $s['timezone'], 'days' => array_map('intval', array_column($this->db->run('SELECT weekday FROM schedule_days WHERE tenant_id=? AND schedule_id=? ORDER BY weekday', [$tenant, $id])->fetchAll(), 'weekday')),
            'start_local' => $hm($s['start_local']), 'end_local' => $hm($s['end_local']), 'lunch_start_local' => $hm($s['lunch_start_local']), 'lunch_end_local' => $hm($s['lunch_end_local']),
            'margin_minutes' => $margin ? (int) $margin['minutes'] : ($any ? null : 15), 'holiday_calendar' => $calendar['name'] ?? null];
    }
}
