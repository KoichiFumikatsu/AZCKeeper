<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Correo del aviso de fuentes (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md): cliente SMTP minimo, sin
 * dependencias. Puerto 465 con TLS desde el inicio; cualquier otro con STARTTLS obligatorio (sin STARTTLS no se mandan
 * las credenciales). AUTH LOGIN; texto UTF-8 en base64. Los errores son codigos smtp_<paso>_<respuesta>, sin datos de la
 * cuenta. Configuracion: KEEPER_ALERT_* del .env (la pone Koichi en el servidor).
 */
final class SmtpMailer
{
    /** Segundos de espera para conectar y para cada respuesta. */
    public const TIMEOUT = 10;
    /** @var callable(string $host, int $port): array */
    private $connect;

    public function __construct(private array $cfg, ?callable $connect = null) { $this->connect = $connect ?? self::socket(...); }

    /** Configuracion completa y valida, o null (sin correo: solo la campana). $get lee una variable sin el prefijo KEEPER_. */
    public static function config(callable $get): ?array
    {
        $host = $get('ALERT_SMTP_HOST'); $port = $get('ALERT_SMTP_PORT'); $user = $get('ALERT_SMTP_USER'); $pass = $get('ALERT_SMTP_PASS'); $from = $get('ALERT_MAIL_FROM');
        $to = array_values(array_filter(array_map('trim', explode(',', $get('ALERT_MAIL_TO'))), static fn (string $a): bool => $a !== ''));
        $valid = static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n<>,]/', $a);
        if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/D', $host) || !ctype_digit($port) || (int) $port < 1 || (int) $port > 65535 || $user === '' || $pass === ''
            || !$valid($from) || $to === [] || count(array_filter($to, $valid)) !== count($to)) { return null; }
        return ['host' => $host, 'port' => (int) $port, 'user' => $user, 'pass' => $pass, 'from' => $from, 'to' => $to, 'helo' => parse_url($get('ORIGIN'), PHP_URL_HOST) ?: 'localhost'];
    }

    public static function fromConfig(): ?self
    {
        $cfg = self::config(static fn (string $name): string => Config::get($name));
        return $cfg === null ? null : new self($cfg);
    }

    /** Manda un correo a todos los destinatarios configurados. Lanza \RuntimeException('smtp_...') si algo falla. */
    public function send(string $subject, string $body): void
    {
        $c = $this->cfg; $io = ($this->connect)($c['host'], $c['port']);
        try {
            $this->reply($io, 'greeting', [220]);
            $features = $this->ehlo($io);
            if ($c['port'] !== 465) {
                if (!in_array('STARTTLS', $features, true)) { throw new \RuntimeException('smtp_no_starttls'); }
                $this->command($io, 'STARTTLS', 'starttls', [220]);
                ($io['tls'])();
                $this->ehlo($io);
            }
            $this->command($io, 'AUTH LOGIN', 'auth', [334]);
            $this->command($io, base64_encode($c['user']), 'auth', [334]);
            $this->command($io, base64_encode($c['pass']), 'auth', [235]);
            $this->command($io, 'MAIL FROM:<' . $c['from'] . '>', 'from', [250]);
            foreach ($c['to'] as $to) { $this->command($io, 'RCPT TO:<' . $to . '>', 'rcpt', [250, 251]); }
            $this->command($io, 'DATA', 'data', [354]);
            $domain = substr((string) strrchr($c['from'], '@'), 1);
            $this->command($io, self::message($c, $subject, $body, gmdate('D, d M Y H:i:s') . ' +0000', '<' . Util::uuid() . '@' . $domain . '>') . "\r\n.", 'message', [250]);
            try { $this->command($io, 'QUIT', 'quit', [221]); } catch (\RuntimeException) { /* el correo ya quedo en cola */ }
        } finally {
            try { ($io['close'])(); } catch (\Throwable) { /* nada que cerrar */ }
        }
    }

    /** Mensaje completo (cabeceras + cuerpo) con CRLF, listo para DATA. */
    public static function message(array $cfg, string $subject, string $body, string $date, string $messageId): string
    {
        // El asunto lleva nombres que escribe un administrador: caracteres de control a espacios (sin cabeceras inyectadas).
        $subject = trim(preg_replace('/\p{Cc}+/u', ' ', $subject) ?? '');
        $head = ['Date: ' . $date, 'From: ' . $cfg['from'], 'To: ' . implode(', ', $cfg['to']), 'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n", 9),
            'Message-ID: ' . $messageId, 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
        return implode("\r\n", $head) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n"), "\r\n");
    }

    /** Conexion real: TLS desde el inicio en 465; en otro puerto, TCP y STARTTLS. Verifica el certificado del servidor. */
    private static function socket(string $host, int $port): array
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $s = @stream_socket_client(($port === 465 ? 'ssl' : 'tcp') . "://$host:$port", $errno, $errstr, self::TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        if ($s === false) { throw new \RuntimeException('smtp_connect'); }
        stream_set_timeout($s, self::TIMEOUT);
        return [
            'read' => static function () use ($s): string {
                $line = fgets($s, 2048);
                if ($line === false) { throw new \RuntimeException(stream_get_meta_data($s)['timed_out'] ? 'smtp_timeout' : 'smtp_closed'); }
                return rtrim($line, "\r\n");
            },
            'write' => static function (string $data) use ($s): void {
                for ($done = 0, $len = strlen($data); $done < $len; $done += $n) {
                    $n = fwrite($s, substr($data, $done));
                    if ($n === false || $n === 0) { throw new \RuntimeException('smtp_write'); }
                }
            },
            'tls' => static function () use ($s): void {
                if (stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) { throw new \RuntimeException('smtp_tls'); }
            },
            'close' => static function () use ($s): void { fclose($s); },
        ];
    }

    private function command(array $io, #[\SensitiveParameter] string $line, string $step, array $ok): void
    {
        ($io['write'])($line . "\r\n");
        $this->reply($io, $step, $ok);
    }

    /** Lee una respuesta (varias lineas «250-...» hasta la que lleva espacio) y exige uno de los codigos esperados. */
    private function reply(array $io, string $step, array $ok): array
    {
        $lines = [];
        do { $line = ($io['read'])(); $lines[] = $line; } while (strlen($line) >= 4 && $line[3] === '-');
        $code = (int) substr($line, 0, 3);
        if (!in_array($code, $ok, true)) { throw new \RuntimeException('smtp_' . $step . '_' . $code); }
        return $lines;
    }

    /** EHLO; devuelve las extensiones que anuncia el servidor en mayusculas («STARTTLS», «AUTH LOGIN PLAIN»...). */
    private function ehlo(array $io): array
    {
        ($io['write'])('EHLO ' . $this->cfg['helo'] . "\r\n");
        return array_map(static fn (string $l): string => strtoupper(trim(substr($l, 4))), $this->reply($io, 'ehlo', [250]));
    }
}
