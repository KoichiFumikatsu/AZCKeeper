<?php
declare(strict_types=1);
namespace Keeper;

final class Ingest
{
    public function __construct(private Database $db, private array $c, private Request $r) {}
    public static function ack(string $id, string $status = 'accepted', ?string $code = null): array
    {
        $a = ['event_id' => $id, 'status' => $status, 'retryable' => false];
        if ($code !== null) { $a['code'] = $code; }
        return $a;
    }
    public static function unique(array $events, string $field = 'event_id'): void
    {
        $ids = [];
        foreach ($events as $event) {
            $id = strtolower($event->$field);
            if (isset($ids[$id])) { throw new ApiError(422, 'validation_failed'); }
            $ids[$id] = true;
        }
    }
    /** Medicion del modo medir de pantallazos (2026-11-27): solo tamanos, nunca la imagen. Sin la funcion: se confirma y se descarta. */
    public function screenshotMeasure(object $m): array
    {
        $tenant = $this->c['tenant_id']; $device = $this->c['device_id']; $id = Util::bin($m->event_id);
        if ($this->db->one('SELECT id FROM screenshot_measures WHERE tenant_id=? AND device_id=? AND event_id=? LIMIT 1', [$tenant, $device, $id])) { return self::ack($m->event_id, 'duplicate'); }
        if ($m->width < 640 || $m->width > 1920 || $m->quality < 30 || $m->quality > 90 || $m->monitor > 15 || !in_array($m->interval_minutes, [10, 15, 30], true)) { throw new ApiError(422, 'validation_failed'); }
        $at = strtotime($m->taken_at);
        if ($at === false || $at > time() + 300 || $at < time() - Screenshots::MAX_AGE_DAYS * 86400) { throw new ApiError(422, 'invalid_range'); }
        $user = $this->db->one('SELECT user_id FROM devices WHERE tenant_id=? AND id=?', [$tenant, $device])['user_id'] ?? null;
        if ($user === null || !in_array('pantallazos', PersonPlans::functions($this->db, $tenant, $user), true)) { return self::ack($m->event_id); }
        $this->db->run('INSERT INTO screenshot_measures (tenant_id,id,device_id,user_id,event_id,taken_at,monitor,source_width,source_height,width,quality,grayscale,bytes,encode_ms,interval_minutes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$tenant, Util::bin(Util::uuid()), $device, $user, $id, Util::sqlTime($m->taken_at), $m->monitor, $m->source_width, $m->source_height, $m->width, $m->quality, (int) $m->grayscale, $m->bytes, $m->encode_ms, $m->interval_minutes]);
        return self::ack($m->event_id);
    }
    public function partial(object $e, callable $fn, string $field = 'event_id'): array
    {
        $this->db->run('SAVEPOINT ingest_event');
        try { $ack = $fn(); $this->db->run('RELEASE SAVEPOINT ingest_event'); return $ack; }
        catch (ApiError $error) {
            if ($error->status >= 500) { throw $error; }
            $this->db->run('ROLLBACK TO SAVEPOINT ingest_event');
            $this->db->run('RELEASE SAVEPOINT ingest_event');
            return self::ack($e->$field, 'rejected', $error->errorCode);
        }
    }
    private function args(string $id): array { return [$this->c['tenant_id'], $this->c['device_id'], Util::bin($id)]; }
    private function duplicate(string $table, object $e, string $field = 'event_id'): ?array
    {
        $row = $this->db->one("SELECT body_hash FROM $table WHERE tenant_id=? AND device_id=? AND $field=?", $this->args($e->$field));
        if (!$row) { return null; }
        $same = hash_equals($row['body_hash'], Util::hash($e));
        return self::ack($e->$field, $same ? 'duplicate' : 'rejected', $same ? null : 'event_conflict');
    }
    private function write(string $sql, array $args, string $conflict = 'event_conflict'): void
    {
        try { $this->db->run($sql, $args); }
        catch (\PDOException $error) {
            if ($error->getCode() !== '23000' || (int) ($error->errorInfo[1] ?? 0) !== 1062) { throw $error; }
            throw new ApiError(409, $conflict);
        }
    }
    private function range(string $at): void
    {
        if (strtotime($at) > time() + 300) { throw new ApiError(422, 'invalid_range'); }
    }
    /** Dias a recalcular de este request => cuantos episodios los tocan; se escriben juntos en flushDays(). */
    private array $days = [];
    private function markDays(string $start, string $end): void
    {
        $tz = new \DateTimeZone($this->c['timezone']);
        $a = (new \DateTimeImmutable($start))->setTimezone($tz)->setTime(0, 0);
        $b = (new \DateTimeImmutable($end))->modify('-1 microsecond')->setTimezone($tz)->format('Y-m-d');
        do {
            $this->days[$a->format('Y-m-d')] = ($this->days[$a->format('Y-m-d')] ?? 0) + 1;
            $a = $a->modify('+1 day');
        } while ($a->format('Y-m-d') <= $b);
    }
    /**
     * Marca los dias pendientes del request en UNA sentencia, ordenada por dia, al final de la transaccion del envio: asi
     * la fila de rollup_days (la que pide el calculo de productividad al cerrar un dia) queda tomada lo minimo
     * (2026-10-19, deadlocks). input_revision sube lo mismo que antes: uno por episodio que toca el dia.
     */
    public function flushDays(): void
    {
        if ($this->days === []) { return; }
        ksort($this->days, SORT_STRING);
        $args = [];
        foreach ($this->days as $day => $count) { array_push($args, $this->c['tenant_id'], (string) $day, $count); }
        $this->db->run('INSERT INTO rollup_days (tenant_id,day,dirty,input_revision) VALUES ' . implode(',', array_fill(0, count($this->days), '(?,?,TRUE,?)'))
            . ' ON DUPLICATE KEY UPDATE dirty=TRUE,input_revision=input_revision+VALUES(input_revision),finalized_at=NULL', $args);
        $this->days = [];
    }
    private ?array $functions = null;
    /** Funciones de la persona duena del equipo (cliente compro y plan incluye), una vez por request. */
    private function functions(): array
    {
        return $this->functions ??= PersonPlans::functions($this->db, $this->c['tenant_id'], $this->c['user_id']);
    }
    public const BROWSERS = ['chrome', 'msedge', 'firefox', 'brave', 'opera', 'vivaldi', 'iexplore'];
    /**
     * Valor reservado de episodes.site: pagina con titulo que ningun sitio reconoce (decision del dueno 2026-11-24). Cuenta
     * como su navegador hasta que el agente lea el dominio (ProductivityWorker, decision del dueno 2026-11-25) y nadie la puede
     * clasificar aparte (AppClassification). Sin la funcion sitios, o sin pagina en el titulo, site sigue NULL.
     */
    public const UNKNOWN_SITE = 'Página sin reconocer';
    // Nombre del navegador al final del titulo. Edge agrega las otras pestanas y el perfil («Personal: Microsoft Edge» en
    // español, «Profile 1 - Microsoft Edge» en ingles), y pone un U+200B antes de «Edge». Tras «y N paginas mas» lo que sigue
    // es el perfil, con cualquier nombre; sin eso, entre guiones solo se quitan los nombres que pone Edge (2026-11-25).
    private const BROWSER_SUFFIX = '/(?:(?:\s+(?:y\s+\d+\s+páginas?\s+más|and\s+\d+\s+more\s+pages?)(?:\s+[-–—]\s+(?:(?!\s[-–—]\s).)+)?'
        . '|\s+[-–—]\s+(?:Personal|Work|Trabajo|(?:Profile|Perfil)\s+\d+|\[InPrivate\]))?(?:^|\s)\s*[-–—]\s+|^\s*)(?:(?:(?!\s[-–—]\s).)+:\s+)?Microsoft[\s\x{200B}]+Edge[\s\x{200B}]*$'
        . '|(?:(?:^|\s)\s*[-–—]\s+|^\s*)(?:Google\s+Chrome(?:\s+\((?:Incógnito|Incognito)\))?|(?:Navegación\s+privada\s+de\s+)?Mozilla\s+Firefox(?:\s+Private\s+Browsing)?|Opera|Brave|Vivaldi|Internet\s+Explorer)\s*$/ui';
    /** Titulo de la pagina: el de la ventana sin el nombre del navegador (solo como sufijo, una vez). Vacio si no hay pagina. */
    public static function pageTitle(?string $title): string
    {
        $page = preg_replace(self::BROWSER_SUFFIX, '', $title ?? '', 1) ?? $title;
        return preg_replace('/^[\s\x{200B}]+|[\s\x{200B}]+$/u', '', $page) ?? trim($page);
    }
    /** Nombre de la pagina: ultimo segmento del titulo sin navegador, separado por « - », « | », « – » o « — ». */
    public static function pageName(string $page): string
    {
        $parts = array_filter(array_map('trim', preg_split('/\s[-–—|]\s/u', $page) ?: [$page]), static fn (string $p): bool => $p !== '');
        return $parts === [] ? '' : end($parts);
    }
    private ?array $sites = null;
    /**
     * Sitio del navegador reconocido por el titulo de la pagina (p. ej. "Facebook"), para clasificar productividad
     * (decision 2026-10-01). Patrones mas largos primero. Sin el nombre del navegador: «Google Chrome» hacia que casi toda
     * ventana de Chrome fuera el sitio «Google» (2026-11-24).
     */
    private function site(string $process, ?string $title): ?string
    {
        if (!in_array(strtolower(preg_replace('/\.exe$/i', '', $process)), self::BROWSERS, true) || ($page = self::pageTitle($title)) === '') { return null; }
        $this->sites ??= $this->db->run('SELECT name,pattern FROM app_sites WHERE active=TRUE AND tenant_id IN (?,?) ORDER BY tenant_id=? DESC,CHAR_LENGTH(pattern) DESC', [$this->c['tenant_id'], Util::bin('00000000-0000-4000-8000-000000000001'), $this->c['tenant_id']])->fetchAll();
        foreach ($this->sites as $site) { if (mb_stripos($page, $site['pattern']) !== false) { return $site['name']; } }
        return self::UNKNOWN_SITE;
    }
    public function episode(object $e): array
    {
        if ($ack = $this->duplicate('episode_ingest_keys', $e)) { return $ack; }
        $a = new \DateTimeImmutable($e->started_at); $b = new \DateTimeImmutable($e->ended_at);
        $seconds = (float) $b->format('U.u') - (float) $a->format('U.u');
        if ($seconds <= 0 || $seconds > 86400 || $e->active_seconds + $e->idle_seconds > floor($seconds) || ($e->call_seconds??0)>$e->active_seconds) { throw new ApiError(422, 'invalid_range'); }
        $this->range($e->ended_at);
        $settings = $this->db->one('SELECT late_arrival_days FROM retention_settings WHERE tenant_id=? LOCK IN SHARE MODE', [$this->c['tenant_id']]);
        if (!$settings) { throw new ApiError(503, 'temporarily_unavailable'); }
        if ($a->getTimestamp() < time() - (int) $settings['late_arrival_days'] * 86400) { throw new ApiError(422, 'event_too_old'); }
        $start = Util::sqlTime($e->started_at); $end = Util::sqlTime($e->ended_at);
        // Agentes <= 4.0.13 podian repetir el mismo episodio con ids nuevos (ventana contada varias veces tras una pausa
        // del contador de actividad). Un episodio identico del mismo equipo se confirma sin guardarlo otra vez.
        if ($this->db->one('SELECT 1 FROM episodes WHERE tenant_id=? AND device_id=? AND started_at=? AND ended_at=? AND process_name=? LIMIT 1', [$this->c['tenant_id'], $this->c['device_id'], $start, $end, $e->process_name])) { return self::ack($e->event_id, 'duplicate'); }
        if ($start < $this->c['assignment_start'] || ($this->c['assignment_end'] !== null && $end > $this->c['assignment_end'])) { throw new ApiError(422, 'assignment_conflict'); }
        $assignment = $this->db->one('SELECT a.id,s.timezone FROM user_assignments a JOIN schedules s ON s.tenant_id=a.tenant_id AND s.id=a.schedule_id WHERE a.tenant_id=? AND a.user_id=? AND a.starts_at<=? AND (a.ends_at IS NULL OR a.ends_at>=?) LOCK IN SHARE MODE', [$this->c['tenant_id'], $this->c['user_id'], $start, $end]);
        if (!$assignment) { throw new ApiError(422, 'assignment_conflict'); }
        // Sin productividad ni cumplimiento (doble empleo usa los episodios guardados) no se guarda el episodio, pero se acusa como aceptado para que el agente no reintente.
        if (!array_intersect(['productividad', 'cumplimiento'], $this->functions())) { return self::ack($e->event_id); }
        // El sitio y el titulo solo se guardan si la persona tiene "Sitios web visitados" (titulo: decision del dueno
        // 2026-11-17, como el Keeper anterior). Titulo tal cual lo envia el agente: la columna admite lo mismo que el
        // contrato (1024 caracteres, 0073), asi que nunca se rechaza ni se recorta por largo.
        $sites = in_array('sitios', $this->functions(), true);
        $site = $sites ? $this->site($e->process_name, $e->window_title ?? null) : null;
        $title = $sites ? ($e->window_title ?? null) : null;
        // The episode trigger writes the global dedupe ledger atomically with the raw event.
        $this->write('INSERT INTO episodes (tenant_id,device_id,event_id,user_id,device_assignment_id,user_assignment_id,event_date,started_at,ended_at,process_name,site,window_title,active_seconds,idle_seconds,call_seconds,time_category,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [...$this->args($e->event_id), $this->c['user_id'], $this->c['assignment_id'], $assignment['id'], substr($start, 0, 10), $start, $end, $e->process_name, $site, $title, $e->active_seconds, $e->idle_seconds, $e->call_seconds??0, $e->time_category??null, Util::hash($e)]);
        $this->c['timezone']=$assignment['timezone'];
        $this->markDays($e->started_at, $e->ended_at);
        return self::ack($e->event_id);
    }
    public function log(object $e): array
    {
        if ($ack = $this->duplicate('client_logs', $e)) { return $ack; }
        // Un desbloqueo local con PIN se acepta aunque el reloj del equipo esté adelantado (para que llegue al panel),
        // pero nunca se guarda con hora futura: se usa la hora del servidor.
        $at = $e->at;
        if ($e->component === 'DeviceLock' && $e->code === 'local_unlock') { if (strtotime($at) > time() + 300) { $at = gmdate('Y-m-d\TH:i:s\Z'); } }
        else { $this->range($at); }
        $f = $e->fields ?? (object) [];
        foreach ([$e->code, $e->component, $f->control_id ?? null, $f->error_code ?? null] as $code) {
            if ($code !== null && (!preg_match('/^[a-zA-Z][a-zA-Z0-9_.:-]{0,99}$/D', $code) || preg_match('/(?:password|secret|token|bearer|authorization|(?:^|[_.:-])pin(?:$|[_.:-]))/i', $code))) { throw new ApiError(422, 'validation_failed'); }
        }
        if (isset($f->command_id)) { $this->ownCommand($f->command_id); }
        $this->write('INSERT INTO client_logs (tenant_id,device_id,event_id,at,level,code,component,control_id,command_id,attempt,error_code,body_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [...$this->args($e->event_id), Util::sqlTime($at), $e->level, $e->code, $e->component, $f->control_id ?? null, isset($f->command_id) ? Util::bin($f->command_id) : null, $f->attempt ?? null, $f->error_code ?? null, Util::hash($e)]);
        if ($e->component === 'LocalAccountHardening') { $this->hardeningFromJournal($e->code, Util::sqlTime($at)); }
        if ($e->component === 'DeviceLock' && $e->code === 'local_unlock') {
            (new Audit($this->db))->record($this->c, $this->r, 'device.local_unlock_reported', 'device', $this->c['device_id'], ['lock_state']);
        }
        return self::ack($e->event_id);
    }
    // El agente publica el journal del Modo B como log (hardening_<estado>_step_<n>_mode_<modo>) y nunca llamo a
    // /client/hardening/report: el estado del panel quedaba en "sin endurecer". Se deriva de ese log, solo si es
    // mas reciente que lo guardado (los logs pueden llegar desordenados).
    private function hardeningFromJournal(string $code, string $at): void
    {
        if (!preg_match('/^hardening_([a-z_]+)_step_(\d+)_mode_[a-z]+$/D', $code, $m)) { return; }
        $state = match ($m[1]) { 'hardened' => 'hardened', 'running' => 'pending', 'rollback_failed', 'recovery_required' => 'recovery_required', default => 'none' };
        $this->db->run("INSERT INTO device_hardening_status (tenant_id,device_id,state,last_step,detail,hardened_at,reported_at) VALUES (?,?,?,?,?,IF(?='hardened',?,NULL),?)
            ON DUPLICATE KEY UPDATE
              hardened_at=IF(VALUES(reported_at)>=reported_at, IF(VALUES(state)='hardened', IF(state='hardened', hardened_at, VALUES(reported_at)), NULL), hardened_at),
              last_step=IF(VALUES(reported_at)>=reported_at, VALUES(last_step), last_step),
              detail=IF(VALUES(reported_at)>=reported_at, VALUES(detail), detail),
              state=IF(VALUES(reported_at)>=reported_at, VALUES(state), state),
              reported_at=GREATEST(reported_at, VALUES(reported_at))",
            [$this->c['tenant_id'], $this->c['device_id'], $state, 'step_' . $m[2], $code, $state, $at, $at]);
    }
    public function security(object $e): array
    {
        $this->range($e->observed_at);
        $controls = [];
        foreach ($e->controls as $control) {
            if (isset($controls[$control->control_id])) { throw new ApiError(422, 'validation_failed'); }
            $controls[$control->control_id] = true;
            $this->range($control->observed_at);
        }
        $row = $this->db->one('SELECT * FROM security_reports WHERE tenant_id=? AND device_id=? AND event_id=?', $this->args($e->event_id));
        if ($row) {
            $same = $row['observed_at'] === Util::sqlTime($e->observed_at) && hash_equals($row['report_hash'], hex2bin($e->report_hash)) && Util::canonical(json_decode($row['controls'])) === Util::canonical($e->controls);
            return self::ack($e->event_id, $same ? 'duplicate' : 'rejected', $same ? null : 'event_conflict');
        }
        $this->write('INSERT INTO security_reports (tenant_id,device_id,event_id,observed_at,report_hash,controls) VALUES (?,?,?,?,?,?)', [...$this->args($e->event_id), Util::sqlTime($e->observed_at), hex2bin($e->report_hash), Util::json($e->controls)]);
        (new Audit($this->db))->record($this->c, $this->r, 'security.reported', 'security_report', Util::bin($e->event_id), ['controls']);
        return self::ack($e->event_id);
    }
    private function ownCommand(string $id): array
    {
        $q = $this->db->one('SELECT *,expires_at<=UTC_TIMESTAMP(6) expired FROM device_command WHERE tenant_id=? AND device_id=? AND id=? FOR UPDATE', $this->args($id));
        if (!$q) { throw new ApiError(404, 'resource_not_found'); }
        return $q;
    }
    /** Codigo con el que el agente confirma que detuvo una orden que IT cancelo (status failed). */
    public const CANCELLED_BY_ADMIN = 'cancelled_by_admin';
    public function command(string $id, object $e): array
    {
        $command = $this->ownCommand($id);
        $hash = hash('sha256', strtolower($id) . Util::canonical($e), true);
        $row = $this->db->one('SELECT body_hash FROM device_command_results WHERE tenant_id=? AND device_id=? AND event_id=?', $this->args($e->event_id));
        if ($row) {
            if (!hash_equals($row['body_hash'], $hash)) { throw new ApiError(409, 'invalid_transition'); }
            return self::ack($e->event_id, 'duplicate');
        }
        $this->range($e->at);
        $terminal = in_array($e->status, ['succeeded', 'failed'], true);
        $resultCode = $terminal ? ($e->code ?? 'unspecified') : null;
        if (in_array($command['status'], ['succeeded', 'failed'], true)) {
            if ($command['status'] === $e->status && $command['result_code'] === $resultCode && $command['completed_at'] === Util::sqlTime($e->at)) { return self::ack($e->event_id, 'duplicate'); }
            throw new ApiError(409, 'invalid_transition');
        }
        // Con cancelacion pedida (cancel_requested_at) se acepta aunque haya vencido: la cuenta regresiva no caduca con la orden.
        $cancelling = ($command['cancel_requested_at'] ?? null) !== null;
        if (($command['expired'] && !$cancelling) || in_array($command['status'], ['cancelled', 'expired'], true) || Util::sqlTime($e->at) < $command['created_at']) { throw new ApiError(409, 'invalid_transition'); }
        $this->write('INSERT INTO device_command_results (tenant_id,device_id,event_id,command_id,status,at,code,body_hash) VALUES (?,?,?,?,?,?,?,?)', [...$this->args($e->event_id), Util::bin($id), $e->status, Util::sqlTime($e->at), $e->code ?? null, $hash], 'invalid_transition');
        if ($cancelling && $e->status === 'failed' && ($e->code ?? null) === self::CANCELLED_BY_ADMIN) {
            // El agente (>= 4.0.27) detuvo la cuenta regresiva: la orden queda cancelada (el CHECK exige result_code NULL).
            $this->db->run('UPDATE device_command SET status=\'cancelled\',result_code=NULL,completed_at=NULL,cancelled_at=? WHERE tenant_id=? AND device_id=? AND id=?', [Util::sqlTime($e->at), ...$this->args($id)]);
        } else {
            $this->db->run('UPDATE device_command SET status=?,result_code=?,completed_at=? WHERE tenant_id=? AND device_id=? AND id=?', [$e->status, $resultCode, $terminal ? Util::sqlTime($e->at) : null, ...$this->args($id)]);
        }
        (new Audit($this->db))->record($this->c, $this->r, 'command.result', 'command', Util::bin($id), ['status', 'result']);
        return self::ack($e->event_id);
    }
    /** Contadores del desglose que viajan junto a los totales; el orden fija el de las columnas. */
    private const BREAKDOWN = ['call_seconds', 'work_hours_active_seconds', 'work_hours_idle_seconds',
        'lunch_active_seconds', 'lunch_idle_seconds', 'after_hours_active_seconds', 'after_hours_idle_seconds',
        'sample_count', 'utc_offset_minutes', 'simulated_seconds', 'remote_seconds',
        'locked_seconds', 'work_hours_locked_seconds', 'lunch_locked_seconds', 'after_hours_locked_seconds'];

    public function activity(object $e): array
    {
        // Largo real del dia en la zona de la empresa (23/24/25 h con cambio de hora) + 120 s: una sesion abierta todo el
        // dia suma exactamente el dia, y el redondeo de activo e inactivo por separado lo pasaba por 1 s (rechazo total).
        $zone = new \DateTimeZone($this->c['timezone']);
        $dayStart = new \DateTimeImmutable($e->day, $zone);
        $dayLength = $dayStart->modify('+1 day')->getTimestamp() - $dayStart->getTimestamp();
        // Bloqueado (4.0.24) va aparte de activo e inactivo: los tres juntos no pasan del dia.
        if ($e->active_seconds + $e->idle_seconds + ($e->locked_seconds ?? 0) > $dayLength + 120 || $e->day > (new \DateTimeImmutable('now', $zone))->format('Y-m-d')) { throw new ApiError(422, 'invalid_range'); }
        // La tabla guarda como maximo 86400 s por dia: el exceso de redondeo (o la hora extra de un cambio de hora) se
        // descuenta del tiempo inactivo, nunca del activo.
        if ($e->active_seconds > 86400) { $e->active_seconds = 86400; }
        if ($e->active_seconds + $e->idle_seconds > 86400) { $e->idle_seconds = 86400 - $e->active_seconds; }
        // Simulado va dentro del inactivo y remoto dentro del activo: tras recortar se ajustan en vez de rechazar el dia.
        if (isset($e->simulated_seconds) && $e->simulated_seconds > $e->idle_seconds) { $e->simulated_seconds = $e->idle_seconds; }
        if (isset($e->remote_seconds) && $e->remote_seconds > $e->active_seconds) { $e->remote_seconds = $e->active_seconds; }
        if (isset($e->locked_seconds) && $e->active_seconds + $e->idle_seconds + $e->locked_seconds > 86400) { $e->locked_seconds = 86400 - $e->active_seconds - $e->idle_seconds; }
        // Un dato imposible se rechaza en el borde: las llamadas son un subconjunto del tiempo
        // activo y el desglose no puede sumar mas que su total. K3 no comprobaba ninguna de las
        // dos y por eso tiene dias con 184 horas de llamada.
        if (($e->call_seconds ?? 0) > $e->active_seconds) { throw new ApiError(422, 'call_exceeds_activity'); }
        foreach ([['active_seconds', 'work_hours_active_seconds', 'lunch_active_seconds', 'after_hours_active_seconds'],
                  ['idle_seconds', 'work_hours_idle_seconds', 'lunch_idle_seconds', 'after_hours_idle_seconds'],
                  ['locked_seconds', 'work_hours_locked_seconds', 'lunch_locked_seconds', 'after_hours_locked_seconds']] as $split) {
            $total = array_shift($split);
            $parts = array_map(static fn($f) => $e->$f ?? null, $split);
            if (!in_array(null, $parts, true) && array_sum($parts) > ($e->$total ?? 0) + 60) { throw new ApiError(422, 'breakdown_exceeds_total'); }
        }
        $day = new \DateTimeImmutable($e->day, new \DateTimeZone($this->c['timezone']));
        if (Util::sqlTime($day->modify('+1 day')->format(DATE_RFC3339)) <= $this->c['assignment_start']) { throw new ApiError(422, 'assignment_conflict'); }
        $rows = $this->db->run('SELECT * FROM activity_snapshots WHERE tenant_id=? AND device_id=? AND (day=? OR snapshot_id=?) FOR UPDATE', [$this->c['tenant_id'], $this->c['device_id'], $e->day, Util::bin($e->snapshot_id)])->fetchAll();
        $existing = null;
        foreach ($rows as $row) {
            if ($row['day'] !== $e->day) { return self::ack($e->snapshot_id, 'rejected', 'event_conflict'); }
            $existing = $row;
        }
        if ($existing) {
            if ((int) $existing['sequence'] >= $e->sequence) {
                $same = (int) $existing['active_seconds'] === $e->active_seconds && (int) $existing['idle_seconds'] === $e->idle_seconds;
                if ((int) $existing['sequence'] === $e->sequence) { $same = $same && hash_equals($existing['body_hash'], Util::hash($e)); }
                return self::ack($e->snapshot_id, $same ? 'duplicate' : 'rejected', $same ? null : 'event_conflict');
            }
            if ((int) $existing['active_seconds'] > $e->active_seconds || (int) $existing['idle_seconds'] > $e->idle_seconds) { return self::ack($e->snapshot_id, 'rejected', 'invalid_range'); }
        }
        // Sin productividad ni presencia contratadas no se guarda el snapshot, pero se acusa como aceptado (sin reintentos).
        if (!array_intersect(['productividad', 'presencia'], $this->functions())) { return self::ack($e->snapshot_id); }
        // Desglose horario y marcas del dia. Ausente = DESCONOCIDO, nunca cero: un agente
        // antiguo que no lo reporta no debe aparecer con una jornada de cero segundos.
        $extra = [];
        foreach (self::BREAKDOWN as $field) { $extra[$field] = $e->$field ?? null; }
        $extra['first_activity_at'] = isset($e->first_activity_at) ? Util::sqlTime($e->first_activity_at) : null;
        $extra['last_activity_at'] = isset($e->last_activity_at) ? Util::sqlTime($e->last_activity_at) : null;

        $columns = array_keys($extra);
        if ($existing) {
            $set = implode(',', array_map(static fn($c) => "$c=?", $columns));
            $this->write("UPDATE activity_snapshots SET snapshot_id=?,sequence=?,active_seconds=?,idle_seconds=?,$set,body_hash=?,received_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND device_id=? AND day=?",
                [Util::bin($e->snapshot_id), $e->sequence, $e->active_seconds, $e->idle_seconds, ...array_values($extra), Util::hash($e), $this->c['tenant_id'], $this->c['device_id'], $e->day]);
        } else {
            $names = implode(',', $columns);
            $holes = implode(',', array_fill(0, count($columns), '?'));
            $this->write("INSERT INTO activity_snapshots (tenant_id,device_id,day,snapshot_id,sequence,user_id,device_assignment_id,active_seconds,idle_seconds,$names,body_hash,received_at) VALUES (?,?,?,?,?,?,?,?,?,$holes,?,UTC_TIMESTAMP(6))",
                [$this->c['tenant_id'], $this->c['device_id'], $e->day, Util::bin($e->snapshot_id), $e->sequence, $this->c['user_id'], $this->c['assignment_id'], $e->active_seconds, $e->idle_seconds, ...array_values($extra), Util::hash($e)]);
        }
        return self::ack($e->snapshot_id);
    }
    public function checkIn(object $e): array
    {
        $this->range($e->occurred_at);
        if (isset($e->site_id) && !$this->db->one('SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind=\'site\' AND active=TRUE', [$this->c['tenant_id'], Util::bin($e->site_id)])) { throw new ApiError(404, 'resource_not_found'); }
        $existing = $this->db->one('SELECT * FROM check_ins WHERE tenant_id=? AND source=\'agent\' AND source_identity=? AND event_id=?', [$this->c['tenant_id'], Util::id($this->c['device_id']), Util::bin($e->event_id)]);
        if ($existing && !hash_equals($existing['body_hash'], Util::hash($e))) { throw new ApiError(409, 'idempotency_conflict'); }
        $id = $existing['id'] ?? Util::bin(Util::uuid());
        if (!$existing) {
            $l = $e->location ?? (object) [];
            if (isset($l->accuracy_m) && $l->accuracy_m > 999999999) { throw new ApiError(422, 'invalid_range'); }
            $this->write('INSERT INTO check_ins (tenant_id,id,event_id,source_identity,user_id,device_id,site_id,source,direction,occurred_at,latitude,longitude,accuracy_m,body_hash) VALUES (?,?,?,?,?,?,?,\'agent\',?,?,?,?,?,?)', [$this->c['tenant_id'], $id, Util::bin($e->event_id), Util::id($this->c['device_id']), $this->c['user_id'], $this->c['device_id'], isset($e->site_id) ? Util::bin($e->site_id) : null, $e->direction, Util::sqlTime($e->occurred_at), $l->latitude ?? null, $l->longitude ?? null, $l->accuracy_m ?? null, Util::hash($e)], 'idempotency_conflict');
            (new Audit($this->db))->record($this->c, $this->r, 'check_in.recorded', 'check_in', $id, ['direction']);
        }
        $result = ['id' => Util::id($id), 'tenant_id' => Util::id($this->c['tenant_id']), 'user_id' => Util::id($this->c['user_id']), 'occurred_at' => Util::time(Util::sqlTime($e->occurred_at)), 'source' => 'agent', 'direction' => $e->direction, 'site_id' => isset($e->site_id) ? strtolower($e->site_id) : null];
        if (isset($e->location)) { $result['location'] = $e->location; }
        return $result;
    }
}
