<?php
declare(strict_types=1);
// Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md).
// Cron: 5-59/10 * * * * (minutos 5, 15, 25...: cinco minutos despues de sync-cron.php).
// Correo (opcional): KEEPER_ALERT_SMTP_HOST, KEEPER_ALERT_SMTP_PORT, KEEPER_ALERT_SMTP_USER, KEEPER_ALERT_SMTP_PASS,
// KEEPER_ALERT_MAIL_FROM y KEEPER_ALERT_MAIL_TO; sin ellas, solo la campana del panel.
// --test-mail: manda un correo de prueba con esa configuracion y termina (no toca los avisos).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/bootstrap.php';
use Keeper\{Config,CronRun,Database,SmtpMailer,SourceHealth,Util};
$smtp = SmtpMailer::fromConfig();
if (in_array('--test-mail', array_slice($argv, 1), true)) {
    if ($smtp === null) { fwrite(STDERR, "mail_not_configured\n"); exit(1); }
    try {
        $smtp->send('Keeper: correo de prueba del aviso de fuentes', "Si llega este correo, el aviso de fuentes de Keeper puede escribir a esta dirección.\r\n");
        echo "test_mail_sent\n"; exit(0);
    } catch (Throwable $e) { fwrite(STDERR, 'test_mail_failed: ' . CronRun::clean($e->getMessage()) . PHP_EOL); exit(1); }
}
$db = null;
try {
    $db = new Database(); CronRun::start($db, 'source_alerts');
    $mail = $smtp === null ? null : static function (string $subject, string $body) use ($smtp): void { $smtp->send($subject, $body); };
    $result = (new SourceHealth($db, $mail, Config::get('ORIGIN')))->check(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    echo Util::json($result + ['mail' => $smtp === null ? 'not_configured' : 'configured']) . PHP_EOL;
    if (isset($result['skipped'])) { CronRun::skipped($db, 'source_alerts'); }
    elseif (isset($result['source_errors'])) {
        // Una fuente que no se pudo evaluar es una falla del aviso: Salud del servidor debe verla, no un «ok».
        CronRun::failed($db, 'source_alerts', 'SourceError', $result['source_errors'] . ' fuente(s) sin evaluar: ' . $result['source_error']);
        fwrite(STDERR, 'source_alerts_failed: SourceError: ' . $result['source_error'] . PHP_EOL); exit(1);
    } else { CronRun::ok($db, 'source_alerts'); }
} catch (Throwable $e) {
    try { CronRun::fail($db ?? new Database(), 'source_alerts', $e); } catch (Throwable) {}
    fwrite(STDERR, 'source_alerts_failed: ' . get_class($e) . ': ' . CronRun::clean($e->getMessage()) . PHP_EOL); exit(1);
}
