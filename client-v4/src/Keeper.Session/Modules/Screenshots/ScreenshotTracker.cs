using System.Diagnostics;
using System.Drawing;
using System.Drawing.Drawing2D;
using System.Drawing.Imaging;
using System.Runtime.InteropServices;
using System.Text;
using Keeper.Session.Modules.Activity;
using Keeper.Shared.Contracts;
using Keeper.Shared.Policy;
using Keeper.Shared.Protocol;

namespace Keeper.Session.Modules.Screenshots;

/// <summary>Un monitor capturado. La imagen completa vive solo en memoria y se libera enseguida.</summary>
public sealed record ScreenFrame(int Monitor, Bitmap Image) : IDisposable
{
    public void Dispose() => Image.Dispose();
}

public interface IScreenSource
{
    IReadOnlyList<ScreenFrame> Capture();
    /// <summary>Escritorio seguro (UAC, Ctrl+Alt+Supr, inicio de sesión): no se captura.</summary>
    bool SecureDesktop();
}

public sealed class WindowsScreenSource : IScreenSource
{
    public IReadOnlyList<ScreenFrame> Capture()
    {
        var frames = new List<ScreenFrame>();
        var screens = System.Windows.Forms.Screen.AllScreens;
        for (var i = 0; i < screens.Length && i < 16; i++)
        {
            var bounds = screens[i].Bounds;
            var image = new Bitmap(bounds.Width, bounds.Height, PixelFormat.Format24bppRgb);
            try
            {
                using var g = Graphics.FromImage(image);
                g.CopyFromScreen(bounds.Left, bounds.Top, 0, 0, bounds.Size, CopyPixelOperation.SourceCopy);
                frames.Add(new ScreenFrame(i, image));
            }
            catch { image.Dispose(); foreach (var f in frames) f.Dispose(); throw; }
        }
        return frames;
    }

    public bool SecureDesktop()
    {
        var desktop = OpenInputDesktop(0, false, DesktopReadObjects);
        if (desktop == IntPtr.Zero) return true;
        try
        {
            var name = new StringBuilder(256);
            if (!GetUserObjectInformationW(desktop, UoiName, name, name.Capacity * 2, out _)) return true;
            return !string.Equals(name.ToString(), "Default", StringComparison.OrdinalIgnoreCase);
        }
        finally { CloseDesktop(desktop); }
    }

    private const uint DesktopReadObjects = 0x0001;
    private const int UoiName = 2;
    [DllImport("user32.dll", SetLastError = true)] private static extern IntPtr OpenInputDesktop(uint flags, bool inherit, uint access);
    [DllImport("user32.dll", SetLastError = true)] [return: MarshalAs(UnmanagedType.Bool)] private static extern bool CloseDesktop(IntPtr desktop);
    [DllImport("user32.dll", SetLastError = true, CharSet = CharSet.Unicode)] [return: MarshalAs(UnmanagedType.Bool)]
    private static extern bool GetUserObjectInformationW(IntPtr handle, int index, StringBuilder info, int length, out int needed);
}

/// <summary>Reduce a un ancho (alto proporcional, bicúbico), pasa a gris si toca y comprime en JPEG con la calidad pedida.</summary>
public static class JpegEncoder
{
    private static readonly ImageCodecInfo Jpeg = ImageCodecInfo.GetImageEncoders().First(c => c.FormatID == ImageFormat.Jpeg.Guid);
    private static readonly ColorMatrix Gray = new([[0.299f, 0.299f, 0.299f, 0, 0], [0.587f, 0.587f, 0.587f, 0, 0], [0.114f, 0.114f, 0.114f, 0, 0], [0, 0, 0, 1, 0], [0, 0, 0, 0, 1]]);

