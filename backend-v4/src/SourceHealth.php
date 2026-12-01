<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md). Lo corre
 * config/source-health.php cada 10 minutos. Cada caida o freno es una fila de source_alerts: se abre una vez, se cierra con
 * la primera vuelta buena y cada correo (apertura y cierre) sale una sola vez.
 */
final class SourceHealth
{
    /** Sin vuelta buena por 2 horas = caida (Koichi 2026-12-01, «Si, con 2 horas»): 12 vueltas del cron de 10 minutos. */
    public const STALE_SECONDS = 7200;
    /** Un correo que no sale se reintenta en cada pasada; a las 24 horas del evento queda failed. */
    public const MAIL_RETRY_SECONDS = 86400;
    /** Vuelta buena: aplicada y sin error (tampoco de las entradas por puerta, que no frenan la vuelta). */
    private const GOOD = "status='applied' AND error_code IS NULL";
    /** Vueltas reales del cron o del panel: una simulacion lanzada a mano no cuenta (misma regla que EngineHealthWorker::sync). */
    private const REAL = "simulate=FALSE AND status<>'running'";
    /** Las fuentes que corre el cron (DataSync::due), solo en vivo: una en simulacion nunca tiene vueltas aplicadas. */
    private const WATCHED = "s.active=TRUE AND s.kind='rest' AND s.interval_minutes IS NOT NULL AND s.mode='live'
        AND EXISTS (SELECT 1 FROM tenant_features f WHERE f.tenant_id=s.tenant_id AND f.feature_code='one')";

    /** @param null|callable(string $subject, string $body): void $mail null = correo sin configurar (solo la campana). */
    public function __construct(private Database $db, private $mail = null, private string $origin = '') {}

    /** Una pasada sobre todas las empresas ($tenant limita a una: pruebas). Dos pasadas a la vez: la segunda no hace nada. */
    public function check(\DateTimeImmutable $now, ?string $tenant = null): array
    {
        if ((int) ($this->db->one("SELECT GET_LOCK('source-health',0) l")['l'] ?? 0) !== 1) { return ['skipped' => true]; }
        try {
            $out = ['sources' => 0, 'opened' => 0, 'closed' => 0, 'mailed' => 0, 'mail_failed' => 0];
            [$filter, $args] = $tenant === null ? ['', []] : [' AND s.tenant_id=?', [$tenant]];
            // Una fuente que dejo de vigilarse (inactiva, en simulacion, sin la funcion One): su episodio abierto ya no aplica.
            $this->db->run('DELETE a FROM source_alerts a JOIN data_sources s ON s.tenant_id=a.tenant_id AND s.id=a.source_id WHERE a.closed_at IS NULL AND NOT (' . self::WATCHED . ')' . $filter, $args);
            $at = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            foreach ($this->db->run('SELECT s.tenant_id,s.id,s.created_at FROM data_sources s WHERE ' . self::WATCHED . $filter . ' ORDER BY s.tenant_id,s.id', $args)->fetchAll() as $s) {
                [$opened, $closed] = $this->db->transaction(fn (): array => $this->evaluate($s, $now, $at));
                $out['sources']++; $out['opened'] += $opened; $out['closed'] += $closed;
            }
            [$out['mailed'], $out['mail_failed'], $error] = $this->mailPending($now, $filter, $args);
            if ($error !== null) { $out['mail_error'] = $error; }
            return $out;
        } finally {
            $this->db->run("DO RELEASE_LOCK('source-health')");
        }
    }

