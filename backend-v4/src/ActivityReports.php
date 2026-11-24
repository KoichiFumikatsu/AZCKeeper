<?php
declare(strict_types=1);
namespace Keeper;

final class ActivityReports
{
    /** Tiempos que un periodo suma; las formulas dividen sumas, nunca promedian porcentajes diarios. */
    private const SUM_FIELDS=['active_seconds','idle_seconds','call_seconds','productive_seconds','focus_seconds','context_switches','deep_work_seconds','distraction_seconds','window_active_seconds','unclassified_seconds',...ProductivityFormula::FIELDS];
    private const PERIOD_FIELDS=['work_hours_active_seconds','work_hours_idle_seconds','lunch_active_seconds','lunch_idle_seconds','after_hours_active_seconds','after_hours_idle_seconds','work_hours_locked_seconds','lunch_locked_seconds','after_hours_locked_seconds'];
    /**
     * Reparto horario/almuerzo/fuera del horario de una fila de activity_report_data, tal como se informa. Lo calcula el
     * agente con el horario semanal y no sabe de festivos ni ausencias: en un dia libre de la persona (festivo de SU
     * calendario o ausencia aprobada de dia completo: ActivityCalendar::dayOff, lo mismo que deja su jornada en 0) todo
     * pasa a fuera del horario (decision de Koichi 2026-11-17): horario y almuerzo en 0 y su tiempo sumado a fuera del
     * horario; los totales no cambian. Ausencia parcial: el reparto queda como lo envio el agente.
     * Se aplica al leer y no al calcular: day_summary guarda el reparto del agente, asi que un festivo o una ausencia que
     * llegan despues (sincronizados de One), o que se anulan, se reflejan sin recalcular nada, tambien en los dias importados
     * de K3. Reparto desconocido (null) sigue null: la suma con un null es null.
     */
    private static function reportedPeriod(string $field): string
    {
        if (!str_starts_with($field,'after_hours_')) { return "IF(day_off,$field*0,$field)"; }
        $kind=substr($field,strlen('after_hours_'));
        return "IF(day_off,$field+work_hours_$kind+lunch_$kind,$field)";
    }
    public function __construct(private Database $db,private array $c,private AdminAccess $access) {}
    private function range(bool $presence=false): array
    {
        if (isset($_GET['day']) && (isset($_GET['from']) || isset($_GET['to']))) { throw new ApiError(422,'invalid_range'); }
        if ($presence && !isset($_GET['from'],$_GET['to'])) {
            if (isset($_GET['from']) || isset($_GET['to'])) { throw new ApiError(422,'invalid_range'); }
            $from=$_GET['day']??(new \DateTimeImmutable('now',new \DateTimeZone($this->c['timezone'])))->format('Y-m-d');
            $to=(new \DateTimeImmutable($from))->modify('+1 day')->format('Y-m-d');
        } else { $from=$_GET['from']; $to=$_GET['to']; }
        if ($from>=$to || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>31) { throw new ApiError(422,'invalid_range'); }
        return [$from,$to];
    }
    /**
     * Solo personas activas (decision de Koichi 2026-11-13; aplica al panel y al Portal): los reportes dejan fuera a quien
     * hoy esta inactivo, salvo include_inactive=true o que se pida a esa persona por su id (user_id, user o una lista
     * interna user_ids). Devuelve la condicion sobre el alias de la asignacion ($alias.tenant_id y $alias.user_id).
     */
    public static function activeOnly(array $filters,string $alias='a'): string
    {
        if (($filters['include_inactive']??'')==='true' || isset($filters['user_id']) || isset($filters['user']) || isset($filters['user_ids'])) { return ''; }
        return " AND EXISTS (SELECT 1 FROM users au WHERE au.tenant_id=$alias.tenant_id AND au.id=$alias.user_id AND au.status='active')";
    }
    private function filter(array $filters): array
    {
        [$sql,$args]=$this->access->usersSql('a','user_id');
        $sql.=self::activeOnly($filters);
        foreach (['area','site','user'] as $kind) {
            if (isset($filters[$kind],$filters[$kind.'_id']) && strtolower($filters[$kind])!==strtolower($filters[$kind.'_id'])) { throw new ApiError(422,'validation_failed'); }
            $value=$filters[$kind]??$filters[$kind.'_id']??null;
            if ($value===null) { continue; }
            $id=Util::bin($value);
            if ($kind==='user') { $this->access->user($id); }
            elseif (!$this->db->one('SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind=?',[$this->c['tenant_id'],$id,$kind])) { throw new ApiError(404,'resource_not_found'); }
            if ($kind!=='user') { $this->access->requireFilter($kind,$id); }
            $sql.=" AND a.{$kind}_id=?"; $args[]=$id;
        }
        // Empresa del grupo y pais de la sede (sin filtro = todo el grupo).
        if (isset($filters['company_id'])) {
            $id=Util::bin($filters['company_id']);
            if (!$this->db->one("SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind='company'",[$this->c['tenant_id'],$id])) { throw new ApiError(404,'resource_not_found'); }
            $this->access->requireFilter('company',$id);
            $sql.=' AND a.company_id=?'; $args[]=$id;
        }
        // Firma (2026-11-14, Portal por firma): debe ser una firma del cliente (404 si no, como area y sede) y solo acota
        // dentro del alcance de arriba. El alcance no tiene firmas (AccessScope), asi que aqui no hay scope_denied.
        if (isset($filters['firm_id'])) {
            $id=Util::bin($filters['firm_id']);
            if (!$this->db->one("SELECT id FROM org_units WHERE tenant_id=? AND id=? AND kind='firm'",[$this->c['tenant_id'],$id])) { throw new ApiError(404,'resource_not_found'); }
            $sql.=' AND a.firm_id=?'; $args[]=$id;
        }
        if (isset($filters['country'])) { $sql.=' AND EXISTS (SELECT 1 FROM org_units cs WHERE cs.tenant_id=a.tenant_id AND cs.id=a.site_id AND cs.country_code=?)'; $args[]=$filters['country']; }
        if (isset($filters['city'])) { $this->access->requireFilter('city',trim($filters['city'])); $sql.=' AND EXISTS (SELECT 1 FROM org_units cy WHERE cy.tenant_id=a.tenant_id AND cy.id=a.site_id AND cy.city=?)'; $args[]=trim($filters['city']); }
        if (isset($filters['user_ids'])) {
            $ids=$filters['user_ids'];
            $sql.=$ids?' AND a.user_id IN ('.implode(',',array_fill(0,count($ids),'?')).')':' AND 1=0';
            array_push($args,...$ids);
        }
        if ($filters['current_scope']??false) { [$current,$values]=$this->access->usersSql('u'); $sql.=" AND u.status='active' AND $current"; array_push($args,...$values); }
        return [$sql,$args];
    }
    public function dispatch(string $op,?string $user): array
    {
        if (isset($_GET['tenant']) && Util::bin($_GET['tenant'])!==$this->c['tenant_id']) { throw new ApiError(404,'resource_not_found'); }
        if ($user!==null) { $this->access->user($user); }
        if ($op==='getUserPolicies') { return AdminApi::response((new PolicyCompiler($this->db))->forUser($this->c['tenant_id'],$user)); }
        [$from,$to]=$this->range(in_array($op,['getPresenceReport','getAdminDashboard'],true));
        if ($op==='getAppsReport') { return $this->apps($from,$to); }
        $filters=$_GET;
        if ($op==='getPresenceReport') { $filters['active_today']=true; }
        if ($user!==null) { $filters['user_ids']=[$user]; }
        $rows=$this->readRows($from,$to,$filters);
        $data=array_map(fn($row)=>$this->day($row,$op==='getPresenceReport'),$rows);
        if ($op==='getAdminDashboard') { return $this->dashboard($rows,$from,$to); }
        if ($op==='getPresenceReport') { return AdminApi::response(['from'=>$from,'to'=>$to,'data'=>$data]); }
        if ($op==='getPeopleReport') {
            // Mismas filas (dia, persona) que /users/{id}/activity, sumadas por persona en una sola consulta.
            $people=[];
            foreach ($rows as $row) {
                $key=$row['user_id'];
                $people[$key]??=['key'=>$key,'user_id'=>Util::id($key),'display_name'=>$row['display_name'],'last'=>null,'sums'=>[]];
                foreach (self::SUM_FIELDS as $field) { $people[$key]['sums'][$field]=($people[$key]['sums'][$field]??0)+(int)$row[$field]; }
                $people[$key]['rows'][]=$row;
                if ($row['last_activity']!==null && ($people[$key]['last']===null || $row['last_activity']>$people[$key]['last'])) { $people[$key]['last']=$row['last_activity']; }
            }
            $contacts=$this->contacts(array_keys($people));
            usort($people,static fn($a,$b)=>strcmp($a['display_name'],$b['display_name']) ?: strcmp($a['user_id'],$b['user_id']));
            return AdminApi::response(['from'=>$from,'to'=>$to,'data'=>array_map(fn($p)=>['user_id'=>$p['user_id'],'display_name'=>$p['display_name'],'last_activity'=>$p['last']===null?null:Util::time($p['last']),'contact'=>$contacts[$p['key']],'totals'=>$this->metrics($p['sums'])+self::measured($p['rows'])],array_values($people))]);
        }
        $sums=[];
        foreach (self::SUM_FIELDS as $field) { $sums[$field]=array_sum(array_column($rows,$field)); }
        return AdminApi::response(['user_id'=>Util::id($user),'from'=>$from,'to'=>$to,'contact'=>$this->contacts([$user])[$user],'data'=>$data,'totals'=>$this->metrics($sums)+self::measured($rows)]);
    }
    /** Hechos internos por lote; los adaptadores antiguos conservan sus DTOs. */
    public function readRows(string $from,string $to,array $filters): array
    {
        ActivityCalendar::create($this->db,$this->c['tenant_id'],$from,$to);
        try {
            [$scope,$args]=$this->filter($filters);
            $today=(new \DateTimeImmutable('today',new \DateTimeZone($this->c['timezone'])))->format('Y-m-d');
            if (($filters['active_today']??false) && $from===$today && $to===(new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d')) { $scope.=" AND u.status='active'"; }
            $expected=ActivityCalendar::expected();
            $first="COALESCE(TIMESTAMP(c.day,f.first_activity_time)-INTERVAL c.utc_offset SECOND,d.first_activity,ed.first_activity,(SELECT MIN(ci.occurred_at) FROM check_ins ci WHERE ci.tenant_id=a.tenant_id AND ci.user_id=a.user_id AND (ci.direction='in' OR ci.direction IS NULL) AND ci.occurred_at>=c.starts_at AND ci.occurred_at<c.ends_at))";
            $scheduledLocal=ActivityCalendar::scheduledStart();
            $scheduled="TIMESTAMP(c.day,$scheduledLocal)-INTERVAL c.utc_offset SECOND";
            // Paso hibrido (sin sentido): cuenta como llegada y como salida, pero un paso unico no es salida.
            $last="COALESCE(d.last_activity,ed.last_activity,(SELECT CASE WHEN COUNT(*)>1 OR SUM(ci.direction='out')>0 THEN MAX(IF(ci.direction='in',NULL,ci.occurred_at)) END FROM check_ins ci WHERE ci.tenant_id=a.tenant_id AND ci.user_id=a.user_id AND ci.occurred_at>=c.starts_at AND ci.occurred_at<c.ends_at))";
            $base="FROM user_assignments a JOIN users u ON u.tenant_id=a.tenant_id AND u.id=a.user_id
                JOIN activity_calendar c ON c.schedule_id=COALESCE(a.schedule_id,(SELECT default_schedule_id FROM tenants WHERE tenant_id=a.tenant_id)) AND a.starts_at<c.ends_at AND (a.ends_at IS NULL OR a.ends_at>c.starts_at)
                JOIN retention_settings retention ON retention.tenant_id=a.tenant_id
                LEFT JOIN day_summary d ON d.tenant_id=a.tenant_id AND d.user_assignment_id=a.id AND d.user_id=a.user_id AND d.day=c.day
                LEFT JOIN focus_daily f ON f.tenant_id=a.tenant_id AND f.user_assignment_id=a.id AND f.user_id=a.user_id AND f.day=c.day
                LEFT JOIN (SELECT tenant_id,day,user_id,user_assignment_id,MIN(first_activity) first_activity,MAX(last_activity) last_activity,SUM(active_seconds) active_seconds FROM episode_daily WHERE tenant_id=? AND day>=? AND day<? GROUP BY tenant_id,day,user_id,user_assignment_id) ed ON ed.tenant_id=a.tenant_id AND ed.user_assignment_id=a.id AND ed.user_id=a.user_id AND ed.day=c.day
                WHERE a.tenant_id=? AND c.day>=DATE_SUB(UTC_DATE(),INTERVAL retention.aggregate_months MONTH) AND $scope";
            $queryArgs=[$this->c['tenant_id'],$from,$to,$this->c['tenant_id'],...$args];
            $this->db->run('DROP TEMPORARY TABLE IF EXISTS activity_report_data');
            // Materialize per-assignment calendar values before grouping: MariaDB enforces correlated GROUP BY differently.
            $periodSelect=implode(',',array_map(static fn($field)=>"d.$field",self::PERIOD_FIELDS));
            $periodSums=implode(',',array_map(static fn($field)=>'IF(COUNT('.self::reportedPeriod($field).')=COUNT(*),SUM('.self::reportedPeriod($field).'),NULL) '.$field,self::PERIOD_FIELDS));
            $this->db->run("CREATE TEMPORARY TABLE activity_report_data ENGINE=InnoDB AS SELECT c.day,a.user_id,u.display_name,$periodSelect,
                (d.user_id IS NOT NULL OR ed.user_id IS NOT NULL OR f.user_id IS NOT NULL) measured,
                -- day_summary tiene una fila en 0 para todas las personas: solo hay dato si llego un resumen (muestras o tiempo) o ventanas.
                (ed.user_id IS NOT NULL OR d.sample_count IS NOT NULL OR d.window_active_seconds IS NOT NULL OR d.first_activity IS NOT NULL OR COALESCE(d.active_seconds,0)+COALESCE(d.idle_seconds,0)+COALESCE(d.locked_seconds,0)>0) reported,
                COALESCE(d.data_through,f.data_through,ed.last_activity) data_through,COALESCE(d.calculated_at,f.calculated_at) calculated_at,
                CASE WHEN f.first_activity_time IS NOT NULL THEN 'focus' WHEN d.first_activity IS NOT NULL THEN 'summary' WHEN ed.first_activity IS NOT NULL THEN 'episodes' ELSE 'door' END arrival_source,
                IF(COALESCE(d.last_activity,ed.last_activity) IS NULL,'door','computer') departure_source,".ActivityCalendar::holiday()." holiday_off,".ActivityCalendar::fullAbsence()." absence_off,
                c.work_start,c.work_start+INTERVAL ($expected) SECOND work_end,c.lunch_start,c.lunch_end,
                a.starts_at assignment_start,a.ends_at assignment_end,
                COALESCE(d.active_seconds,ed.active_seconds,0) active_seconds,COALESCE(d.idle_seconds,0) idle_seconds,
                COALESCE(d.call_seconds,0) call_seconds,COALESCE(d.productive_seconds,0) productive_seconds,d.simulated_seconds,d.locked_seconds,
                COALESCE(d.window_active_seconds,d.active_seconds,ed.active_seconds,0) window_active_seconds,COALESCE(d.unclassified_seconds,0) unclassified_seconds,
                COALESCE(f.focus_seconds,0) focus_seconds,COALESCE(f.context_switches,0) context_switches,
                COALESCE(f.deep_work_seconds,0) deep_work_seconds,COALESCE(f.distraction_seconds,0) distraction_seconds,
                COALESCE(d.unproductive_seconds,f.distraction_seconds,0) unproductive_seconds,".ActivityCalendar::workday()." workday_seconds,
                $expected expected_seconds,".ActivityCalendar::dayOff()." day_off,$first first_activity,$last last_activity,
                COALESCE((SELECT m.minutes FROM punctuality_margins m WHERE m.tenant_id=a.tenant_id AND m.from_day<=c.day ORDER BY m.from_day DESC LIMIT 1),IF(EXISTS(SELECT 1 FROM punctuality_margins m WHERE m.tenant_id=a.tenant_id),-1,15)) margin_minutes,
                $scheduled scheduled_at,$scheduledLocal scheduled_start,
                f.first_activity_time,f.productivity_pct,f.constancy_pct,COALESCE(f.deep_work_sessions,0) deep_work_sessions,
                COALESCE(f.longest_focus_streak_seconds,0) longest_focus_streak_seconds $base",$queryArgs);
            $rows=$this->db->run('SELECT MAX(measured) measured,MAX(reported) reported,MAX(data_through) data_through,MAX(calculated_at) calculated_at,SUBSTRING_INDEX(GROUP_CONCAT(arrival_source ORDER BY first_activity IS NULL,first_activity),CHAR(44),1) arrival_source,'.$periodSums.',day,user_id,display_name,SUM(active_seconds) active_seconds,SUM(idle_seconds) idle_seconds,
                SUBSTRING_INDEX(GROUP_CONCAT(departure_source ORDER BY last_activity IS NULL,last_activity DESC),CHAR(44),1) departure_source,MAX(holiday_off) holiday_off,MAX(absence_off) absence_off,
                SUM(call_seconds) call_seconds,SUM(productive_seconds) productive_seconds,SUM(simulated_seconds) simulated_seconds,SUM(locked_seconds) locked_seconds,SUM(focus_seconds) focus_seconds,
                SUM(window_active_seconds) window_active_seconds,SUM(unclassified_seconds) unclassified_seconds,
                SUM(context_switches) context_switches,SUM(deep_work_seconds) deep_work_seconds,SUM(distraction_seconds) distraction_seconds,
                SUM(unproductive_seconds) unproductive_seconds,MAX(workday_seconds) workday_seconds,MAX(expected_seconds) expected_seconds,MIN(first_activity) first_activity,MAX(last_activity) last_activity,MAX(margin_minutes) margin_minutes,
                MIN(scheduled_start) scheduled_start,MIN(IF(expected_seconds>0,scheduled_at,NULL)) scheduled_at_utc,MIN(first_activity_time) first_activity_time,AVG(productivity_pct) productivity_pct,AVG(constancy_pct) constancy_pct,
                SUM(deep_work_sessions) deep_work_sessions,MAX(longest_focus_streak_seconds) longest_focus_streak_seconds,
                IF(MAX(expected_seconds)=0 OR MIN(first_activity) IS NULL,NULL,TIMESTAMPDIFF(MINUTE,MIN(first_activity),MIN(IF(expected_seconds>0,scheduled_at,NULL)))) punctuality_minutes,
                TIMESTAMPDIFF(SECOND,MIN(first_activity),MIN(IF(expected_seconds>0,scheduled_at,NULL))) early_seconds,
                IF(MAX(expected_seconds)=0 OR MIN(first_activity) IS NULL,NULL,GREATEST(0,TIMESTAMPDIFF(SECOND,MIN(IF(expected_seconds>0,scheduled_at,NULL)),MIN(first_activity)))) late_seconds
                FROM activity_report_data GROUP BY day,user_id,display_name ORDER BY day,display_name,user_id')->fetchAll();
            // Jornada de cada (dia, persona): J, P y N de las formulas (ProductivityFormula); un periodo las suma.
            $rows=array_map(static fn($r)=>$r+ProductivityFormula::day((int)$r['workday_seconds'],(int)$r['productive_seconds'],(int)$r['window_active_seconds'],(int)$r['unproductive_seconds']),$rows);
            $periods=[];
            foreach ($this->db->run('SELECT day,user_id,work_start,work_end,lunch_start,lunch_end,assignment_start,assignment_end FROM activity_report_data ORDER BY work_start')->fetchAll() as $r) {
                $key=bin2hex($r['user_id']).':'.$r['day'];
                $start=max($r['work_start'],$r['assignment_start']); $end=$r['assignment_end']===null?$r['work_end']:min($r['work_end'],$r['assignment_end']);
                if ($end>$start) { $periods[$key]['work'][Util::json([$start,$end])]=['start_at'=>Util::time($start),'end_at'=>Util::time($end)]; }
                if ($r['lunch_start']!==null) { $periods[$key]['lunch']=['start_at'=>Util::time($r['lunch_start']),'end_at'=>Util::time($r['lunch_end'])]; }
            }
            foreach ($rows as &$r) {
                $key=bin2hex($r['user_id']).':'.$r['day']; $r['measured']=(bool)$r['measured']; $r['reported']=(bool)$r['reported'];
                $r['work_periods']=array_values($periods[$key]['work']??[]); $r['lunch']=$periods[$key]['lunch']??null;
                if ($r['first_activity']===null) { $r['arrival_source']=null; }
                // Origen de la salida (last_activity, mismo orden que la llegada): computador o puerta; null sin salida.
                if ($r['last_activity']===null) { $r['departure_source']=null; }
            } unset($r);
            return $rows;
        } finally { $this->db->run('DROP TEMPORARY TABLE IF EXISTS activity_report_data'); $this->db->run('DROP TEMPORARY TABLE IF EXISTS activity_calendar'); }
    }
    /**
     * Resumen de hoy (dia de la empresa) en el alcance del acceso: exactamente /reports/presence sin filtros, la misma regla
     * y el mismo margen de puntualidad (ScheduleSettings). late = estado «tarde»; not_connected = «sin actividad» (jornada
     * hoy, sin festivo ni ausencia) cuya hora limite de llegada (entrada + margen) ya paso. Lo usa PanelNotifications.
     */
    public function todaySummary(): array
    {
        $saved=$_GET; $_GET=[];
        try { $report=json_decode($this->dispatch('getPresenceReport',null)['json'],true,64,JSON_THROW_ON_ERROR); }
        finally { $_GET=$saved; }
        $now=time();
        return ['late'=>count(array_filter($report['data'],static fn($row)=>$row['status']==='tarde')),
            'not_connected'=>count(array_filter($report['data'],static fn($row)=>self::notConnected($row,$now)))];
    }
    /** Sin conectarse: sin actividad en un dia con jornada y ya paso la hora limite de llegada. */
    public static function notConnected(array $row,int $now): bool
    {
        return $row['status']==='sin_actividad' && $row['arrival_deadline_at']!==null && strtotime($row['arrival_deadline_at'])<=$now;
    }
    private function dashboard(array $rows,string $from,string $to): array
    {
        [$scope,$args]=$this->filter($_GET);
        $members=$this->db->run("SELECT a.id,a.display_name,a.area_id,a.site_id,
            (SELECT MAX(d.last_seen_at) FROM devices d WHERE d.tenant_id=a.tenant_id AND d.user_id=a.id AND d.status='active') last_seen_at,
            (SELECT GROUP_CONCAT(d.hostname ORDER BY d.hostname SEPARATOR ', ') FROM devices d WHERE d.tenant_id=a.tenant_id AND d.user_id=a.id AND d.status='active') devices
            FROM (SELECT u.*,u.id user_id FROM users u) a WHERE a.tenant_id=? AND a.status='active' AND $scope ORDER BY a.display_name,a.id",[$this->c['tenant_id'],...$args])->fetchAll();
        $sum=static function(array $list): array { $out=[]; foreach (self::SUM_FIELDS as $field) { $out[$field]=array_sum(array_column($list,$field)); } return $out; };
        $totals=$this->metrics($sum($rows)); $byUser=[]; $byDay=[];
        foreach ($rows as $row) { $byUser[$row['user_id']][]=$row; $byDay[$row['day']][]=$row; }
        $roster=[]; $areas=[]; $sites=[]; $activeSites=[]; $counts=['online'=>0,'away'=>0,'offline'=>0];
        $allSites=$this->access->full() && !array_intersect(array_keys($_GET),['area','area_id','site','site_id','user','user_id','company_id','country','city']);
        $siteRows=$this->db->run("SELECT s.id FROM org_units s WHERE s.tenant_id=? AND s.kind='site' AND s.active=TRUE AND s.placeholder=FALSE".($allSites?'':" AND EXISTS(SELECT 1 FROM (SELECT u.*,u.id user_id FROM users u) a WHERE a.tenant_id=s.tenant_id AND a.site_id=s.id AND $scope)"),[$this->c['tenant_id'],...($allSites?[]:$args)])->fetchAll();
        foreach ($siteRows as $site) { $sites[$site['id']]=true; }
        foreach ($members as $member) {
            $seconds=$member['last_seen_at']===null?PHP_INT_MAX:max(0,time()-strtotime($member['last_seen_at'].' UTC'));
            $state=$seconds<=300?'online':($seconds<=900?'away':'offline'); $counts[$state]++;
            if (isset($sites[$member['site_id']]) && $state==='online') { $activeSites[$member['site_id']]=true; }
            $m=$this->metrics($sum($byUser[$member['id']]??[]));
            $expected=array_sum(array_column($byUser[$member['id']]??[],'expected_seconds'));
            if ($member['area_id']!==null) { $area=Util::id($member['area_id']); $areas[$area]=($areas[$area]??0)+$m['active_seconds']; }
            $roster[]=['user_id'=>Util::id($member['id']),'display_name'=>$member['display_name'],'online'=>$state==='online','connection_status'=>$state,
                'utilization_percent'=>$expected>0?min(100,round(100*$m['active_seconds']/$expected,2)):null,'active_seconds'=>$m['active_seconds'],'focus_score'=>$m['focus_score'],
                'devices'=>$member['devices']??'','last_seen_at'=>$member['last_seen_at']===null?null:Util::time($member['last_seen_at'])];
        }
        usort($roster,static fn($a,$b)=>array_search($a['connection_status'],['online','away','offline'])<=>array_search($b['connection_status'],['online','away','offline']) ?: strcmp($a['display_name'],$b['display_name']));
        $series=[]; foreach ($byDay as $day=>$list) { $m=$this->metrics($sum($list)); $series[]=['day'=>$day,'active_seconds'=>$m['active_seconds'],'idle_seconds'=>$m['idle_seconds'],'productivity_percent'=>$m['productivity_percent'],'focus_score'=>$m['focus_score'],'distraction_percent'=>$m['distraction_percent']]+array_intersect_key($m,array_flip(ProductivityFormula::FIELDS)); }
        $workload=[]; foreach ($areas as $area=>$seconds) { $workload[]=['area_id'=>$area,'active_seconds'=>$seconds]; }
        return AdminApi::response(['tenant_id'=>Util::id($this->c['tenant_id']),'from'=>$from,'to'=>$to,'generated_at'=>Util::now(),'data_through'=>null,'timezone'=>$this->c['timezone'],
            'online_members'=>$counts['online'],'away_members'=>$counts['away'],'offline_members'=>$counts['offline'],'total_members'=>count($members),'active_sites'=>count($activeSites),'total_sites'=>count($sites),
            'active_seconds'=>$totals['active_seconds'],'idle_seconds'=>$totals['idle_seconds'],'focus_score'=>$totals['focus_score'],'productivity_percent'=>$totals['productivity_percent'],
            'weekly_output'=>$series,'workload_by_area'=>array_slice($workload,0,100),'roster'=>array_slice($roster,0,20)]);
    }
    /**
     * Equipos activos de cada persona y ultima conexion del mas reciente (null: ninguno se ha conectado o no tiene equipo).
     * @param list<string> $users ids binarios
     * @return array<string,array{devices:int,last_seen_at:?string}>
     */
    private function contacts(array $users): array
    {
        $out=array_fill_keys($users,['devices'=>0,'last_seen_at'=>null]);
        if (!$users) { return $out; }
        foreach ($this->db->run("SELECT user_id,COUNT(*) devices,MAX(last_seen_at) seen FROM devices WHERE tenant_id=? AND status='active' AND user_id IN (".implode(',',array_fill(0,count($users),'?')).') GROUP BY user_id',[$this->c['tenant_id'],...$users])->fetchAll() as $r) {
            $out[$r['user_id']]=['devices'=>(int)$r['devices'],'last_seen_at'=>$r['seen']===null?null:Util::time($r['seen'])];
        }
        return $out;
    }
    /** Entrada simulada (agente 4.0.22+) y bloqueado (4.0.24+) del periodo: null si ningun dia lo midio, no cero. */
    private static function measured(array $rows): array
    {
        $out=[];
        foreach (['simulated_seconds','locked_seconds'] as $field) {
            $values=array_filter(array_column($rows,$field),static fn($v)=>$v!==null);
            $out[$field]=$values?(int)array_sum($values):null;
        }
        $active=array_filter($rows,static fn($r)=>(int)$r['active_seconds']+(int)$r['idle_seconds']+(int)($r['locked_seconds']??0)>0);
        foreach (self::PERIOD_FIELDS as $field) {
            $values=array_filter(array_column($active,$field),static fn($v)=>$v!==null);
            $out[$field]=$active && count($values)===count($active)?(int)array_sum($values):null;
        }
        $constancy=array_filter(array_column($active,'constancy_pct'),static fn($v)=>$v!==null);
        $out['constancy_pct']=$constancy?round(array_sum($constancy)/count($constancy),2):null;
        $out['days_reported']=count(array_unique(array_column(array_filter($rows,static fn($r)=>$r['reported']),'day')));
        $out['days_with_activity']=count(array_unique(array_column(array_filter($rows,static fn($r)=>(int)$r['active_seconds']>0),'day')));
        return $out;
    }
    private function metrics(array $r): array
    {
        $out=[];
        foreach (self::SUM_FIELDS as $field) { $out[$field]=(int)($r[$field]??0); }
        // Formulas (decision 2026-10-09, ProductivityFormula): productividad = P/J, focus = (P+N)/J, distraccion =
        // 100 - focus, sobre la jornada esperada J. focus_seconds sigue siendo el trabajo en bloques de 25 min o mas
        // («Trabajo profundo» en el panel). Sin clasificar: parte del uso medido, solo como aviso de confiabilidad.
        $out+=ProductivityFormula::percents($out);
        $out['unclassified_percent']=$out['window_active_seconds']>0?round(min(100,100*$out['unclassified_seconds']/$out['window_active_seconds']),2):null;
        return $out;
    }
    /** Fila de un dia de /users/{id}/activity ($presence=false) o de /reports/presence; DaySummary la usa para dar los mismos valores. */
    public function day(array $r,bool $presence): array
    {
        $out=['day'=>$r['day'],'first_activity'=>$r['first_activity']===null?null:Util::time($r['first_activity']),'last_activity'=>$r['last_activity']===null?null:Util::time($r['last_activity']),'late_seconds'=>$r['late_seconds']===null?null:(int)$r['late_seconds'],
            'scheduled_start'=>$r['scheduled_start'],'punctuality_minutes'=>$r['punctuality_minutes']===null?null:(int)$r['punctuality_minutes'],
            'status'=>$r['expected_seconds']==0?'no_laborable':($r['first_activity']===null?($r['active_seconds']>0?'actividad_sin_hora':'sin_actividad'):($r['late_seconds']>max(0,$r['margin_minutes'])*60?'tarde':($r['margin_minutes']>=0 && $r['early_seconds']>$r['margin_minutes']*60?'temprano':'a_tiempo')))];
        // Por que el dia no es laborable (2026-11-17), con el calendario de la persona como la jornada esperada (dayOff).
        // Si aplican varios: festivo de SU calendario > ausencia aprobada de dia completo > sin franja ese dia (no_schedule).
        // null en un dia laborable; no cambia status (sigue no_laborable en los tres casos).
        // Llego algo del equipo ese dia; con reported=false los ceros son «sin datos», no «no trabajo» (2026-11-24).
        $out['reported']=$r['reported'];
        $out['non_working_reason']=$r['expected_seconds']==0?($r['holiday_off']?'holiday':($r['absence_off']?'absence':'no_schedule')):null;
        $period=[]; foreach (self::PERIOD_FIELDS as $field) { $period[$field]=$r[$field]===null?null:(int)$r[$field]; }
        // Hora limite de llegada: entrada del horario + margen de puntualidad (el mismo que decide «tarde»).
        $deadline=$r['expected_seconds']==0 || ($r['scheduled_at_utc']??null)===null ? null
            : Util::time((new \DateTimeImmutable($r['scheduled_at_utc'],new \DateTimeZone('UTC')))->modify('+'.(max(0,(int)$r['margin_minutes'])*60).' seconds')->format('Y-m-d H:i:s'));
        // Origen de la llegada (2026-11-13, piloto Puertas): computador (focus, resumen o episodios) o puerta; null sin llegada.
        $source=$r['arrival_source']??null; $source=$source===null||$r['first_activity']===null?null:($source==='door'?'door':'computer');
        return $presence ? $out+['user_id'=>Util::id($r['user_id']),'display_name'=>$r['display_name'],'active_seconds'=>(int)$r['active_seconds'],'arrival_deadline_at'=>$deadline,'arrival_source'=>$source] : $out+$this->metrics($r)+$period+[
            'expected_seconds'=>(int)$r['expected_seconds'],'first_activity_time'=>$r['first_activity_time'],
            'productivity_pct'=>$r['productivity_pct']===null?null:round((float)$r['productivity_pct'],2),'constancy_pct'=>$r['constancy_pct']===null?null:round((float)$r['constancy_pct'],2),
            'deep_work_sessions'=>(int)$r['deep_work_sessions'],'longest_focus_streak_seconds'=>(int)$r['longest_focus_streak_seconds'],
            'simulated_seconds'=>$r['simulated_seconds']===null?null:(int)$r['simulated_seconds'],
            'locked_seconds'=>$r['locked_seconds']===null?null:(int)$r['locked_seconds']];
    }
    private function apps(string $from,string $to): array
    {
        [$scope,$args]=$this->filter($_GET);
        // Del resumen diario por aplicacion (episode_daily), no de episodes: sumar los episodios de un dia de ~160 personas
        // tardaba minutos en el servidor (2026-11-24). Mismo dia local y mismo recorte que calcula ProductivityWorker, sin
        // ventanas de sistema (no las guarda); el dia de hoy se ve con el atraso del calculo (cada 10 min).
        // Por aplicacion: activo (teclado/raton) e inactivo (ventana al frente sin uso) por separado; orden por uso activo.
        $rows=$this->db->run("SELECT process_name,active_seconds,idle_seconds,active_seconds+idle_seconds total_seconds,sessions,users_count,SUM(active_seconds+idle_seconds) OVER () all_seconds
            FROM (SELECT e.process_name,SUM(e.active_seconds) active_seconds,SUM(e.idle_seconds) idle_seconds,SUM(e.episode_count) sessions,COUNT(DISTINCT e.user_id) users_count
            FROM episode_daily e JOIN user_assignments a ON a.tenant_id=e.tenant_id AND a.id=e.user_assignment_id AND a.user_id=e.user_id
            WHERE e.tenant_id=? AND e.day>=? AND e.day<? AND $scope
              -- Ventanas de sistema (Keeper, pantalla de bloqueo; 0056) fuera tambien de los dias importados de K3.
              AND NOT EXISTS (SELECT 1 FROM app_classification k WHERE k.tenant_id=0x00000000000040008000000000000001 AND k.process_name=e.process_name AND k.category='system')
              GROUP BY e.process_name) apps
            ORDER BY active_seconds DESC,total_seconds DESC,process_name LIMIT ?",[$this->c['tenant_id'],$from,$to,...$args,(int)($_GET['limit']??20)])->fetchAll();
        // app: nombre legible (AppNames, 2026-11-17); process_name sigue siendo el proceso tal cual.
        $names=new AppNames($this->db,$this->c['tenant_id']);
        return AdminApi::response(['from'=>$from,'to'=>$to,'total_seconds'=>(int)($rows[0]['all_seconds']??0),'data'=>array_map(static fn($r)=>['process_name'=>$r['process_name'],'app'=>$names->name($r['process_name']),'total_seconds'=>(int)$r['total_seconds'],'active_seconds'=>(int)$r['active_seconds'],'idle_seconds'=>(int)$r['idle_seconds'],'sessions'=>(int)$r['sessions'],'users_count'=>(int)$r['users_count'],'percent_total'=>$r['all_seconds']>0?round(100*$r['total_seconds']/$r['all_seconds'],2):0],$rows)]);
    }
}
