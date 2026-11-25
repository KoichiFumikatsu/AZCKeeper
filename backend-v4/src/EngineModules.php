<?php
declare(strict_types=1);
namespace Keeper;

/**
 * Catalogo de los modulos del motor (docs/superpowers/plans/2026-11-25-motor-fase-2-modulos.md): que trae cada uno, de donde
 * viene, sus cinco pasos y que familia de EngineHealthWorker lo calcula. Agregar un modulo es agregar una fila.
 */
final class EngineModules
{
    /** Los cinco pasos del dato, en orden. steps dice el estado normal de cada uno ('na': ese paso no existe en el modulo). */
    public const STEPS = ['capture', 'send', 'store', 'calculate', 'deliver'];

    /** fail_step: paso que se marca cuando falla. per_device: se mide equipo por equipo (module_health_devices). */
    public const LIST = [
        'ausencias' => ['name' => 'Ausencias', 'brings' => 'Vacaciones, licencias y permisos de cada persona', 'from' => 'AZC One, permisos aprobados', 'origin' => 'external', 'per_device' => false, 'family' => 'absences', 'fail_step' => 1,
            'steps' => ['na', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['No viene del equipo', 'Sincronización con AZC One', 'absences (vacía)', 'Jornada esperada de cada persona', '/absences']],
        'clasificacion' => ['name' => 'Clasificación de ventanas', 'brings' => 'Si cada programa o sitio cuenta como productivo', 'from' => 'Lista de programas y de 23 sitios', 'origin' => 'server', 'per_device' => false, 'family' => 'classes', 'fail_step' => 3,
            'steps' => ['na', 'na', 'ok', 'ok', 'ok'], 'texts' => ['No viene del equipo', 'No se envía', 'app_usage_daily', 'Compara el título con 23 nombres de sitios', '/reports/apps y porcentajes']],
        'inventarioone' => ['name' => 'Entrega y devolución de equipos', 'brings' => 'Qué computador tiene cada persona y cuándo lo devolvió', 'from' => 'AZC One, módulo Equipos', 'origin' => 'external', 'per_device' => false, 'family' => 'absent', 'fail_step' => 0,
            'steps' => ['na', 'off', 'na', 'na', 'na'], 'texts' => ['No viene del equipo', 'No existe en la conexión con One', 'No se guarda', 'No se calcula', 'No se entrega']],
        'actividad' => ['name' => 'Actividad', 'brings' => 'Tiempo activo, inactivo y bloqueado del día', 'from' => 'Teclado y mouse de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'activity', 'codes' => ['capture_gap'], 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Windows: último uso de teclado y mouse', 'Sincronización del agente (/v1/client/sync)', 'activity_snapshots', 'Resumen del día y productividad', '/users/{id}/activity y /day-summary']],
        'sesion' => ['name' => 'Sesión del usuario', 'brings' => 'Vigila que la captura esté viva en la sesión de Windows', 'from' => 'Servicio del agente', 'origin' => 'device', 'per_device' => true, 'family' => 'notices', 'component' => 'SessionSupervisor', 'codes' => ['session_capture_lost'], 'bad' => true, 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Servicio del agente y programa de sesión', 'Sincronización del agente (/v1/client/sync)', 'security_reports y client_logs', 'No se calcula', '/devices/{id}/security (solo el estado)']],
        'llamadas' => ['name' => 'Llamadas', 'brings' => 'Tiempo en llamada, total del día', 'from' => 'Ventana al frente: Teams, Zoom, Webex o Meet', 'origin' => 'device', 'per_device' => true, 'family' => 'calls', 'fail_step' => 1,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Ventana al frente (Teams, Zoom, Webex, Meet)', 'Sincronización del agente (/v1/client/sync)', 'activity_snapshots', 'Resumen del día', '/users/{id}/activity']],
        'instalacion' => ['name' => 'Instalación de programas', 'brings' => 'Si el bloqueo de instalaciones está aplicado', 'from' => 'AppLocker de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'InstallEnforcer', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['AppLocker de Windows', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'Resumen de protección', '/devices/{id}/security y /protection']],
        'actualizaciones' => ['name' => 'Actualizaciones del agente', 'brings' => 'Versión instalada y resultado de la última actualización', 'from' => 'Instalador del agente', 'origin' => 'device', 'per_device' => true, 'family' => 'updates', 'control' => 'UpdateManager', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Instalador del agente', 'Sincronización del agente (/v1/client/sync)', 'devices y security_reports', 'No se calcula', '/devices/{id}']],
        'inventario' => ['name' => 'Inventario', 'brings' => 'Nombre, Windows, procesador, memoria, disco y serie', 'from' => 'Registro de Windows y BIOS', 'origin' => 'device', 'per_device' => true, 'family' => 'inventory', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Registro de Windows y BIOS', 'Sincronización del agente (/v1/client/sync)', 'devices', 'No se calcula', '/devices/{id}']],
        'restauracion' => ['name' => 'Punto de restauración', 'brings' => 'Si Windows creó el punto de restauración', 'from' => 'Restaurar sistema de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'RestorePoint', 'notices' => ['restore_point_failed'], 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Restaurar sistema de Windows', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'No se calcula', '/devices/{id}/security']],
        'hora' => ['name' => 'Hora del equipo', 'brings' => 'Si el reloj está bien y quién lo corrigió', 'from' => 'Servicio de hora de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'TimeSync', 'notices' => ['time_resync_failed'], 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Servicio de hora de Windows', 'Sincronización del agente (/v1/client/sync)', 'security_reports y client_logs', 'No se calcula', '/devices/{id}/security']],
        'recepcion' => ['name' => 'Recepción de datos', 'brings' => 'Envíos de los equipos que el servidor aceptó o rechazó', 'from' => 'Registro de accesos del servidor', 'origin' => 'server', 'per_device' => false, 'family' => 'reception', 'fail_step' => 1,
            'steps' => ['na', 'ok', 'na', 'na', 'na'], 'texts' => ['No viene del equipo', 'Sincronización del agente (/v1/client/sync)', 'No aplica', 'No aplica', 'No aplica']],
        'productividad' => ['name' => 'Productividad', 'brings' => 'Resumen del día, foco y productividad por persona', 'from' => 'La calcula el servidor con Actividad y Aplicaciones', 'origin' => 'server', 'per_device' => false, 'family' => 'productivity', 'fail_step' => 3,
            'steps' => ['na', 'na', 'ok', 'ok', 'ok'], 'texts' => ['No viene del equipo', 'No se envía', 'day_summary y focus_daily', 'Tarea cada 10 minutos', '/reports/productivity y /day-summary']],
        'apps' => ['name' => 'Aplicaciones y ventanas', 'brings' => 'Programa, título de ventana, inicio, fin y tiempo', 'from' => 'Ventana al frente en Windows', 'origin' => 'device', 'per_device' => false, 'family' => 'people', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Ventana al frente en Windows', 'Sincronización del agente (/v1/client/sync)', 'episodes', 'Uso por aplicación y clasificación', '/users/{id}/windows y /reports/apps']],
        'sitios' => ['name' => 'Sitios web visitados', 'brings' => 'Nombre del sitio en el navegador', 'from' => 'Lo deduce el servidor del título de la ventana', 'origin' => 'server', 'per_device' => false, 'family' => 'sites', 'fail_step' => 3,
            'steps' => ['na', 'na', 'ok', 'ok', 'ok'], 'texts' => ['No viene del equipo', 'No se envía', 'episodes.site', 'Compara el título con la lista de sitios', '/users/{id}/windows']],
        'ingreso' => ['name' => 'Primer ingreso del día', 'brings' => 'A qué hora inició sesión y si llegó tarde', 'from' => 'Inicio de sesión en Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'notices', 'component' => 'Presence', 'codes' => ['first_login', 'late_login'], 'bad' => false, 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'na'], 'texts' => ['Inicio de sesión en Windows', 'Sincronización del agente (/v1/client/sync)', 'client_logs', 'No se usa en los reportes', 'No se entrega']],
        'puertas' => ['name' => 'Entradas por puerta', 'brings' => 'Persona, puerta, hora, entrada o salida', 'from' => 'Control de acceso, a través de AZC One', 'origin' => 'external', 'per_device' => false, 'family' => 'doors', 'fail_step' => 1,
            'steps' => ['na', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['No viene del equipo', 'Sincronización con AZC One', 'check_ins', 'Hechos del día', '/doors/passes y /doors/daily']],
        'web' => ['name' => 'Bloqueo web', 'brings' => 'Si las reglas de sitios están aplicadas', 'from' => 'Políticas del navegador', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'WebEnforcer', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Políticas del navegador', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'Resumen de protección', '/devices/{id}/security']],
        'usb' => ['name' => 'Bloqueo de USB', 'brings' => 'Si el bloqueo de memorias está aplicado', 'from' => 'Políticas de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'UsbEnforcer', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Políticas de Windows', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'Resumen de protección', '/devices/{id}/security']],
        'descargas' => ['name' => 'Control de descargas', 'brings' => 'Si el control de descargas está aplicado', 'from' => 'Políticas del navegador', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'DownloadEnforcer', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Políticas del navegador', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'Resumen de protección', '/devices/{id}/security']],
        'bloqueo' => ['name' => 'Bloqueo del equipo', 'brings' => 'Si el equipo está bloqueado por Keeper', 'from' => 'Servicio del agente', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'DeviceLock', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Servicio del agente', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'No se calcula', '/devices/{id}/security']],
        'integridad' => ['name' => 'Integridad del agente', 'brings' => 'Si alguien modificó los archivos del agente', 'from' => 'Huella de los archivos del agente', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'TamperGuard', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Huella de los archivos', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'No se calcula', '/devices/{id}/security']],
        'cambiohora' => ['name' => 'Cambio de hora bloqueado', 'brings' => 'Si la persona puede cambiar el reloj', 'from' => 'Permisos de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'TimeChangeLock', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'ok'], 'texts' => ['Permisos de Windows', 'Sincronización del agente (/v1/client/sync)', 'security_reports', 'No se calcula', '/devices/{id}/security']],
        'sac' => ['name' => 'Smart App Control', 'brings' => 'Si Smart App Control está encendido', 'from' => 'Registro de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'SmartAppControl', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'na'], 'texts' => ['Registro de Windows', 'Sincronización del agente (/v1/client/sync)', 'devices.specs', 'Resumen de protección', 'No se entrega, por decisión']],
        'k3' => ['name' => 'Restos de Keeper 3', 'brings' => 'Si Keeper 3 sigue instalado o corriendo', 'from' => 'Procesos y arranque de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'control', 'control' => 'LegacyK3', 'notices' => ['legacy_k3_running'], 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'na'], 'texts' => ['Procesos y arranque', 'Sincronización del agente (/v1/client/sync)', 'devices.specs', 'No se calcula', 'No se entrega, por decisión']],
        'ubicacion' => ['name' => 'Ubicación del equipo', 'brings' => 'Coordenadas, precisión, Wi-Fi y red', 'from' => 'Ubicación de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'location', 'control' => 'Location', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Ubicación de Windows, cada 15 min en horario', 'Sincronización del agente (/v1/client/sync)', 'device_locations', 'Compara con las sedes', 'Cerrado al Portal']],
        'endurecimiento' => ['name' => 'Endurecimiento de Windows', 'brings' => 'Paso en que va el endurecimiento', 'from' => 'Cuentas locales de Windows', 'origin' => 'device', 'per_device' => true, 'family' => 'hardening', 'control' => 'LocalAccountHardening', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'ok', 'ok'], 'texts' => ['Cuentas locales de Windows', 'Sincronización del agente (/v1/client/sync)', 'device_hardening_status', 'Resumen de protección', '/protection']],
        'ordenes' => ['name' => 'Órdenes remotas', 'brings' => 'Resultado de bloquear, reiniciar, apagar o borrar', 'from' => 'Servicio del agente', 'origin' => 'device', 'per_device' => false, 'family' => 'commands', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'na'], 'texts' => ['Servicio del agente', 'Sincronización del agente (/v1/client/sync)', 'device_command_results', 'No se calcula', 'No se entrega']],
        'apagado' => ['name' => 'Apagado programado', 'brings' => 'Cada apagado o reinicio por horario', 'from' => 'Servicio del agente', 'origin' => 'device', 'per_device' => true, 'family' => 'power', 'control' => 'PowerScheduler', 'fail_step' => 0,
            'steps' => ['ok', 'ok', 'ok', 'na', 'na'], 'texts' => ['Servicio del agente', 'Nada que enviar', 'power_schedule_runs (vacía)', 'No se calcula', 'No se entrega']],
        'cumplimiento' => ['name' => 'Cumplimiento', 'brings' => 'Avisos de doble empleo y de programas sospechosos', 'from' => 'Lo calcula el servidor con Actividad y Aplicaciones', 'origin' => 'server', 'per_device' => false, 'family' => 'compliance', 'fail_step' => 4,
            'steps' => ['na', 'na', 'ok', 'ok', 'ok'], 'texts' => ['No viene del equipo', 'No se envía', 'dual_job_alerts', 'Busca patrones en la actividad', 'Solo el total']],
        'estadoequipo' => ['name' => 'Estado físico del equipo', 'brings' => 'Batería, internet, pantallas, teclado, mouse, gráfica, Windows Update y problemas', 'from' => 'Windows, el disco y la batería', 'origin' => 'device', 'per_device' => false, 'family' => 'absent', 'fail_step' => 0,
            'steps' => ['off', 'off', 'off', 'off', 'off'], 'texts' => ['Falta en el agente', 'Falta en el contrato', 'Falta la tabla', 'Faltan los avisos', 'Falta decidir si se entrega']],
    ];
}
