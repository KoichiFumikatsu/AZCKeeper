using System.Runtime.Versioning;
using System.Security.Cryptography;
using System.Text.Json;
using Keeper.Shared.Contracts;
using Keeper.Shared.Protocol;

namespace Keeper.Agent.Storage;

/// <summary>
/// Cola de pantallazos del modo enviar (2026-11-27, plan docs/superpowers/plans/2026-11-27-pantallazos.md): un archivo por
/// imagen, cifrado (DPAPI de la maquina en produccion), en una carpeta que solo abren SYSTEM y los administradores. Se
/// suben de a una por sincronizacion (SyncClient) y se borran cuando el servidor confirma o las rechaza para siempre.
/// Tope de 128 MiB (docs/architecture/v4-client-agent.md:150): al pasarlo se borra la mas vieja y se anota.
/// </summary>
public sealed class ScreenshotSpool(string directory, long maxBytes = ScreenshotSpool.DefaultMaxBytes, Func<byte[], byte[]>? protect = null,
    Func<byte[], byte[]>? unprotect = null, Action<string>? prepareDirectory = null, Action<string>? log = null) : IDisposable
{
    public const long DefaultMaxBytes = 128L * 1024 * 1024;
    private readonly SemaphoreSlim _gate = new(1, 1);
    private readonly Func<byte[], byte[]> _protect = protect ?? Dpapi.Protect;
    private readonly Func<byte[], byte[]> _unprotect = unprotect ?? Dpapi.Unprotect;
    private bool _prepared;

    public async Task AddAsync(ScreenshotShot shot, CancellationToken ct)
    {
        SessionProtocol.Validate(shot);
        await _gate.WaitAsync(ct);
        try
        {
            Prepare();
            var plain = JsonSerializer.SerializeToUtf8Bytes(shot, ProtocolJson.Options);
            try { await AtomicFile.WriteAsync(Path.Combine(directory, $"{shot.TakenAt.UtcTicks:D20}-{shot.ShotId:N}.bin"), _protect(plain), ct); }
            finally { CryptographicOperations.ZeroMemory(plain); }
            var files = Files();
            var total = files.Sum(f => f.Length);
            while (total > maxBytes && files.Count > 1)
            {
                total -= files[0].Length; files[0].Delete(); files.RemoveAt(0);
                log?.Invoke("screenshot_dropped_quota");
            }
        }
        finally { _gate.Release(); }
    }

    /// <summary>La imagen mas vieja; un archivo que no se puede leer se borra (no volveria a servir).</summary>
    public async Task<ScreenshotShot?> PeekAsync(CancellationToken ct)
    {
        await _gate.WaitAsync(ct);
        try
        {
            if (!Directory.Exists(directory)) return null;
            foreach (var file in Files())
            {
                try
                {
                    var plain = _unprotect(await File.ReadAllBytesAsync(file.FullName, ct));
                    try
                    {
                        var shot = JsonSerializer.Deserialize<ScreenshotShot>(plain, ProtocolJson.Options) ?? throw new InvalidDataException("empty_screenshot");
                        SessionProtocol.Validate(shot);
                        return shot;
                    }
                    finally { CryptographicOperations.ZeroMemory(plain); }
                }
                catch (Exception ex) when (ex is CryptographicException or JsonException or InvalidDataException)
                {
                    file.Delete();
                    log?.Invoke("screenshot_unreadable");
                }
            }
            return null;
        }
        finally { _gate.Release(); }
    }

    public async Task RemoveAsync(Guid shotId, CancellationToken ct)
    {
        await _gate.WaitAsync(ct);
        try
        {
            if (!Directory.Exists(directory)) return;
            foreach (var file in new DirectoryInfo(directory).GetFiles($"*-{shotId:N}.bin")) file.Delete();
        }
        finally { _gate.Release(); }
    }

    public int Count => Directory.Exists(directory) ? Files().Count : 0;

    private List<FileInfo> Files() => new DirectoryInfo(directory).GetFiles("*.bin").OrderBy(f => f.Name, StringComparer.Ordinal).ToList();

    private void Prepare()
    {
        if (_prepared) return;
        if (prepareDirectory is not null) prepareDirectory(directory); else Directory.CreateDirectory(directory);
        _prepared = true;
    }

    public void Dispose() => _gate.Dispose();

    [SupportedOSPlatform("windows")]
    private static class DpapiWindows
    {
        public static byte[] Protect(byte[] plain) => ProtectedData.Protect(plain, Entropy, DataProtectionScope.LocalMachine);
        public static byte[] Unprotect(byte[] data) => ProtectedData.Unprotect(data, Entropy, DataProtectionScope.LocalMachine);
        private static readonly byte[] Entropy = SHA256.HashData("keeper.screenshot_spool"u8);
    }

    private static class Dpapi
    {
        public static byte[] Protect(byte[] plain) => OperatingSystem.IsWindows() ? DpapiWindows.Protect(plain) : throw new PlatformNotSupportedException("screenshots_need_windows");
        public static byte[] Unprotect(byte[] data) => OperatingSystem.IsWindows() ? DpapiWindows.Unprotect(data) : throw new PlatformNotSupportedException("screenshots_need_windows");
    }
}
