extern alias session;
using System.Drawing;
using IInputIdleSource = session::Keeper.Session.Modules.Activity.IInputIdleSource;
using ScreenshotTracker = session::Keeper.Session.Modules.Screenshots.ScreenshotTracker;
using IScreenSource = session::Keeper.Session.Modules.Screenshots.IScreenSource;
using ScreenFrame = session::Keeper.Session.Modules.Screenshots.ScreenFrame;
using Keeper.Shared.Contracts;
using Keeper.Shared.Protocol;
using Keeper.Agent.Hosting;
using Keeper.Agent.Policy;
using Keeper.Shared.Policy;

namespace Keeper.Agent.Tests;

// Pantallazos (decisiones de Koichi 2026-11-27). Plan: docs/superpowers/plans/2026-11-27-pantallazos.md, Parte 2.
public sealed class ScreenshotTests
{
    internal static ScreenshotSettings Shots(ScreenshotSettingsMode mode = ScreenshotSettingsMode.Measure) => new()
    {
        Mode = mode, IntervalMinutes = 10, Width = 1280, Quality = 60, Grayscale = false, SkipIdle = true, Variants = [Variant()],
    };

    internal static ScreenshotSettingsVariantsItem Variant() => new() { Width = 1600, Quality = 60, Grayscale = false };

    [Fact]
    public async Task ScreenshotSettingsWithinLimitsAreAcceptedAndOutsideRejected()
    {
        await using var host = new ModuleHost([], Samples.Context());
        var store = new MemoryPolicyStore();
        var coordinator = new PolicyCoordinator(store, host, Samples.Device);
        Assert.True(await coordinator.ApplyAsync(1, Samples.Policy() with { Screenshots = Shots() }, default));
        Assert.Equal(ScreenshotSettingsMode.Measure, coordinator.Current!.Screenshots!.Mode);
        ScreenshotSettings[] bad =
        [
            Shots() with { Width = 2000 }, Shots() with { Width = 600 }, Shots() with { Quality = 95 }, Shots() with { Quality = 20 },
            Shots() with { IntervalMinutes = 20 }, Shots() with { Variants = [Variant(), Variant(), Variant(), Variant()] },
            Shots() with { Variants = [Variant() with { Width = 2400 }] }, Shots() with { Variants = [Variant() with { Quality = 10 }] },
        ];
        long version = 2;
        foreach (var settings in bad)
            await Assert.ThrowsAsync<InvalidDataException>(() => coordinator.ApplyAsync(version++, Samples.Policy() with { Screenshots = settings }, default));
        Assert.Equal(1, store.Saves);
        Assert.True(await coordinator.ApplyAsync(version, Samples.Policy(), default));
        Assert.Null(coordinator.Current!.Screenshots);
    }

    private sealed class Screens(int monitors = 1) : IScreenSource
    {
        public bool Secure { get; set; }
        public int Captures { get; private set; }
        public IReadOnlyList<ScreenFrame> Capture()
        {
            Captures++;
            return Enumerable.Range(0, monitors).Select(i =>
            {
                var image = new Bitmap(1920, 1080);
                using var g = Graphics.FromImage(image);
                g.Clear(Color.White);
                for (var line = 0; line < 40; line++) g.DrawString($"Linea de prueba {line} del monitor {i}", SystemFonts.DefaultFont, Brushes.Black, 20, 20 + line * 24);
                return new ScreenFrame(i, image);
            }).ToList();
        }
        public bool SecureDesktop() => Secure;
    }
    private sealed class Idle : IInputIdleSource { public TimeSpan Value { get; set; } public TimeSpan GetIdleTime() => Value; }
    private sealed class Clock(DateTimeOffset now) : TimeProvider
    {
        public DateTimeOffset Now { get; set; } = now;
        public override DateTimeOffset GetUtcNow() => Now;
    }
    private sealed class ShotSink : IEventSink
    {
        public List<ScreenshotMeasure> Measures { get; } = [];
        public List<ScreenshotShot> Images { get; } = [];
        public Task EnqueueAsync(ScreenshotMeasure measure, CancellationToken ct) { Measures.Add(measure); return Task.CompletedTask; }
        public Task EnqueueAsync(ScreenshotShot shot, CancellationToken ct) { Images.Add(shot); return Task.CompletedTask; }
        public Task EnqueueAsync(Episode episode, CancellationToken ct) => Task.CompletedTask;
        public Task EnqueueAsync(LogEntry log, CancellationToken ct) => Task.CompletedTask;
        public Task EnqueueAsync(SyncRequestCommandResultsItem result, CancellationToken ct) => Task.CompletedTask;
        public Task EnqueueAsync(SecurityReport report, CancellationToken ct) => Task.CompletedTask;
        public Task EnqueueAsync(ActivitySnapshot activity, CancellationToken ct) => Task.CompletedTask;
    }

