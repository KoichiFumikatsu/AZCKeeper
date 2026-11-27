namespace Keeper.Shared.Contracts;

/// <summary>
/// Un monitor de una captura en modo enviar (pantallazos, 2026-11-27): JPEG ya reducido en la sesión del usuario. Va de la
/// sesión al servicio por el canal local y del servicio al servidor por POST /client/screenshots. EventId es de la captura
/// (igual para todos sus monitores); el servidor no guarda dos veces el mismo EventId y monitor. ShotId identifica esta
/// imagen en el canal local (acuse de recibo).
/// </summary>
public sealed record ScreenshotShot(Guid EventId, DateTimeOffset TakenAt, int Monitor, int Width, int Height, int Quality, bool Grayscale,
    int IntervalMinutes, byte[] Jpeg, Guid ShotId);
