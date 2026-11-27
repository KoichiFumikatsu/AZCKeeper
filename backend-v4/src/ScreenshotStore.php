<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Archivos de los pantallazos (2026-11-27): fuera de la web (SCREENSHOT_DIR, por defecto var/screenshots), uno por
 * imagen, cifrado con la llave del servidor (AES-256-GCM, AAD = empresa + id: un archivo no sirve con otra fila).
 * Ruta <dir>/<empresa>/<2 primeros hex del id>/<id>.bin. Escritura atomica; carpetas 0700, archivos 0600.
 */
final class ScreenshotStore
{
    private string $dir;

    public function __construct(?string $dir = null) { $this->dir = rtrim($dir ?? Config::get('SCREENSHOT_DIR', dirname(__DIR__) . '/var/screenshots'), '/\\'); }

    public function file(string $tenant, string $id): string
    {
        $h = bin2hex($id);
        return $this->dir . '/' . bin2hex($tenant) . '/' . substr($h, 0, 2) . '/' . $h . '.bin';
    }

    public function put(string $tenant, string $id, string $jpeg): void
    {
        $file = $this->file($tenant, $id); $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) { throw new \RuntimeException('screenshot directory unavailable'); }
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($jpeg, 'aes-256-gcm', Config::key(), OPENSSL_RAW_DATA, $iv, $tag, self::aad($tenant, $id), 16);
        if ($cipher === false) { throw new \RuntimeException('screenshot encryption failed'); }
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $iv . $tag . $cipher, LOCK_EX) === false) { throw new \RuntimeException('screenshot write failed'); }
        @chmod($tmp, 0600);
        if (!rename($tmp, $file)) { @unlink($tmp); throw new \RuntimeException('screenshot write failed'); }
    }

    /** La imagen descifrada; 404 si el archivo ya no esta. */
    public function get(string $tenant, string $id): string
    {
        $raw = @file_get_contents($this->file($tenant, $id));
        if ($raw === false || strlen($raw) < 29) { throw new ApiError(404, 'resource_not_found'); }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', Config::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::aad($tenant, $id));
        if ($plain === false) { throw new \RuntimeException('screenshot unreadable'); }
        return $plain;
    }

    public function delete(string $tenant, string $id): void
    {
        $file = $this->file($tenant, $id);
        if (is_file($file) && !unlink($file)) { throw new \RuntimeException('screenshot delete failed'); }
    }

    /** Todos los archivos de una empresa (TenantPurge). */
    public function deleteTenant(string $tenant): void
    {
        $root = $this->dir . '/' . bin2hex($tenant);
        if (!is_dir($root)) { return; }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); }
        rmdir($root);
    }

    private static function aad(string $tenant, string $id): string { return 'keeper.screenshot|' . bin2hex($tenant) . '|' . bin2hex($id); }
}
