<?php
declare(strict_types=1);
namespace Keeper;

/**
 * A nombre de quien pide el Portal con su llave (Keeper-On-Behalf: firm=|person=|boss=<uuid>, decision de Koichi
 * 2026-11-26). Decide que operaciones puede pedir y que personas ve; un pedido fuera de eso se niega (403 con motivo)
 * aunque el Portal se equivoque. Keeper no puede saber si el Portal dice la verdad sobre quien pide: lo registra.
 */
final class PortalSubject
{
    /**
     * Firma y jefe (lista aprobada 2026-11-26, sin cumplimiento, sin administracion de planes, /tenants, /features, /me ni
     * /organization). Fuera tras la revision ruta por ruta (tests/portal-keys.php): getSupervisorOverview y
     * getSupervisorPersonSummary (arman su contexto desde la sesion del panel, AdminAuth::supervisorContexts: 500 con la
     * llave) y listHolidays (exige alcance total: 403 scope_denied).
     */
    private const SHARED = ['getAdminDashboard', 'getDashboardProblems', 'listUsers', 'getUser', 'getUserActivity', 'getUserWindows', 'getUserTimeline', 'getUserDaySummary',
        'getUserEffectivePlan', 'listUserEffectivePlans', 'getPeopleReport', 'getPresenceReport', 'getProductivity', 'getAppsReport',
        'listHolidayCalendars', 'listAbsences', 'listTenantDevices', 'getDevice', 'getTenantProtection', 'listSchedules',
        'getDoorDaily', 'listDoorPasses', 'listInstallCoverage', 'getDeviceSecurity', 'listUserScreenshots', 'getScreenshot', 'getMe', 'listOrganization'];
    public const OPERATIONS = [
        'firm' => self::SHARED,
        'boss' => self::SHARED,
        // Persona: su puntaje y la tabla de su area (pedido del Portal 2026-11-30); sin ventanas, apps ni horas.
        // Persona: lo suyo, nunca su actividad (entrega 4 del Portal). Sus pasos por puerta si: dependen de su plan (funcion
        // 'puertas', por persona), que el Portal lee en effective-plan (decision de Koichi 2026-11-26).
        'person' => ['getUser', 'getUserEffectivePlan', 'listUserEffectivePlans', 'listHolidayCalendars', 'listAbsences', 'createAbsence',
            'listTenantDevices', 'getDevice', 'getDeviceSecurity', 'listSchedules', 'getDoorDaily', 'listDoorPasses', 'getMe', 'listOrganization', 'getPersonScore', 'listAreaScores'],
    ];
    /** x-permission de esas operaciones (la prueba lo compara con el contrato) + titulos de ventanas para firma y jefe (confirmado 2026-11-26). */
    public const PERMISSIONS = [
        'firm' => ['reportes.ver', 'usuarios.ver', 'festivos.ver', 'presencia.ver', 'equipos.ver', 'horarios.ver', 'organizacion.ver', 'cobertura.ver', 'pantallazos.ver', 'sesion', 'actividad.titulos_ver'],
        'boss' => ['reportes.ver', 'usuarios.ver', 'festivos.ver', 'presencia.ver', 'equipos.ver', 'horarios.ver', 'organizacion.ver', 'cobertura.ver', 'pantallazos.ver', 'sesion', 'actividad.titulos_ver'],
        'person' => ['usuarios.ver', 'reportes.ver', 'festivos.ver', 'presencia.ver', 'usuarios.editar', 'equipos.ver', 'horarios.ver', 'organizacion.ver', 'sesion'],
    ];
    /** Sin from devolverian toda la historia, tambien la de antes de entrar a la firma. */
    public const FIRM_NEEDS_DATE = ['listAbsences', 'getAdminDashboard'];

    /** @param list<string> $people ids binarios */
    private function __construct(public readonly string $kind, public readonly string $id, public readonly array $people, public readonly string $day, private readonly string $tenant) {}

    /** null: pedido sin nombre (solo sirve para /portal/v1/firms). */
    public static function resolve(Database $db, array $key, Request $r): ?self
    {
        $h = $r->header(PortalSignature::SUBJECT);
        if ($h === '') { return null; }
        if (!preg_match('/^(firm|person|boss)=([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/D', $h, $m)) { throw new ApiError(422, 'validation_failed', [], 'subject_invalid'); }
        $kind = $m[1]; $id = Util::bin($m[2]); $t = $key['tenant_id'];
        $exists = $kind === 'firm'
            ? $db->one("SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind='firm' AND deleted_at IS NULL", [$t, $id])
            : $db->one("SELECT id FROM users WHERE tenant_id=? AND id=? AND status='active'", [$t, $id]);
        if (!$exists) { throw new ApiError(403, 'permission_denied', [], 'subject_unknown'); }
        $day = self::day($key['timezone']);
        $people = match ($kind) {
            'person' => [$id],
            'boss' => array_values(array_filter(AdminAccess::teamOf($db, $t, $id), static fn (string $u): bool => $u !== $id)),
            'firm' => self::firmPeople($db, $t, $id, $day, $key['timezone']),
        };
        return new self($kind, $id, $people, $day, $t);
    }