    /** Cierra, actualiza y abre los episodios de una fuente. Devuelve [abiertos, cerrados]. */
    private function evaluate(array $s, \DateTimeImmutable $now, string $at): array
    {
        $key = [$s['tenant_id'], $s['id']];
        $good = $this->db->one('SELECT MAX(finished_at) t FROM sync_runs WHERE tenant_id=? AND source_id=? AND ' . self::GOOD, $key)['t'];
        $last = $this->db->one('SELECT status,error_code,blocked_reason FROM sync_runs WHERE tenant_id=? AND source_id=? AND ' . self::REAL . ' ORDER BY started_at DESC,id DESC LIMIT 1', $key);
        $error = $last === null || ($last['status'] === 'applied' && $last['error_code'] === null) ? null : ($last['error_code'] ?? $last['blocked_reason'] ?? $last['status']);
        $mail = $this->mail === null ? 'skipped' : 'pending';
        $open = []; $opened = 0; $closed = 0;
        foreach ($this->db->run('SELECT id,kind,last_good_at FROM source_alerts WHERE tenant_id=? AND source_id=? AND closed_at IS NULL FOR UPDATE', $key)->fetchAll() as $a) {
            if ($good !== null && ($a['last_good_at'] === null || $good > $a['last_good_at'])) {
                // Recuperada. Correo de cierre solo si salio el de apertura; uno de apertura aun pendiente ya no se manda.
                // close_mail va antes que open_mail: MySQL asigna de izquierda a derecha y close_mail lee el open_mail original.
                // closed_at = fin de la vuelta buena (no la hora de la pasada): la duracion se mide desde last_good_at.
                $this->db->run("UPDATE source_alerts SET closed_at=?,failed_runs=?,close_mail=IF(open_mail='sent',?,'skipped'),open_mail=IF(open_mail='pending','skipped',open_mail),mail_attempts=0 WHERE tenant_id=? AND id=?",
                    [$good, $this->failed($s, $a['last_good_at'], $good), $mail, $s['tenant_id'], $a['id']]);
                $closed++;
                continue;
            }
            $this->db->run('UPDATE source_alerts SET failed_runs=?,last_error=COALESCE(?,last_error) WHERE tenant_id=? AND id=?', [$this->failed($s, $a['last_good_at'], null), $error, $s['tenant_id'], $a['id']]);
            $open[$a['kind']] = true;
        }
        if ($last !== null && $last['status'] === 'blocked' && !isset($open['blocked'])) {
            $this->open($s, 'blocked', $at, $good, $last['blocked_reason'] ?? 'blocked', $mail);
            $open['blocked'] = true; $opened++;
        }
        // Sin ninguna vuelta buena: cuenta desde que se creo la fuente. Con un freno abierto no se abre ademas una caida.
        $since = (new \DateTimeImmutable($good ?? $s['created_at'], new \DateTimeZone('UTC')))->getTimestamp();
        if ($open === [] && $now->getTimestamp() - $since >= self::STALE_SECONDS) {
            $this->open($s, 'stale', $at, $good, $error, $mail);
            $opened++;
        }
        return [$opened, $closed];
    }

    private function open(array $s, string $kind, string $at, ?string $good, ?string $error, string $mail): void
    {
        $this->db->run('INSERT INTO source_alerts (tenant_id,id,source_id,kind,opened_at,last_good_at,last_error,failed_runs,open_mail) VALUES (?,?,?,?,?,?,?,?,?)',
            [$s['tenant_id'], Util::bin(Util::uuid()), $s['id'], $kind, $at, $good, $error === null ? null : mb_substr($error, 0, 80), $this->failed($s, $good, null), $mail]);
    }

    /** Vueltas que no fueron buenas entre $since y $until (sin limite si son null). */
    private function failed(array $s, ?string $since, ?string $until): int
    {
        return (int) $this->db->one('SELECT COUNT(*) n FROM sync_runs WHERE tenant_id=? AND source_id=? AND started_at>? AND started_at<? AND ' . self::REAL . ' AND NOT (' . self::GOOD . ')',
            [$s['tenant_id'], $s['id'], $since ?? '1000-01-01 00:00:00', $until ?? '9999-12-31 23:59:59'])['n'];
    }

