<?php
declare(strict_types=1);
use Keeper\{Database,SmtpMailer,SourceHealth,Util};

// Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md): correo SMTP con un
// servidor falso, episodios de caida y freno, cada correo una sola vez, comando del cron y campana del panel.
function sourceHealthTests(Database $db): void
{
    smtpMailerTests();
}

/** Servidor SMTP falso: respuestas guionadas; registra lo escrito, si se subio a TLS y si se cerro. */
function smtpFake(array $replies, array &$log): callable
{
    return function (string $host, int $port) use (&$replies, &$log): array {
        $log = ['host' => $host, 'port' => $port, 'writes' => [], 'tls' => false, 'closed' => false];
        return [
            'read' => function () use (&$replies): string { if ($replies === []) { throw new RuntimeException('smtp_closed'); } return array_shift($replies); },
            'write' => function (string $data) use (&$log): void { $log['writes'][] = $data; },
            'tls' => function () use (&$log): void { $log['tls'] = true; },
            'close' => function () use (&$log): void { $log['closed'] = true; },
        ];
    };
}

function smtpMailerTests(): void
{
    $before = $GLOBALS['checks'];
    $env = ['ALERT_SMTP_HOST' => 'smtp.example.test', 'ALERT_SMTP_PORT' => '587', 'ALERT_SMTP_USER' => 'avisos@example.test', 'ALERT_SMTP_PASS' => 'clave-de-prueba',
        'ALERT_MAIL_FROM' => 'avisos@example.test', 'ALERT_MAIL_TO' => 'ops@example.test, otro@example.test', 'ORIGIN' => 'https://keeper.test'];
    $config = fn (array $over) => SmtpMailer::config(fn (string $name): string => ($over + $env)[$name] ?? '');
    $cfg = $config([]);
    check($cfg === ['host' => 'smtp.example.test', 'port' => 587, 'user' => 'avisos@example.test', 'pass' => 'clave-de-prueba', 'from' => 'avisos@example.test',
        'to' => ['ops@example.test', 'otro@example.test'], 'helo' => 'keeper.test'], 'configuration read from KEEPER_ALERT_*');
    check($config(['ALERT_SMTP_PASS' => '']) === null && $config(['ALERT_MAIL_TO' => '']) === null && $config(['ALERT_SMTP_PORT' => 'x']) === null, 'incomplete configuration: no mail');
    check($config(['ALERT_MAIL_TO' => "ops@example.test\r\nBcc: x@example.test"]) === null && $config(['ALERT_MAIL_FROM' => 'no-es-correo']) === null, 'addresses with line breaks or invalid are refused');

    $ok587 = ['220 smtp.example.test listo', '250-smtp.example.test hola', '250-STARTTLS', '250 AUTH LOGIN PLAIN', '220 adelante',
        '250-smtp.example.test hola', '250 AUTH LOGIN PLAIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok', '250 remitente ok', '250 destino ok', '251 destino ok', '354 enviar', '250 en cola', '221 adios'];
    $log = [];
    (new SmtpMailer($cfg, smtpFake($ok587, $log)))->send('Keeper: prueba ñ con tilde', "Línea uno\r\nLínea dos\r\n");
    $w = $log['writes'];
    check($log['host'] === 'smtp.example.test' && $log['port'] === 587 && $log['tls'] && $log['closed'], '587: STARTTLS before credentials, connection closed');
    check(array_slice($w, 0, 6) === ["EHLO keeper.test\r\n", "STARTTLS\r\n", "EHLO keeper.test\r\n", "AUTH LOGIN\r\n", base64_encode('avisos@example.test') . "\r\n", base64_encode('clave-de-prueba') . "\r\n"], 'EHLO, STARTTLS, EHLO again and AUTH LOGIN');
    check(array_slice($w, 6, 4) === ["MAIL FROM:<avisos@example.test>\r\n", "RCPT TO:<ops@example.test>\r\n", "RCPT TO:<otro@example.test>\r\n", "DATA\r\n"] && $w[11] === "QUIT\r\n", 'sender, every recipient, data and quit');
    $msg = $w[10];
    [$head, $body] = explode("\r\n\r\n", $msg, 2);
    check(str_ends_with($msg, "\r\n.\r\n") && !preg_match("/(?<!\r)\n/", $msg), 'message ends with the dot line and uses CRLF only');
    preg_match('/^Subject: (.+?)\r\nMessage-ID:/ms', $head, $m);
    check(mb_decode_mimeheader(str_replace("\r\n", '', $m[1] ?? '')) === 'Keeper: prueba ñ con tilde', 'subject encoded in UTF-8');
    check(str_contains($head, "\r\nTo: ops@example.test, otro@example.test\r\n") && str_contains($head, 'Content-Type: text/plain; charset=UTF-8') && str_contains($head, 'Content-Transfer-Encoding: base64')
        && base64_decode(str_replace("\r\n", '', substr($body, 0, -5))) === "Línea uno\r\nLínea dos\r\n", 'body in base64 with the text');

    $ok465 = ['220 listo', '250-hola', '250 AUTH LOGIN', '334 VXNlcm5hbWU6', '334 UGFzc3dvcmQ6', '235 ok', '250 ok', '250 ok', '250 ok', '354 enviar', '250 en cola', '221 adios'];
    (new SmtpMailer(['port' => 465] + $cfg, smtpFake($ok465, $log)))->send('a', 'b');
    check($log['port'] === 465 && !$log['tls'] && !in_array("STARTTLS\r\n", $log['writes'], true), '465: TLS from the start, no STARTTLS');

    $fail = function (array $replies) use ($cfg, &$log): string {
        try { (new SmtpMailer($cfg, smtpFake($replies, $log)))->send('a', 'b'); return 'sent'; } catch (RuntimeException $e) { return $e->getMessage(); }
    };
    check($fail(['220 listo', '250-hola', '250 AUTH LOGIN']) === 'smtp_no_starttls' && !in_array(base64_encode('clave-de-prueba') . "\r\n", $log['writes'], true), 'without STARTTLS on 587 no credentials are sent');
    $e = $fail(['220 listo', '250-hola', '250 STARTTLS', '220 adelante', '250 hola', '334 x', '334 y', '535 credenciales malas']);
    check($e === 'smtp_auth_535' && !str_contains($e, 'clave') && $log['closed'], 'refused login: error code without the password, connection closed');
    check($fail(['421 ocupado']) === 'smtp_greeting_421', 'a 4xx greeting fails');
    check($fail(['220 listo', '250-hola', '250 STARTTLS', '220 adelante', '250 hola', '334 x', '334 y', '235 ok', '250 ok', '550 no existe']) === 'smtp_rcpt_550', 'a refused recipient fails');
    echo 'PASS smtp mailer (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
