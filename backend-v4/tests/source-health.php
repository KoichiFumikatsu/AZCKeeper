<?php
declare(strict_types=1);
use Keeper\{Database,SmtpMailer,SourceHealth,Util};

// Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md): correo SMTP con un
// servidor falso, episodios de caida y freno, cada correo una sola vez, comando del cron y campana del panel.
function sourceHealthTests(Database $db): void
{
    smtpMailerTests();
    sourceHealthStateTests($db);
    sourceHealthMailTests($db);
    sourceHealthCronTests($db);
    sourceHealthPanelTests($db);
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
    $msg = SmtpMailer::message($cfg, "Asunto\r\nBcc: x@example.test", 'b', 'Mon, 01 Dec 2026 00:00:00 +0000', '<id@example.test>');
    check(!str_contains($msg, "\r\nBcc:") && str_contains($msg, "\r\nSubject: Asunto Bcc: x@example.test\r\n"), 'control characters in the subject become spaces');
    echo 'PASS smtp mailer (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

/** Empresa aislada (con todas las funciones) y su fuente vigilada «AZC One», creada hace 30 dias. $run guarda una vuelta que empieza y termina en $at. */
function sourceHealthFixture(Database $db, DateTimeImmutable $now): array
{
    $u = secondTenant($db); $t = $u['tenant_id']; $s = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'AZC One','rest','x',10,'live',TRUE,?)",
        [$t, $s, $now->modify('-30 days')->format('Y-m-d H:i:s.u')]);
    $run = function (string $status, DateTimeImmutable $at, ?string $error = null, ?string $blocked = null) use ($db, $t, $s): void {
        $time = $at->format('Y-m-d H:i:s.u');
        $db->run("INSERT INTO sync_runs (tenant_id,id,source_id,kind,trigger_kind,simulate,status,started_at,finished_at,blocked_reason,error_code) VALUES (?,?,?,'incremental','schedule',0,?,?,?,?,?)",
            [$t, Util::bin(Util::uuid()), $s, $status, $time, $time, $blocked, $error]);
    };
    return [$u, $t, $s, $run];
}

function sourceHealthStateTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    [, $t, $s, $run] = sourceHealthFixture($db, $now);
    $h = new SourceHealth($db, null, 'https://keeper.test');
    $rows = fn () => $db->run('SELECT kind,closed_at IS NULL abierta,last_good_at,last_error,failed_runs,open_mail,close_mail FROM source_alerts WHERE tenant_id=? AND source_id=? ORDER BY opened_at,kind', [$t, $s])->fetchAll();
    // Fuentes de la misma empresa que no se vigilan (en simulacion, inactiva, sin intervalo); ninguna tuvo una vuelta buena.
    foreach ([["'simulate'", 'TRUE', '10'], ["'live'", 'FALSE', '10'], ["'live'", 'TRUE', 'NULL']] as [$mode, $active, $interval]) {
        $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'no vigilada','rest','x',$interval,$mode,$active,?)",
            [$t, Util::bin(Util::uuid()), $now->modify('-30 days')->format('Y-m-d H:i:s.u')]);
    }
    $run('applied', $now->modify('-2 hours +1 minute'));
    $run('failed', $now->modify('-10 minutes'), 'source_http_401');
    check($h->check($now, $t) === ['sources' => 1, 'opened' => 0, 'closed' => 0, 'mailed' => 0, 'mail_failed' => 0] && $rows() === [], '1 h 59 min without a good round: no alert; unwatched sources ignored');
    check($h->check($now->modify('+1 minute'), $t)['opened'] === 1, 'at 2 h an outage opens');
    $a = $rows();
    check(count($a) === 1 && $a[0]['kind'] === 'stale' && (int) $a[0]['abierta'] === 1 && $a[0]['last_error'] === 'source_http_401' && (int) $a[0]['failed_runs'] === 1
        && $a[0]['open_mail'] === 'skipped' && $a[0]['close_mail'] === null && $a[0]['last_good_at'] !== null, 'one outage with the last error; without mail configured the mail is skipped');
    check($h->check($now->modify('+11 minutes'), $t)['opened'] === 0 && count($rows()) === 1, 'the next pass does not open another one');
    // Vuelta aplicada pero con error de las entradas por puerta: no es buena.
    $run('applied', $now->modify('+20 minutes'), 'door_events_invalid_envelope');
    $h->check($now->modify('+21 minutes'), $t);
    $a = $rows();
    check(count($a) === 1 && (int) $a[0]['abierta'] === 1 && (int) $a[0]['failed_runs'] === 2 && $a[0]['last_error'] === 'door_events_invalid_envelope', 'an applied round with a door error is not good');
    // Una simulacion lanzada a mano no es una vuelta del cron: no cuenta como fallida, no cambia el ultimo error ni abre un freno.
    foreach ([['blocked', 'too_many_deactivations', '+25 minutes'], ['simulated', null, '+26 minutes']] as [$status, $reason, $when]) {
        $time = $now->modify($when)->format('Y-m-d H:i:s.u');
        $db->run("INSERT INTO sync_runs (tenant_id,id,source_id,kind,trigger_kind,simulate,status,started_at,finished_at,blocked_reason) VALUES (?,?,?,'full','manual',1,?,?,?,?)", [$t, Util::bin(Util::uuid()), $s, $status, $time, $time, $reason]);
    }
    $r = $h->check($now->modify('+27 minutes'), $t);
    $a = $rows();
    check($r['opened'] === 0 && count($a) === 1 && (int) $a[0]['failed_runs'] === 2 && $a[0]['last_error'] === 'door_events_invalid_envelope', 'a manual simulation is neither a failed round nor a block');
    // Las vueltas manuales y la de aprobar no traen las entradas por puerta: no cierran la caida ni cuentan como fallidas
    // (Koichi 2026-12-02, «Solo las del cron»).
    foreach (['manual' => '+28 minutes', 'approval' => '+29 minutes'] as $trigger => $when) {
        $time = $now->modify($when)->format('Y-m-d H:i:s.u');
        $db->run("INSERT INTO sync_runs (tenant_id,id,source_id,kind,trigger_kind,simulate,status,started_at,finished_at) VALUES (?,?,?,'incremental',?,0,'applied',?,?)", [$t, Util::bin(Util::uuid()), $s, $trigger, $time, $time]);
    }
    $r = $h->check($now->modify('+29 minutes +30 seconds'), $t);
    $a = $rows();
    check($r['closed'] === 0 && (int) $a[0]['abierta'] === 1 && (int) $a[0]['failed_runs'] === 2 && $a[0]['last_error'] === 'door_events_invalid_envelope', 'a manual or approval round neither closes the outage nor counts as failed');
    // Recuperada con la primera vuelta buena del cron (aunque la pasada vea dos).
    $run('applied', $now->modify('+30 minutes'));
    $run('applied', $now->modify('+35 minutes'));
    check($h->check($now->modify('+36 minutes'), $t)['closed'] === 1, 'the first good round closes it');
    $a = $rows();
    check((int) $a[0]['abierta'] === 0 && (int) $a[0]['failed_runs'] === 2 && $a[0]['close_mail'] === 'skipped', 'closed with the failed rounds; close mail skipped without configuration');
    $c = $db->one('SELECT closed_at,noticed_closed_at FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t, $s]);
    check($c['closed_at'] === $now->modify('+30 minutes')->format('Y-m-d H:i:s.u') && $c['noticed_closed_at'] === $now->modify('+36 minutes')->format('Y-m-d H:i:s.u'), 'closed at the end of the first good round, noticed at the pass');
    // Freno: avisa enseguida. Mientras la ultima vuelta siga frenada no se abre caida; si despues falla por otra cosa, si
    // (Koichi 2026-12-02). Una vuelta buena posterior cierra los dos.
    $run('blocked', $now->modify('+40 minutes'), null, 'too_many_deactivations');
    check($h->check($now->modify('+41 minutes'), $t)['opened'] === 1, 'a blocked round opens at once');
    $b = $rows()[1];
    check($b['kind'] === 'blocked' && (int) $b['abierta'] === 1 && $b['last_error'] === 'too_many_deactivations', 'blocked with its reason');
    $run('blocked', $now->modify('+3 hours'), null, 'too_many_deactivations');
    check($h->check($now->modify('+4 hours'), $t)['opened'] === 0 && count($rows()) === 2, 'while the last round is still blocked no outage opens');
    $run('failed', $now->modify('+4 hours +5 minutes'), 'source_http_401');
    $r = $h->check($now->modify('+4 hours +6 minutes'), $t);
    $a = $rows();
    check($r['opened'] === 1 && count($a) === 3 && $a[2]['kind'] === 'stale' && (int) $a[2]['abierta'] === 1 && $a[2]['last_error'] === 'source_http_401', 'a block that then fails for another reason opens an outage too');
    $run('applied', $now->modify('+4 hours +10 minutes'));
    $r = $h->check($now->modify('+4 hours +15 minutes'), $t);
    $a = $rows();
    check($r['closed'] === 2 && (int) $a[1]['abierta'] === 0 && (int) $a[2]['abierta'] === 0, 'a later good round closes both');
    // Fuente sin ninguna vuelta buena: cuenta desde su primera vuelta del cron; sin vueltas del cron no avisa (Koichi 2026-12-02).
    $fresh = Util::bin(Util::uuid());
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'Nueva','rest','x',10,'live',TRUE,?)",
        [$t, $fresh, $now->modify('-30 days')->format('Y-m-d H:i:s.u')]);
    $r = $h->check($now, $t);
    check($r['sources'] === 2 && $r['opened'] === 0, 'a source just switched to live, without cron rounds yet, does not alert');
    $first = $now->modify('-2 hours -5 minutes')->format('Y-m-d H:i:s.u');
    $db->run("INSERT INTO sync_runs (tenant_id,id,source_id,kind,trigger_kind,simulate,status,started_at,finished_at,error_code) VALUES (?,?,?,'full','schedule',0,'failed',?,?,'source_http_401')", [$t, Util::bin(Util::uuid()), $fresh, $first, $first]);
    $r = $h->check($now, $t);
    $n = $db->one('SELECT last_good_at,since_at,last_error,failed_runs FROM source_alerts WHERE tenant_id=? AND source_id=? AND closed_at IS NULL', [$t, $fresh]);
    check($r['opened'] === 1 && $n['last_good_at'] === null && $n['since_at'] === $first && $n['last_error'] === 'source_http_401' && (int) $n['failed_runs'] === 1, 'never a good round: counts from its first cron round');
    // Una fuente que deja de vigilarse pierde su episodio abierto; lo cerrado de las demas queda.
    $db->run("UPDATE data_sources SET mode='simulate' WHERE tenant_id=? AND id=?", [$t, $fresh]);
    $h->check($now, $t);
    check(!$db->one('SELECT 1 x FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t, $fresh]) && count($rows()) === 3, 'an unwatched source loses its open episode; closed history stays');
    // Una fuente descartada con episodios se puede borrar (sus episodios se van con ella).
    $db->run("INSERT INTO source_alerts (tenant_id,id,source_id,kind,opened_at,since_at,closed_at,noticed_closed_at,open_mail,close_mail) VALUES (?,?,?,'stale',UTC_TIMESTAMP(6)-INTERVAL 1 DAY,UTC_TIMESTAMP(6)-INTERVAL 1 DAY,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),'skipped','skipped')", [$t, Util::bin(Util::uuid()), $fresh]);
    $platform = sharedPlatform($db); $platform['tenant'] = $t;
    expect(adminRequest($platform, 'DELETE', '/data-sources/' . Util::id($fresh)), 204, 'delete a discarded source with episodes');
    check(!$db->one('SELECT 1 x FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t, $fresh]), 'its episodes go with it');
    // Sin la funcion One no se vigila; dos pasadas a la vez (mismo candado de esta base): la segunda no hace nada.
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='one'", [$t]);
    check($h->check($now->modify('+1 day'), $t)['sources'] === 0, 'a company without the One connection is not watched');
    $db->run("INSERT INTO tenant_features (tenant_id,feature_code) VALUES (?,'one')", [$t]);
    $lock = SourceHealth::lockName($db);
    check(str_starts_with($lock, 'source-health:') && strlen($lock) === 54, 'the lock name carries this database');
    $db->run('SELECT GET_LOCK(?,0)', [$lock]); $other = new Database();
    check((new SourceHealth($other))->check($now, $t) === ['skipped' => true], 'two passes at once: the second is skipped');
    $db->run('DO RELEASE_LOCK(?)', [$lock]);
    // Intervalo largo: avisa a los dos intervalos cuando eso pasa de 2 horas (Koichi 2026-12-02).
    [, $t5, $s5, $run5] = sourceHealthFixture($db, $now);
    $db->run('UPDATE data_sources SET interval_minutes=180 WHERE tenant_id=? AND id=?', [$t5, $s5]);
    $run5('applied', $now->modify('-3 hours'));
    check($h->check($now, $t5)['opened'] === 0 && $h->check($now->modify('+2 hours +59 minutes'), $t5)['opened'] === 0, 'a 3-hour source does not alert before two intervals');
    check($h->check($now->modify('+3 hours'), $t5)['opened'] === 1, 'and alerts at two intervals (6 h)');
    echo 'PASS source health state (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function sourceHealthMailTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $sent = []; $down = false;
    $mail = function (string $subject, string $body) use (&$sent, &$down): void { if ($down) { throw new RuntimeException('smtp_connect'); } $sent[] = [$subject, $body]; };
    $h = new SourceHealth($db, $mail, 'https://keeper.test/');
    [, $t, $s, $run] = sourceHealthFixture($db, $now);
    $alert = fn () => $db->one('SELECT open_mail,close_mail,mail_attempts FROM source_alerts WHERE tenant_id=? AND source_id=? ORDER BY opened_at DESC LIMIT 1', [$t, $s]);
    $run('applied', $now->modify('-3 hours'));
    $run('failed', $now->modify('-10 minutes'), 'source_http_401');
    $down = true;
    $r = $h->check($now, $t);
    $a = $alert();
    check($r['opened'] === 1 && $r['mailed'] === 0 && $r['mail_failed'] === 1 && $r['mail_error'] === 'smtp_connect' && $a['open_mail'] === 'pending' && $a['close_mail'] === null
        && (int) $a['mail_attempts'] === 1 && $sent === [], 'a mail that fails stays pending with one attempt');
    $down = false;
    check($h->check($now->modify('+10 minutes'), $t)['mailed'] === 1 && count($sent) === 1 && $alert()['open_mail'] === 'sent', 'the retry sends it');
    [$subject, $body] = $sent[0];
    check($subject === 'Keeper: AZC One lleva 3 h sin sincronizar (smoke isolated tenant)', 'subject: source, hours and company ' . $subject);
    check(str_contains($body, "Empresa: smoke isolated tenant\r\nFuente: AZC One\r\nQué pasó: La fuente lleva 3 h sin una vuelta buena.\r\n") && str_contains($body, "Último error: source_http_401\r\n")
        && str_contains($body, "Vueltas fallidas: 1\r\n") && str_contains($body, 'Desde: ' . $now->modify('-3 hours')->format('Y-m-d H:i') . ' UTC (') && str_ends_with($body, "Revisar: https://keeper.test/fuentes.php\r\n"), 'body without personal data, with the link');
    check($h->check($now->modify('+20 minutes'), $t)['mailed'] === 0 && count($sent) === 1, 'sent once');
    $run('applied', $now->modify('+25 minutes'));
    $r = $h->check($now->modify('+30 minutes'), $t);
    check($r['closed'] === 1 && $r['mailed'] === 1 && $alert()['close_mail'] === 'sent', 'recovery mailed once');
    [$subject, $body] = $sent[1];
    check($subject === 'Keeper: AZC One volvió a sincronizar (smoke isolated tenant)' && str_contains($body, "Duración: 3 h 25 min\r\n") && str_contains($body, "Vueltas fallidas: 1\r\n"), 'recovery says how long and how many rounds failed');
    $run('blocked', $now->modify('+40 minutes'), null, 'too_many_deactivations');
    $h->check($now->modify('+41 minutes'), $t);
    $last = end($sent);
    check($last[0] === 'Keeper: AZC One tiene una vuelta frenada (smoke isolated tenant)' && str_contains($last[1], "Último error: too_many_deactivations\r\n"), 'blocked mail with its reason');
    // Un correo que no sale en 24 horas queda failed, sin otro intento.
    [, $t2, $s2, $run2] = sourceHealthFixture($db, $now);
    $run2('applied', $now->modify('-3 hours'));
    $down = true; $h->check($now, $t2);
    $h->check($now->modify('+24 hours +1 minute'), $t2);
    $x = $db->one('SELECT open_mail,mail_attempts FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t2, $s2]);
    check($x['open_mail'] === 'failed' && (int) $x['mail_attempts'] === 1, 'after 24 hours the mail is given up without another attempt');
    $down = false; $h->check($now->modify('+25 hours'), $t2);
    check($db->one('SELECT open_mail FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t2, $s2])['open_mail'] === 'failed', 'failed is final');
    // Una caida que termina antes de que salga su correo no manda ninguno.
    [, $t3, $s3, $run3] = sourceHealthFixture($db, $now);
    $run3('applied', $now->modify('-3 hours'));
    $down = true; $h->check($now, $t3);
    $run3('applied', $now->modify('+5 minutes'));
    $down = false; $count = count($sent);
    $h->check($now->modify('+10 minutes'), $t3);
    check($db->one('SELECT open_mail,close_mail FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t3, $s3]) === ['open_mail' => 'skipped', 'close_mail' => 'skipped'] && count($sent) === $count, 'an outage that ends before its mail left sends nothing');
    // Un correo que no se puede armar (zona horaria invalida de la empresa) cuenta como fallido y no frena la pasada.
    [, $t4, $s4, $run4] = sourceHealthFixture($db, $now);
    $run4('applied', $now->modify('-3 hours'));
    $db->run("UPDATE tenants SET timezone='Invalida/Zona' WHERE tenant_id=?", [$t4]);
    $r = $h->check($now, $t4);
    $db->run("UPDATE tenants SET timezone='America/Bogota' WHERE tenant_id=?", [$t4]);
    check($r['opened'] === 1 && $r['mail_failed'] === 1 && $db->one('SELECT open_mail FROM source_alerts WHERE tenant_id=? AND source_id=?', [$t4, $s4])['open_mail'] === 'pending', 'a mail that cannot be built counts as failed instead of stopping the pass');
    // Nombres con saltos de linea (los escribe un administrador del cliente): no falsifican lineas del correo.
    [, $t6, , $run6] = sourceHealthFixture($db, $now);
    $db->run('UPDATE tenants SET name=? WHERE tenant_id=?', ["Empresa\r\nRevisar: https://otro.example", $t6]);
    $run6('applied', $now->modify('-3 hours'));
    $down = false; $h->check($now, $t6);
    $last = end($sent);
    check($last[0] === 'Keeper: AZC One lleva 3 h sin sincronizar (Empresa Revisar: https://otro.example)' && str_contains($last[1], "Empresa: Empresa Revisar: https://otro.example\r\n")
        && substr_count($last[1], "\r\nRevisar: ") === 1, 'control characters in names become spaces');
    echo 'PASS source health mail (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function sourceHealthCronTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    // El comando corre como proceso aparte y lee el .env: con las variables vacias aqui, nunca hay correo en las pruebas
    // (Config::load no pisa una variable que ya existe).
    foreach (['SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'MAIL_FROM', 'MAIL_TO'] as $name) { putenv("KEEPER_ALERT_$name="); }
    $db->run("DELETE FROM cron_runs WHERE job='source_alerts'");
    [$exit, $err] = cronScript('source-health.php', []);
    $job = cronJob(Keeper\CronRun::health($db), 'source_alerts');
    check($exit === 0 && $err === '' && $job['status'] === 'ok' && $job['stale_after_minutes'] === 30 && $job['label'] === 'Aviso de fuentes caídas', 'the scheduled task runs and is seen in server health ' . $err);
    $db->run('RENAME TABLE source_alerts TO source_alerts_away');
    try { [$exit, $err] = cronScript('source-health.php', []); }
    finally { $db->run('RENAME TABLE source_alerts_away TO source_alerts'); }
    check($exit === 1 && str_starts_with($err, 'source_alerts_failed: PDOException') && cronJob(Keeper\CronRun::health($db), 'source_alerts')['status'] === 'failed', 'a failed pass is registered and exits with 1');
    [$exit, $err] = cronScript('source-health.php', ['--test-mail']);
    check($exit === 1 && trim($err) === 'mail_not_configured', 'test mail without configuration says so and sends nothing');
    // Una fuente que no se puede evaluar no frena a las demas, pero el trabajo queda failed (no «ok») y el comando sale con 1.
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    [, $tBad, $sBad, $runBad] = sourceHealthFixture($db, $now);
    [, $tOk, $sOk, $runOk] = sourceHealthFixture($db, $now);
    $runBad('applied', $now->modify('-3 hours'));
    $runOk('applied', $now->modify('-3 hours'));
    $db->pdo->exec("CREATE TRIGGER source_alerts_test_fail BEFORE INSERT ON source_alerts FOR EACH ROW BEGIN IF NEW.source_id = 0x" . bin2hex($sBad) . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fuente de prueba'; END IF; END");
    try { [$exit, $err] = cronScript('source-health.php', []); }
    finally { $db->pdo->exec('DROP TRIGGER IF EXISTS source_alerts_test_fail'); }
    $job = cronJob(Keeper\CronRun::health($db), 'source_alerts');
    check($exit === 1 && str_starts_with($err, 'source_alerts_failed: SourceError') && $job['status'] === 'failed', 'a source that cannot be evaluated marks the job failed ' . $err);
    check(!$db->one('SELECT 1 x FROM source_alerts WHERE tenant_id=? AND source_id=?', [$tBad, $sBad]) && (bool) $db->one('SELECT 1 x FROM source_alerts WHERE tenant_id=? AND source_id=? AND closed_at IS NULL', [$tOk, $sOk]), 'and the other sources are still evaluated');
    echo 'PASS source health cron ('. ($GLOBALS['checks'] - $before) . " assertions)\n";
}

function sourceHealthPanelTests(Database $db): void
{
    $before = $GLOBALS['checks'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    [$u, $t, , $run] = sourceHealthFixture($db, $now);
    $person = function (string $name) use ($db, $u, $t): array {
        $id = Util::bin(Util::uuid());
        $db->run('INSERT INTO users (tenant_id,id,display_name,firm_id,site_id,area_id,position_id,schedule_id) VALUES (?,?,?,?,?,?,?,?)', [$t, $id, $name, $u['firm_id'], $u['site_id'], $u['area_id'], $u['position_id'], $u['schedule_id']]);
        return ['tenant_id' => $t, 'id' => $id];
    };
    accessResetPreloginQuota();
    $viewer = adminFixture($db, $u, ['integraciones.ver']);
    $siteViewer = adminFixture($db, $person('integraciones de una sede'), ['integraciones.ver'], false, 'site', [$u['site_id']]);
    $reports = adminFixture($db, $person('solo reportes'), ['reportes.ver']);
    $get = fn (array $a, string $label) => expect(adminRequest($a, 'GET', '/notifications'), 200, $label);
    $byType = fn (array $n) => array_column($n['items'], null, 'type');
    $h = new SourceHealth($db, null, 'https://keeper.test');

    $n = $get($viewer, 'integrations viewer without episodes');
    check($n['available'] === ['data_sources'] && $n['items'] === [] && $n['badge_count'] === 0, 'section available to integraciones.ver, nothing pending');
    check(!in_array('data_sources', $get($siteViewer, 'site-scoped integrations')['available'], true), 'the Fuentes screen is company-wide: a site scope does not see it');
    check(!in_array('data_sources', $get($reports, 'reports only')['available'], true), 'without integraciones.ver the section is hidden');
    // Dos fuentes caidas: AZC One (ultima vuelta buena hace 5 h) y «Otra fuente» (nunca tuvo una; su primera vuelta del cron fue hace 30 dias).
    $otherSource = Util::bin(Util::uuid()); $monthAgo = $now->modify('-30 days')->format('Y-m-d H:i:s.u');
    $db->run("INSERT INTO data_sources (tenant_id,id,name,kind,config_ciphertext,interval_minutes,mode,active,created_at) VALUES (?,?,'Otra fuente','rest','x',10,'live',TRUE,?)", [$t, $otherSource, $monthAgo]);
    $db->run("INSERT INTO sync_runs (tenant_id,id,source_id,kind,trigger_kind,simulate,status,started_at,finished_at,error_code) VALUES (?,?,?,'full','schedule',0,'failed',?,?,'source_http_401')", [$t, Util::bin(Util::uuid()), $otherSource, $monthAgo, $monthAgo]);
    $run('applied', $now->modify('-5 hours'));
    $run('failed', $now->modify('-150 minutes'), 'source_http_401');
    $h->check($now->modify('-2 hours'), $t);
    $n = $get($viewer, 'two sources down');
    check(($byType($n)['source_down'] ?? null) === ['type' => 'source_down', 'group' => 'alerts', 'count' => 2, 'unseen' => true, 'title' => '2 fuentes llevan horas sin sincronizar', 'href' => '/fuentes.php']
        && $n['badge_count'] === 2, 'open outages are alerts that count one per source');
    // AZC One se recupera; la otra sigue caida.
    $run('applied', $now->modify('-1 hour'));
    $h->check($now, $t);
    $n = $get($viewer, 'one recovered');
    check($byType($n)['source_down']['count'] === 1 && $byType($n)['source_down']['title'] === 'Otra fuente lleva 720 h sin sincronizar', 'a single source by name and hours');
    check(($byType($n)['source_recovered'] ?? null) === ['type' => 'source_recovered', 'group' => 'today', 'count' => 1, 'unseen' => true, 'title' => 'AZC One volvió a sincronizar', 'href' => '/fuentes.php']
        && $n['badge_count'] === 2, 'recovery in the day group, unseen');
    $n = expect(adminRequest($viewer, 'POST', '/notifications/seen'), 200, 'open the list');
    check($n['badge_count'] === 1 && $byType($n)['source_recovered']['unseen'] === false, 'opening the list marks the recovery seen');
    // Freno en AZC One: mientras la fuente tenga un episodio abierto no se muestra su recuperacion.
    $run('blocked', $now->modify('-30 minutes'), null, 'too_many_deactivations');
    $h->check($now, $t);
    $n = $get($viewer, 'blocked');
    check(($byType($n)['source_blocked'] ?? null) === ['type' => 'source_blocked', 'group' => 'alerts', 'count' => 1, 'unseen' => true, 'title' => 'AZC One tiene una vuelta frenada esperando aprobación', 'href' => '/fuentes.php']
        && !isset($byType($n)['source_recovered']) && $n['badge_count'] === 2, 'blocked alert; no recovery while the source has an open episode');
    // Una recuperacion que la pasada ve despues de abrir la lista vuelve a ser «Nuevo» (cuenta la hora en que se vio).
    $run('applied', $now->modify('-10 minutes'));
    $h->check(new DateTimeImmutable('now', new DateTimeZone('UTC')), $t);
    $n = $get($viewer, 'recovery noticed after opening the list');
    check(($byType($n)['source_recovered']['unseen'] ?? null) === true && $n['badge_count'] === 2, 'a recovery noticed after the list was opened is new again');
    // La recuperacion se ve 24 horas; sin la funcion One la seccion no existe.
    $db->run('UPDATE source_alerts SET closed_at=closed_at-INTERVAL 25 HOUR,noticed_closed_at=noticed_closed_at-INTERVAL 25 HOUR WHERE tenant_id=? AND closed_at IS NOT NULL', [$t]);
    $n = $get($viewer, 'old recovery');
    check(!isset($byType($n)['source_recovered']) && !isset($byType($n)['source_blocked']) && $byType($n)['source_down']['count'] === 1, 'recovery visible for 24 hours');
    $db->run("DELETE FROM tenant_features WHERE tenant_id=? AND feature_code='one'", [$t]);
    $n = $get($viewer, 'without One');
    check($n['available'] === [] && $n['items'] === [], 'a company without the One connection does not see the section');
    $db->run("INSERT INTO tenant_features (tenant_id,feature_code) VALUES (?,'one')", [$t]);
    echo 'PASS source health panel (' . ($GLOBALS['checks'] - $before) . " assertions)\n";
}
