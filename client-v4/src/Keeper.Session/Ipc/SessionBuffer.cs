using Keeper.Shared.Contracts;
using Keeper.Shared.Protocol;

namespace Keeper.Session.Ipc;

public sealed class SessionBuffer : IEventSink
{
    private readonly List<Episode> _episodes = [];
    private readonly List<LogEntry> _logs = [];
    private readonly Dictionary<DateOnly, ActivitySnapshot> _activity = [];
    private readonly List<LocationPoint> _locations = [];
    // Pantallazos (2026-11-27): como mucho 3 imagenes esperando (si llega una cuarta se descarta la mas vieja y se avisa) y 200 mediciones.
    private readonly List<ScreenshotShot> _shots = [];
    private readonly List<ScreenshotMeasure> _measures = [];
    private bool _shotDropped;
    public Task EnqueueAsync(ScreenshotShot shot, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested(); SessionProtocol.Validate(shot);
        if (_shots.Count >= 3) { _shots.RemoveAt(0); _shotDropped = true; }
        _shots.Add(shot); return Task.CompletedTask;
    }
    public Task EnqueueAsync(ScreenshotMeasure measure, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested();
        if (_measures.Count >= 200) { LostEvents++; return Task.CompletedTask; }
        _measures.Add(measure); return Task.CompletedTask;
    }
    public Task EnqueueAsync(LocationPoint point, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested(); SessionProtocol.Validate(point);
        if (_locations.All(p => p.EventId != point.EventId)) { if (_locations.Count >= 2) _locations.RemoveAt(0); _locations.Add(point); }
        return Task.CompletedTask;
    }
    public int LostEvents { get; private set; }
    public Task EnqueueAsync(Episode episode, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested();
        if (_episodes.Count >= 500) { LostEvents++; return Task.CompletedTask; }
        _episodes.Add(episode); return Task.CompletedTask;
    }
    public Task EnqueueAsync(LogEntry log, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested();
        if (_logs.Count >= 100) { LostEvents++; return Task.CompletedTask; }
        _logs.Add(log); return Task.CompletedTask;
    }
    public Task EnqueueAsync(SyncRequestCommandResultsItem result, CancellationToken ct) => throw new NotSupportedException("session_cannot_execute_commands");
    public Task EnqueueAsync(SecurityReport report, CancellationToken ct) => throw new NotSupportedException("session_cannot_report_security");

    /// <summary>
    /// Los contadores del dia son absolutos, no incrementales: solo interesa el ultimo de
    /// cada dia. Por eso se reemplaza en vez de encolar, y este buffer no se llena aunque la
    /// sesion dure semanas sin que el agente conecte.
    /// </summary>
    public Task EnqueueAsync(ActivitySnapshot activity, CancellationToken ct)
    {
        ct.ThrowIfCancellationRequested();
        SessionProtocol.Validate(activity);
        _activity[activity.Day] = activity;
        foreach (var day in _activity.Keys.Where(d => d < activity.Day.AddDays(-7)).ToArray()) _activity.Remove(day);
        return Task.CompletedTask;
    }

    public void Acknowledge(IReadOnlyList<Guid> ids)
    {
        _locations.RemoveAll(p => ids.Contains(p.EventId));
        _shots.RemoveAll(s => ids.Contains(s.ShotId)); _measures.RemoveAll(m => ids.Contains(m.EventId));
        _episodes.RemoveAll(e => ids.Contains(e.EventId)); _logs.RemoveAll(e => ids.Contains(e.EventId));
        foreach (var day in _activity.Where(p => ids.Contains(p.Value.SnapshotId)).Select(p => p.Key).ToArray()) _activity.Remove(day);
    }
    public SessionResponse Response(Guid correlation, string? pin, Guid? locationNetworkId = null,
        long? idleSeconds = null, PowerChoice? powerChoice = null)
    {
        if (LostEvents > 0 && _logs.Count < 100)
        {
            _logs.Add(new LogEntry { EventId = Guid.NewGuid(), At = DateTimeOffset.UtcNow, Level = LogEntryLevel.Warn,
                Component = "SessionBuffer", Code = "buffer_full" });
            LostEvents = 0;
        }
        if (_shotDropped && _logs.Count < 100)
        {
            _logs.Add(new LogEntry { EventId = Guid.NewGuid(), At = DateTimeOffset.UtcNow, Level = LogEntryLevel.Warn, Component = "SessionBuffer", Code = "screenshot_dropped" });
            _shotDropped = false;
        }
        return new(1, correlation, _episodes.Take(20).ToArray(), _logs.Take(20).ToArray(), pin,
            _activity.OrderBy(p => p.Key).Select(p => p.Value).Take(7).ToArray(), _locations.Count == 0 ? null : _locations.ToArray(), locationNetworkId,
            idleSeconds, powerChoice, _shots.FirstOrDefault(), _measures.Count == 0 ? null : _measures.Take(20).ToArray());
    }
}
