extern alias session;
using System.Drawing;
using IInputIdleSource = session::Keeper.Session.Modules.Activity.IInputIdleSource;
using ScreenshotTracker = session::Keeper.Session.Modules.Screenshots.ScreenshotTracker;
using IScreenSource = session::Keeper.Session.Modules.Screenshots.IScreenSource;
using ScreenFrame = session::Keeper.Session.Modules.Screenshots.ScreenFrame;
using SessionBuffer = session::Keeper.Session.Ipc.SessionBuffer;
using Keeper.Agent.Modules.Security;
using System.Net;
using System.Security.Cryptography;
using System.Text.Json;
using Keeper.Agent.Storage;
using Keeper.Agent.Transport;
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

    private static byte[] Jpeg(int size)
    {
        var bytes = new byte[size]; Random.Shared.NextBytes(bytes); bytes[0] = 0xFF; bytes[1] = 0xD8; return bytes;
    }
    private static ScreenshotShot Shot(int size = 50_000, int monitor = 0) =>
        new(Guid.NewGuid(), DateTimeOffset.Parse("2026-11-27T15:10:00Z"), monitor, 1280, 720, 60, false, 10, Jpeg(size), Guid.NewGuid());
    private static ScreenshotMeasure Measure() => new()
    {
        EventId = Guid.NewGuid(), TakenAt = DateTimeOffset.Parse("2026-11-27T15:10:00Z"), Monitor = 0, SourceWidth = 1920, SourceHeight = 1080,
        Width = 1280, Quality = 60, Grayscale = false, Bytes = 80_000, EncodeMs = 30, IntervalMinutes = 10,
    };

    [Fact]
    public async Task A600KilobyteScreenshotFitsTheSessionChannel()
    {
        var shot = Shot(SessionProtocol.MaxScreenshotBytes);
        var response = new SessionResponse(1, Guid.NewGuid(), [], [], Screenshot: shot, ScreenshotMeasures: [Measure()]);
        using var stream = new MemoryStream();
        await SessionProtocol.WriteAsync(stream, response, default);
        stream.Position = 0;
        var back = await SessionProtocol.ReadAsync<SessionResponse>(stream, default);
        SessionProtocol.Validate(back, response.CorrelationId);
        Assert.Equal(shot.Jpeg, back.Screenshot!.Jpeg);
        Assert.Single(back.ScreenshotMeasures!);
        var plain = new SessionResponse(1, Guid.NewGuid(), [], []);
        Assert.DoesNotContain("screenshot", System.Text.Json.JsonSerializer.Serialize(plain, Keeper.Shared.Protocol.ProtocolJson.Options), StringComparison.OrdinalIgnoreCase);
    }

    [Fact]
    public void AScreenshotMustBeAJpegWithTheServerLimits()
    {
        SessionProtocol.Validate(Shot());
        Assert.Throws<InvalidDataException>(() => SessionProtocol.Validate(Shot() with { Jpeg = [0x89, 0x50, 0x4E, 0x47] }));
        Assert.Throws<InvalidDataException>(() => SessionProtocol.Validate(Shot() with { ShotId = Guid.Empty }));
        Assert.Throws<InvalidDataException>(() => SessionProtocol.Validate(Shot() with { Quality = 95 }));
        Assert.Throws<InvalidDataException>(() => SessionProtocol.Validate(Shot() with { IntervalMinutes = 20 }));
        Assert.Throws<InvalidDataException>(() => SessionProtocol.Validate(Shot(SessionProtocol.MaxScreenshotBytes + 1)));
    }

    [Fact]
    public async Task TheSessionKeepsThreeImagesAndSaysWhenItDropsOne()
    {
        var buffer = new SessionBuffer();
        var shots = Enumerable.Range(0, 5).Select(i => Shot(1000, i)).ToArray();
        foreach (var shot in shots) await buffer.EnqueueAsync(shot, default);
        for (var i = 0; i < 25; i++) await buffer.EnqueueAsync(Measure(), default);
        var response = buffer.Response(Guid.NewGuid(), null);
        Assert.Equal(shots[2].ShotId, response.Screenshot!.ShotId);
        Assert.Equal(20, response.ScreenshotMeasures!.Count);
        Assert.Contains(response.Logs, l => l.Component == "SessionBuffer" && l.Code == "screenshot_dropped" && SessionProtocol.IsAccepted(l));
        buffer.Acknowledge([shots[2].ShotId, .. response.ScreenshotMeasures.Select(m => m.EventId)]);
        var next = buffer.Response(Guid.NewGuid(), null);
        Assert.Equal(shots[3].ShotId, next.Screenshot!.ShotId);
        Assert.Equal(5, next.ScreenshotMeasures!.Count);
    }

    private sealed class OnePeer : ISessionSupervisorPlatform
    {
        public Peer Connection { get; } = new();
        public IReadOnlyList<InteractiveSession> Enumerate() => [new(1, "a")];
        public ISupervisedSession Connect(InteractiveSession session, CancellationToken ct) => Connection;
        public void CloseExistingTaskManagers(IReadOnlyList<InteractiveSession> sessions) { }
    }
    private sealed class Peer : ISupervisedSession
    {
        public bool HasExited => false;
        public Task Connecting => Task.CompletedTask;
        public List<SessionRequest> Requests { get; } = [];
        public ScreenshotShot? Next { get; set; }
        public IReadOnlyList<ScreenshotMeasure>? Measures { get; set; }
        public void Verify() { }
        public Task<SessionResponse> ExchangeAsync(SessionRequest request, CancellationToken ct)
        {
            Requests.Add(request);
            var response = new SessionResponse(1, request.CorrelationId, [], [], Screenshot: Next, ScreenshotMeasures: Measures);
            Next = null; Measures = null;
            return Task.FromResult(response);
        }
        public Task SendAsync(SessionRequest request, CancellationToken ct) => Task.CompletedTask;
        public void Dispose() { }
    }

    [Fact]
    public async Task TheAgentQueuesTheImageSendsMeasuresToTheOutboxAndAcknowledgesBoth()
    {
        var clock = new TestClock();
        using var directory = new TestDirectory();
        var context = Samples.Context(clock);
        var deviceLock = new DeviceLock(directory.File("lock"));
        await deviceLock.InitAsync(context);
        var platform = new OnePeer();
        var queued = new List<ScreenshotShot>();
        var supervisor = new SessionSupervisor(platform, deviceLock, () => null, new SessionTaskManagerPolicies(() => [], _ => new ScreenLockTests.FakeRegistry()))
        {
            Screenshots = (shot, _) => { queued.Add(shot); return Task.CompletedTask; },
        };
        await using var host = new ModuleHost([supervisor], context);
        await host.InitAsync();
        var shot = Shot(); var measure = Measure();
        platform.Connection.Next = shot; platform.Connection.Measures = [measure];
        await host.TickAsync(default);
        clock.Advance(TimeSpan.FromSeconds(1));
        await host.TickAsync(default);
        Assert.Equal([shot.ShotId], queued.Select(s => s.ShotId));
        Assert.Equal([measure.EventId], ((MemoryEvents)context.Outbox).ScreenshotMeasures.Select(m => m.EventId));
        Assert.Contains(shot.ShotId, platform.Connection.Requests[^1].Acknowledged);
        Assert.Contains(measure.EventId, platform.Connection.Requests[^1].Acknowledged);
    }

    [Fact]
    public async Task TheSpoolKeepsImagesEncryptedOldestFirstAndWithinItsQuota()
    {
        using var directory = new TestDirectory();
        var logs = new List<string>();
        static byte[] Protect(byte[] plain) => ProtectedData.Protect(plain, null, DataProtectionScope.CurrentUser);
        static byte[] Unprotect(byte[] data) => ProtectedData.Unprotect(data, null, DataProtectionScope.CurrentUser);
        // Cada imagen de 100 KB ocupa ~134 KB en disco (base64 + cifrado): caben dos en 350 KB, no tres.
        using var spool = new ScreenshotSpool(directory.File("shots"), maxBytes: 350_000, protect: Protect, unprotect: Unprotect, log: logs.Add);
        var first = Shot(100_000) with { TakenAt = DateTimeOffset.Parse("2026-11-27T15:00:00Z") };
        var second = Shot(100_000) with { TakenAt = DateTimeOffset.Parse("2026-11-27T15:10:00Z") };
        await spool.AddAsync(second, default); await spool.AddAsync(first, default);
        Assert.Equal(first.ShotId, (await spool.PeekAsync(default))!.ShotId);
        Assert.Equal(first.Jpeg, (await spool.PeekAsync(default))!.Jpeg);
        foreach (var file in Directory.GetFiles(directory.File("shots")))
        {
            var bytes = await File.ReadAllBytesAsync(file);
            Assert.False(bytes.AsSpan().IndexOf(first.Jpeg.AsSpan(0, 64)) >= 0 || bytes.AsSpan().IndexOf(second.Jpeg.AsSpan(0, 64)) >= 0);
        }
        var third = Shot(100_000) with { TakenAt = DateTimeOffset.Parse("2026-11-27T15:20:00Z") };
        await spool.AddAsync(third, default);
        Assert.Equal(2, spool.Count);
        Assert.Contains("screenshot_dropped_quota", logs);
        Assert.Equal(second.ShotId, (await spool.PeekAsync(default))!.ShotId);
        await spool.RemoveAsync(second.ShotId, default);
        Assert.Equal(third.ShotId, (await spool.PeekAsync(default))!.ShotId);
    }

    [Fact]
    public async Task TheOutboxSendsMeasuresInTheSyncUntilAcknowledged()
    {
        using var directory = new TestDirectory();
        using var outbox = new DurableOutbox(directory.File("outbox.json"));
        var measure = Measure();
        await outbox.EnqueueAsync(measure, default);
        var batch = await outbox.PrepareAsync(1, default);
        var sent = JsonSerializer.Deserialize<SyncRequest>(batch.Body, ProtocolJson.Options)!;
        Assert.Equal([measure.EventId], sent.ScreenshotMeasures!.Select(m => m.EventId));
        await outbox.CompleteAsync([new Ack { EventId = measure.EventId, Status = AckStatus.Accepted, Retryable = false }], default);
        var next = JsonSerializer.Deserialize<SyncRequest>((await outbox.PrepareAsync(1, default)).Body, ProtocolJson.Options)!;
        Assert.Null(next.ScreenshotMeasures);
    }

    private sealed class StubHandler(Func<HttpRequestMessage, Task<HttpResponseMessage>> respond) : HttpMessageHandler
    {
        protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken) => respond(request);
    }
    private static HttpResponseMessage Json<T>(T value, HttpStatusCode status = HttpStatusCode.OK) => new(status)
    {
        Content = new ByteArrayContent(JsonSerializer.SerializeToUtf8Bytes(value, ProtocolJson.Options))
    };

    [Theory]
    [InlineData(HttpStatusCode.Created, 0, "")]
    [InlineData(HttpStatusCode.UnprocessableEntity, 0, "screenshot_rejected")]
    [InlineData(HttpStatusCode.ServiceUnavailable, 1, "screenshot_upload_deferred")]
    public async Task OneImageIsUploadedAfterEachSync(HttpStatusCode status, int left, string logged)
    {
        using var directory = new TestDirectory();
        using var key = ECDsa.Create(ECCurve.NamedCurves.nistP256);
        using var outbox = new DurableOutbox(directory.File("outbox.json"));
        var clock = new TestClock();
        await using var host = new ModuleHost([], Samples.Context(clock));
        var policy = new PolicyCoordinator(new MemoryPolicyStore(), host, Samples.Device);
        using var spool = new ScreenshotSpool(directory.File("shots"), protect: b => b.ToArray(), unprotect: b => b.ToArray());
        var shot = Shot(); await spool.AddAsync(shot, default); await spool.AddAsync(Shot() with { TakenAt = shot.TakenAt.AddMinutes(10) }, default);
        HttpRequestMessage? upload = null; byte[]? uploaded = null;
        using var handler = new StubHandler(async request =>
        {
            var path = request.RequestUri!.AbsolutePath;
            if (path.EndsWith("challenges", StringComparison.Ordinal)) return Json(new Challenge { Nonce = "server-challenge", ExpiresAt = clock.GetUtcNow().AddMinutes(1) });
            if (path.EndsWith("login", StringComparison.Ordinal))
                return Json(new DeviceToken { DeviceId = Samples.Device, TenantId = Samples.Tenant, AccessToken = "test-token", TokenType = "Bearer", ExpiresIn = 3600 });
            if (path.EndsWith("client/sync", StringComparison.Ordinal))
                return Json(new SyncResponse { ProtocolVersion = 1, ServerTime = clock.GetUtcNow(), NextSyncAfterSeconds = 120, PolicyVersion = 1, Policy = Samples.Policy(),
                    Release = null, Commands = [], EpisodeAcks = [], LogAcks = [], CommandAcks = [], SecurityAck = null, ActivityAck = null });
            Assert.EndsWith("client/screenshots", path);
            upload = request; uploaded = await request.Content!.ReadAsByteArrayAsync();
            if (status == HttpStatusCode.Created)
                return new HttpResponseMessage(status) { Content = new StringContent($$"""{"id":"{{Guid.NewGuid()}}","event_id":"{{shot.EventId}}","monitor":0,"expires_at":"2026-12-07T15:10:00Z"}""") };
            return new HttpResponseMessage(status) { Content = new StringContent("""{"type":"about:blank","title":"x","status":422,"code":"validation_failed","request_id":"00000000-0000-4000-8000-000000000000"}""") };
        });
        using var http = new HttpClient(handler) { BaseAddress = new Uri("https://keeper.test/v1/") };
        using var signer = new HttpMessageSigner(key);
        var logs = new List<string>();
        var client = new SyncClient(http, signer, Samples.Device, outbox, policy, clock) { Screenshots = spool, Log = logs.Add };
        Assert.Equal(120, await client.ExecuteAsync(default));
        Assert.NotNull(upload);
        Assert.Equal("image/jpeg", upload!.Content!.Headers.ContentType!.MediaType);
        Assert.Equal(shot.Jpeg, uploaded);
        Assert.Contains($"event_id={shot.EventId}", upload.RequestUri!.Query);
        Assert.Contains("interval=10", upload.RequestUri.Query);
        Assert.Equal(shot.ShotId.ToString(), upload.Headers.GetValues("Idempotency-Key").Single());
        Assert.True(upload.Headers.Contains("Signature"));
        Assert.Equal(1 + left, spool.Count);
        if (logged != "") Assert.Contains(logs, l => l.StartsWith(logged, StringComparison.Ordinal));
    }
}