    public static (int Width, int Height, byte[] Bytes) Encode(Bitmap source, int width, int quality, bool grayscale)
    {
        var w = Math.Min(width, source.Width);
        var h = Math.Max(1, (int)Math.Round(source.Height * (double)w / source.Width));
        using var scaled = new Bitmap(w, h, PixelFormat.Format24bppRgb);
        using (var g = Graphics.FromImage(scaled))
        {
            g.InterpolationMode = InterpolationMode.HighQualityBicubic;
            g.PixelOffsetMode = PixelOffsetMode.HighQuality;
            g.CompositingQuality = CompositingQuality.HighQuality;
            using var attributes = new ImageAttributes();
            if (grayscale) attributes.SetColorMatrix(Gray);
            attributes.SetWrapMode(WrapMode.TileFlipXY);
            g.DrawImage(source, new Rectangle(0, 0, w, h), 0, 0, source.Width, source.Height, GraphicsUnit.Pixel, attributes);
        }
        using var parameters = new EncoderParameters(1);
        parameters.Param[0] = new EncoderParameter(System.Drawing.Imaging.Encoder.Quality, (long)quality);
        using var stream = new MemoryStream();
        scaled.Save(stream, Jpeg, parameters);
        return (w, h, stream.ToArray());
    }
}

/// <summary>
/// Pantallazos (decisiones de Koichi 2026-11-27): cada intervalo de la regla (10, 15 o 30 min) captura cada monitor, lo
/// reduce y lo comprime en memoria. Modo medir: solo manda el tamaño de cada variante. Modo enviar: manda el JPEG.
/// No captura con la sesión bloqueada, en el escritorio seguro ni, con skip_idle, sin uso desde la captura anterior.
/// Sin captura por cambio de pestaña: solo por intervalo.
/// </summary>
public sealed class ScreenshotTracker(IScreenSource screens, IInputIdleSource idle, Func<bool> locked) : ModuleBase
{
    public override string Name => "ScreenshotTracker";
    private DateTimeOffset? _last;

    public override async Task TickAsync(CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested();
        var settings = Policy?.Screenshots;
        if (settings is null || settings.Mode == ScreenshotSettingsMode.Off) { _last = null; return; }
        var now = Context.Clock.GetUtcNow();
        // Al prender (o al iniciar la sesión) se espera un intervalo entero antes de la primera captura.
        if (_last is null) { _last = now; return; }
        var since = now - _last.Value;
        if (since < TimeSpan.FromMinutes(settings.IntervalMinutes)) return;
        _last = now;
        if (locked() || screens.SecureDesktop()) return;
        if (settings.SkipIdle && idle.GetIdleTime() >= since) return;
        var frames = screens.Capture();
        try
        {
            var capture = Guid.NewGuid();
            foreach (var frame in frames)
            {
                if (settings.Mode == ScreenshotSettingsMode.Measure)
                {
                    var variants = new List<(long Width, long Quality, bool Grayscale)> { (settings.Width, settings.Quality, settings.Grayscale) };
                    variants.AddRange(settings.Variants.Select(v => (v.Width, v.Quality, v.Grayscale)));
                    foreach (var (width, quality, gray) in variants.Distinct())
                    {
                        var watch = Stopwatch.StartNew();
                        var (w, _, bytes) = JpegEncoder.Encode(frame.Image, (int)width, (int)quality, gray);
                        watch.Stop();
                        await Context.Outbox.EnqueueAsync(new ScreenshotMeasure
                        {
                            EventId = Guid.NewGuid(), TakenAt = now, Monitor = frame.Monitor, SourceWidth = frame.Image.Width, SourceHeight = frame.Image.Height,
                            Width = w, Quality = quality, Grayscale = gray, Bytes = bytes.Length, EncodeMs = Math.Min(65535, watch.ElapsedMilliseconds),
                            IntervalMinutes = settings.IntervalMinutes,
                        }, ct);
                    }
                }
                else
                {
                    var (w, h, bytes) = JpegEncoder.Encode(frame.Image, (int)settings.Width, (int)settings.Quality, settings.Grayscale);
                    await Context.Outbox.EnqueueAsync(new ScreenshotShot(capture, now, frame.Monitor, w, h, (int)settings.Quality, settings.Grayscale, (int)settings.IntervalMinutes, bytes, Guid.NewGuid()), ct);
                }
            }
        }
        finally { foreach (var frame in frames) frame.Dispose(); }
    }
}