    /** Primer dia del pedido (from, day o date, ya validados por el contrato); sin fecha, hoy en la zona de la empresa. */
    private static function day(string $zone): string
    {
        foreach (['from', 'day', 'date'] as $q) { if (isset($_GET[$q]) && is_string($_GET[$q]) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $_GET[$q])) { return $_GET[$q]; } }
        return (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d');
    }

    /**
     * Personas de la firma que ya estaban en ella el dia $day (decision 2026-11-26: la firma ve a la persona solo desde que
     * entro). Entrada = inicio del ultimo tramo seguido en esa firma (user_assignments); debe ser anterior al fin de $day.
     * Sin asignaciones, la persona no se ve.
     */
    private static function firmPeople(Database $db, string $tenant, string $firm, string $day, string $zone): array
    {
        $end = (new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone($zone)))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        return array_column($db->run("SELECT u.id FROM users u WHERE u.tenant_id=? AND u.firm_id=?
              AND (SELECT MIN(a.starts_at) FROM user_assignments a WHERE a.tenant_id=u.tenant_id AND a.user_id=u.id AND a.firm_id=u.firm_id
                     AND a.starts_at>COALESCE((SELECT MAX(x.starts_at) FROM user_assignments x WHERE x.tenant_id=u.tenant_id AND x.user_id=u.id AND x.firm_id<>u.firm_id),'1000-01-01'))<?
            ORDER BY u.id", [$tenant, $firm, $end])->fetchAll(), 'id');
    }

    /** Persona a la que apunta el pedido: {id} de /users/{id}..., el dueno del equipo de /devices/{id}..., user_id del cuerpo o del filtro. */
    public static function target(Database $db, string $tenant, Request $r): ?string
    {
        if ($r->resourceId !== null && str_starts_with($r->route, '/users/{id}')) { return Util::bin($r->resourceId); }
        if ($r->resourceId !== null && str_starts_with($r->route, '/screenshots/{id}')) { return $db->one('SELECT user_id FROM screenshots WHERE tenant_id=? AND id=?', [$tenant, Util::bin($r->resourceId)])['user_id'] ?? null; }
        if ($r->resourceId !== null && str_starts_with($r->route, '/devices/{id}')) { return $db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$tenant, Util::bin($r->resourceId)])['user_id'] ?? null; }
        if (is_object($r->body) && isset($r->body->user_id) && is_string($r->body->user_id)) { return Util::bin($r->body->user_id); }
        return isset($_GET['user_id']) && is_string($_GET['user_id']) ? Util::bin($_GET['user_id']) : null;
    }

    /** Niega lo que este nombre no puede pedir; lo demas lo filtra scope(). */
    public function check(Database $db, Request $r, ?string $target): void
    {
        $op = $r->operation['operationId'];
        if (!in_array($op, self::OPERATIONS[$this->kind], true)) { throw new ApiError(403, 'permission_denied', [], 'subject_route'); }
        if ($this->kind === 'firm' && in_array($op, self::FIRM_NEEDS_DATE, true) && !isset($_GET['from'])) { throw new ApiError(403, 'permission_denied', [], 'date_required'); }
        if ($op === 'createAbsence' && $target !== $this->id) { throw new ApiError(403, 'permission_denied', [], 'portal_self_only'); }
        $single = $r->resourceId !== null && (str_starts_with($r->route, '/users/{id}') || str_starts_with($r->route, '/devices/{id}') || str_starts_with($r->route, '/screenshots/{id}'));
        if (($single || $target !== null) && !in_array($target, $this->people, true)) {
            $inFirm = $this->kind === 'firm' && $target !== null && $db->one('SELECT id FROM users WHERE tenant_id=? AND id=? AND firm_id=?', [$this->tenant, $target, $this->id]);
            throw new ApiError(403, 'permission_denied', [], $inFirm ? 'before_firm_entry' : 'subject_scope');
        }
    }

    public function scope(): AccessScope { return new AccessScope('people', [], [], [], [], $this->people); }

    /**
     * Copia con otras personas en el alcance (tabla del area del puntaje, 2026-11-30): solo para LEER esa tabla
     * (PersonScore::area). Las rutas se siguen autorizando con el alcance de quien pide; nunca se guarda en el contexto.
     */
    public function withPeople(array $people): self { return new self($this->kind, $this->id, array_values($people), $this->day, $this->tenant); }

    /**
     * Unidades que este nombre ve en /organization (pedido del Portal 2026-11-27): la firma que pide, y la firma, la sede
     * y el area de sus personas (las de la firma desde que entraron, el equipo del jefe o la persona). Nada mas.
     * @return list<string> ids binarios
     */
    public function units(Database $db): array
    {
        $ids = $this->kind === 'firm' ? [bin2hex($this->id) => $this->id] : [];
        if ($this->people) {
            $marks = implode(',', array_fill(0, count($this->people), '?'));
            foreach ($db->run("SELECT DISTINCT firm_id,site_id,area_id FROM users WHERE tenant_id=? AND id IN ($marks)", [$this->tenant, ...$this->people])->fetchAll() as $row) {
                foreach (['firm_id', 'site_id', 'area_id'] as $column) { if ($row[$column] !== null) { $ids[bin2hex($row[$column])] = $row[$column]; } }
            }
        }
        return array_values($ids);
    }

    public function permissions(): array { return self::PERMISSIONS[$this->kind]; }
}