    /** Correos pendientes, fuera de la transaccion del estado (SMTP puede tardar). Devuelve [enviados, fallidos, ultimo error]. */
    private function mailPending(\DateTimeImmutable $now, string $filter, array $args): array
    {
        $sent = 0; $failed = 0; $error = null;
        $rows = $this->db->run("SELECT a.*,s.name source_name,s.created_at source_created,t.name tenant_name,t.timezone FROM source_alerts a
            JOIN data_sources s ON s.tenant_id=a.tenant_id AND s.id=a.source_id JOIN tenants t ON t.tenant_id=a.tenant_id
            WHERE (a.open_mail='pending' OR a.close_mail='pending')$filter ORDER BY a.opened_at", $args)->fetchAll();
        foreach ($rows as $a) {
            $field = $a['open_mail'] === 'pending' ? 'open_mail' : 'close_mail';
            $event = $field === 'open_mail' ? $a['opened_at'] : $a['closed_at'];
            if ($this->mail === null || $now->getTimestamp() - self::ts($event) > self::MAIL_RETRY_SECONDS) {
                $this->db->run("UPDATE source_alerts SET $field=? WHERE tenant_id=? AND id=?", [$this->mail === null ? 'skipped' : 'failed', $a['tenant_id'], $a['id']]);
                continue;
            }
            try {
                [$subject, $body] = $this->compose($a, $field === 'close_mail', $now);
                ($this->mail)($subject, $body);
                $this->db->run("UPDATE source_alerts SET $field='sent',mail_attempts=0 WHERE tenant_id=? AND id=?", [$a['tenant_id'], $a['id']]);
                $sent++;
            } catch (\Throwable $e) {
                $this->db->run('UPDATE source_alerts SET mail_attempts=mail_attempts+1 WHERE tenant_id=? AND id=?', [$a['tenant_id'], $a['id']]);
                $failed++; $error = CronRun::clean($e->getMessage());
            }
        }
        return [$sent, $failed, $error];
    }

    /** Asunto y cuerpo sin datos de personas: empresa, fuente, que paso, desde cuando, ultimo error, vueltas fallidas y enlace. */
    private function compose(array $a, bool $closed, \DateTimeImmutable $now): array
    {
        $since = $a['kind'] === 'blocked' ? $a['opened_at'] : ($a['last_good_at'] ?? $a['source_created']);
        $hours = intdiv(max(0, $now->getTimestamp() - self::ts($since)), 3600);
        [$what, $tail] = match (true) {
            $closed => ['La fuente volvió a sincronizar.', ' volvió a sincronizar'],
            $a['kind'] === 'blocked' => ['Una vuelta quedó frenada y espera aprobación.', ' tiene una vuelta frenada'],
            default => ["La fuente lleva $hours h sin una vuelta buena.", " lleva $hours h sin sincronizar"],
        };
        $local = (new \DateTimeImmutable($since, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($a['timezone']))->format('Y-m-d H:i');
        $lines = ['Empresa: ' . $a['tenant_name'], 'Fuente: ' . $a['source_name'], 'Qué pasó: ' . $what, 'Desde: ' . substr($since, 0, 16) . " UTC ($local {$a['timezone']})",
            'Último error: ' . ($a['last_error'] ?? 'ninguno'), 'Vueltas fallidas: ' . $a['failed_runs']];
        if ($closed) { $lines[] = 'Duración: ' . self::duration(self::ts($a['closed_at']) - self::ts($since)); }
        $lines[] = 'Revisar: ' . rtrim($this->origin, '/') . '/fuentes.php';
        return ['Keeper: ' . $a['source_name'] . $tail . ' (' . $a['tenant_name'] . ')', implode("\r\n", $lines) . "\r\n"];
    }

    private static function ts(string $utc): int { return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp(); }

    private static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds); $d = intdiv($seconds, 86400); $h = intdiv($seconds % 86400, 3600); $m = intdiv($seconds % 3600, 60);
        return ($d > 0 ? "$d d " : '') . ($d > 0 || $h > 0 ? "$h h " : '') . "$m min";
    }
}
