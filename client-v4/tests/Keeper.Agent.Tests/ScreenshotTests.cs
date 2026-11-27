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
}
