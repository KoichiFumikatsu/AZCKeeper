<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Firma de un pedido con la llave del Portal (2026-11-26): el mismo formato que la de los equipos (Signature::verify,
 * RFC 9421), con HMAC-SHA256 y el secreto de la llave. Firma metodo, URL completa con su consulta, Authorization, quien
 * pide, cuenta del Portal y, con cuerpo, su tipo y su hash: nada del pedido se puede cambiar sin romperla.
 */
final class PortalSignature
{
    public const ALG = 'hmac-sha256';
    public const SUBJECT = 'keeper-on-behalf';
    public const ACCOUNT = 'keeper-portal-account';
    /** Motivo del ultimo 401, solo para el registro del servidor (nunca va en la respuesta). */
    public static ?string $lastReason = null;

    /** Parametros validados de Signature-Input (sin verificar aun el HMAC). */
    public static function params(Request $r): array
    {
        $input = $r->header('signature-input');
        if (strlen($input) > 4096 || !preg_match('/^sig1=(\((?:"[a-z@-]+" ?)+\))((?:;[a-z]+=(?:"[A-Za-z0-9_@.\/:=-]+"|[0-9]+))+)$/D', $input, $m)) { self::fail('signature_input'); }
        preg_match_all('/"([a-z@-]+)"/', $m[1], $c); $components = $c[1];
        if (count(array_unique($components)) !== count($components)) { self::fail('signature_input'); }
        preg_match_all('/;([a-z]+)=("[^"]+"|[0-9]+)/', $m[2], $params, PREG_SET_ORDER);
        $p = [];
        foreach ($params as $param) {
            if (isset($p[$param[1]]) || !in_array($param[1], ['created', 'expires', 'nonce', 'keyid', 'alg'], true)) { self::fail('signature_input'); }
            if (in_array($param[1], ['created', 'expires'], true) === str_starts_with($param[2], '"')) { self::fail('signature_input'); }
            $p[$param[1]] = trim($param[2], '"');
        }
        foreach (['created', 'expires', 'nonce', 'keyid', 'alg'] as $k) { if (!isset($p[$k])) { self::fail('signature_input'); } }
        $created = (int) $p['created']; $expires = (int) $p['expires']; $now = time();
        if (abs($now - $created) > 60 || $expires <= $created || $expires - $created > 60 || $expires < $now - 60) { self::fail('clock:' . ($created - $now) . 's'); }
        if ($p['alg'] !== self::ALG || strlen($p['nonce']) > 160 || strlen((string) Util::unb64($p['nonce'])) < 16 || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $p['keyid'])) { self::fail('signature_params'); }
        $required = ['@method', '@target-uri', 'authorization'];
        foreach ([self::SUBJECT, self::ACCOUNT, 'idempotency-key'] as $h) { if ($r->header($h) !== '') { $required[] = $h; } }
        if ($r->raw !== '') {
            array_push($required, 'content-type', 'content-digest');
            if (!hash_equals('sha-256=:' . base64_encode(hash('sha256', $r->raw, true)) . ':', $r->header('content-digest'))) { self::fail('content_digest'); }
        }
        if (array_diff($required, $components)) { self::fail('components'); }
        $p['components'] = $components; $p['input'] = substr($input, 5);
        return $p;
    }

    public static function verify(Request $r, array $p, string $secret): void
    {
        $lines = [];
        foreach ($p['components'] as $component) {
            $value = match ($component) { '@method' => $r->method, '@target-uri' => $r->target, default => str_starts_with($component, '@') ? '' : $r->header($component) };
            if ($value === '') { self::fail('component_empty'); }
            $lines[] = '"' . $component . '": ' . $value;
        }
        $lines[] = '"@signature-params": ' . $p['input'];
        if (!preg_match('/^sig1=:([A-Za-z0-9+\/]+={0,2}):$/D', $r->header('signature'), $sig) || ($raw = base64_decode($sig[1], true)) === false) { self::fail('signature'); }
        if (!hash_equals(hash_hmac('sha256', implode("\n", $lines), $secret, true), $raw)) { self::fail('signature'); }
    }

    private static function fail(string $reason): never { self::$lastReason = $reason; throw new ApiError(401, 'invalid_signature'); }
}
