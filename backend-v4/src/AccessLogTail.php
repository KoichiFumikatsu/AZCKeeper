<?php
declare(strict_types=1);
namespace Keeper;

/** Cuenta, en el final del registro de accesos, las respuestas a los equipos (/v1/client). No guarda direcciones ni rutas. */
final class AccessLogTail
{
    public function __construct(private string $path, private int $bytes) {}

    /** @return ?array{accepted:int,rejected:array<int,int>,last_at:?string} null si el archivo no se puede leer */
    public function count(\DateTimeImmutable $since): ?array
    {
        if (!is_file($this->path) || !is_readable($this->path) || ($h = @fopen($this->path, 'rb')) === false) { return null; }
        try {
            $size = (int) (fstat($h)['size'] ?? 0);
            if ($size > $this->bytes) { fseek($h, -$this->bytes, SEEK_END); fgets($h); } // la primera linea queda cortada
            $out = ['accepted' => 0, 'rejected' => [], 'last_at' => null];
            while (($line = fgets($h)) !== false) {
                if (!preg_match('~\[([^\]]+)\] "(?:POST|GET) /v1/client/[^ "]* [^"]*" (\d{3}) ~', $line, $m)) { continue; }
                $at = \DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $m[1]);
                if ($at === false || $at < $since) { continue; }
                $code = (int) $m[2];
                if ($code < 400) { $out['accepted']++; } else { $out['rejected'][$code] = ($out['rejected'][$code] ?? 0) + 1; }
                $out['last_at'] = $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
            krsort($out['rejected']);
            return $out;
        } finally { fclose($h); }
    }
}