    private static async Task<(ScreenshotTracker Tracker, Clock Clock, ShotSink Sink)> Tracker(ScreenshotSettings? settings, IScreenSource screens, Idle idle, Func<bool>? locked = null)
    {
        var clock = new Clock(DateTimeOffset.Parse("2026-11-27T15:00:00Z")); var sink = new ShotSink();
        var tracker = new ScreenshotTracker(screens, idle, locked ?? (() => false));
        await tracker.InitAsync(new ModuleContext(sink, clock, _ => { }, CancellationToken.None));
        await tracker.ApplyPolicyAsync(Samples.Policy() with { Screenshots = settings });
        await tracker.TickAsync(default);
        return (tracker, clock, sink);
    }

    [Fact]
    public async Task CapturesOnlyAfterTheIntervalAndNotLockedOrOnTheSecureDesktop()
    {
        var screens = new Screens(); var idle = new Idle();
        var locked = false;
        var (tracker, clock, sink) = await Tracker(Shots(ScreenshotSettingsMode.Send), screens, idle, () => locked);
        clock.Now = clock.Now.AddMinutes(9); await tracker.TickAsync(default);
        Assert.Equal(0, screens.Captures);
        clock.Now = clock.Now.AddMinutes(1); await tracker.TickAsync(default);
        Assert.Equal(1, screens.Captures);
        locked = true; clock.Now = clock.Now.AddMinutes(10); await tracker.TickAsync(default);
        locked = false; screens.Secure = true; clock.Now = clock.Now.AddMinutes(10); await tracker.TickAsync(default);
        Assert.Equal(1, screens.Captures);
        screens.Secure = false; idle.Value = TimeSpan.FromMinutes(11); clock.Now = clock.Now.AddMinutes(10); await tracker.TickAsync(default);
        Assert.Equal(1, screens.Captures);
        idle.Value = TimeSpan.FromSeconds(30); clock.Now = clock.Now.AddMinutes(10); await tracker.TickAsync(default);
        Assert.Equal(2, screens.Captures);
    }

    [Fact]
    public async Task SendModeProducesOneReducedJpegPerMonitorAndNoMeasures()
    {
        var (tracker, clock, sink) = await Tracker(Shots(ScreenshotSettingsMode.Send), new Screens(2), new Idle());
        clock.Now = clock.Now.AddMinutes(10); await tracker.TickAsync(default);
        Assert.Empty(sink.Measures);
        Assert.Equal([0, 1], sink.Images.Select(s => s.Monitor));
        Assert.Single(sink.Images.Select(s => s.EventId).Distinct());
        foreach (var shot in sink.Images)
        {
            using var image = Image.FromStream(new MemoryStream(shot.Jpeg));
            Assert.Equal((1280, 720), (image.Width, image.Height));
            Assert.Equal((1280, 720, 10, 60), (shot.Width, shot.Height, shot.IntervalMinutes, shot.Quality));
        }
    }

    [Fact]
    public async Task MeasureModeReportsEveryVariantSizeAndNoImage()
    {
        var settings = Shots() with { Variants = [Variant(), Variant() with { Width = 1280, Quality = 60, Grayscale = true }] };
        var (tracker, clock, sink) = await Tracker(settings, new Screens(), new Idle());
        clock.Now = clock.Now.AddMinutes(10); await tracker.TickAsync(default);
        Assert.Empty(sink.Images);
        Assert.Equal([(1280L, false), (1600L, false), (1280L, true)], sink.Measures.Select(m => (m.Width, m.Grayscale)));
        Assert.All(sink.Measures, m => Assert.True(m.Bytes > 1000 && m.SourceWidth == 1920 && m.IntervalMinutes == 10));
        Assert.Equal(3, sink.Measures.Select(m => m.EventId).Distinct().Count());
    }

    [Fact]
    public async Task OffOrNoSectionNeverCaptures()
    {
        var screens = new Screens();
        foreach (var settings in new ScreenshotSettings?[] { null, Shots(ScreenshotSettingsMode.Off) })
        {
            var (tracker, clock, sink) = await Tracker(settings, screens, new Idle());
            clock.Now = clock.Now.AddHours(2); await tracker.TickAsync(default);
            Assert.Empty(sink.Images); Assert.Empty(sink.Measures);
        }
        Assert.Equal(0, screens.Captures);
    }
}
