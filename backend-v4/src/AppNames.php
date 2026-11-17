<?php
declare(strict_types=1);
namespace Keeper;

// Nombre legible de una aplicacion (pedido del dueno 2026-11-17: «Word en vez de WINWORD»). El agente solo envia el
// nombre del proceso, asi que el nombre sale del servidor. Orden: etiqueta de la empresa en el catalogo
// (app_classification.label) -> etiqueta de la base de la plataforma -> este diccionario -> el proceso tal cual.
// Solo nombres: nada de aqui clasifica ni cambia process_name ni la clave del catalogo.
final class AppNames
{
    /**
     * Procesos conocidos de Windows -> nombre legible. Clave en minusculas y sin «.exe». Entra un proceso solo cuando se
     * sabe con certeza que es; si el nombre es ambiguo (terminal64, Wave) no entra y se muestra el proceso: un nombre
     * equivocado es peor que el nombre del proceso. Componentes de Windows, en espanol como los nombra Windows; productos,
     * como los escribe el fabricante.
     */
    private const NAMES = [
        // Microsoft 365
        'winword' => 'Word', 'excel' => 'Excel', 'powerpnt' => 'PowerPoint', 'outlook' => 'Outlook', 'olk' => 'Outlook (nuevo)',
        'onenote' => 'OneNote', 'onenoteim' => 'OneNote', 'msaccess' => 'Microsoft Access', 'visio' => 'Microsoft Visio',
        'winproj' => 'Microsoft Project', 'mspub' => 'Microsoft Publisher', 'infopath' => 'Microsoft InfoPath', 'lync' => 'Skype Empresarial',
        'onedrive' => 'OneDrive', 'pbidesktop' => 'Power BI Desktop', 'ms-teams' => 'Microsoft Teams', 'msteams' => 'Microsoft Teams',
        'teams' => 'Microsoft Teams', 'hxoutlook' => 'Correo de Windows', 'hxcalendarappimm' => 'Calendario de Windows',
        // Otras suites de oficina y correo (soffice es el mismo proceso en LibreOffice y en OpenOffice)
        'soffice' => 'LibreOffice / OpenOffice', 'soffice.bin' => 'LibreOffice / OpenOffice', 'wps' => 'WPS Office', 'thunderbird' => 'Thunderbird',
        // Navegadores
        'chrome' => 'Google Chrome', 'msedge' => 'Microsoft Edge', 'microsoftedge' => 'Microsoft Edge', 'msedgewebview2' => 'Microsoft Edge WebView2',
        'firefox' => 'Firefox', 'brave' => 'Brave', 'opera' => 'Opera', 'vivaldi' => 'Vivaldi', 'iexplore' => 'Internet Explorer',
        // PDF
        'acrobat' => 'Adobe Acrobat', 'acrord32' => 'Adobe Acrobat Reader', 'acrodist' => 'Adobe Acrobat Distiller', 'foxitpdfreader' => 'Foxit PDF Reader',
        'foxitreader' => 'Foxit Reader', 'foxitpdfeditor' => 'Foxit PDF Editor', 'foxitphantompdf' => 'Foxit PhantomPDF', 'sumatrapdf' => 'SumatraPDF',
        'pdfxedit' => 'PDF-XChange Editor', 'nitropdf' => 'Nitro PDF Pro', 'pdfelement' => 'PDFelement',
        // Reuniones, chat y telefonia
        'zoom' => 'Zoom', 'ciscocollabhost' => 'Webex', 'webexmta' => 'Webex Meetings', 'atmgr' => 'Webex Meetings', 'whatsapp' => 'WhatsApp',
        'whatsapp.root' => 'WhatsApp', 'telegram' => 'Telegram', 'slack' => 'Slack', 'discord' => 'Discord', 'skype' => 'Skype', 'skypeapp' => 'Skype',
        'signal' => 'Signal', 'ringcentral' => 'RingCentral', 'zoiper5' => 'Zoiper', 'microsip' => 'MicroSIP', '3cxdesktopapp' => '3CX',
        // Acceso remoto
        'mstsc' => 'Conexión a Escritorio remoto', 'msrdc' => 'Escritorio remoto de Microsoft', 'anydesk' => 'AnyDesk', 'teamviewer' => 'TeamViewer',
        'rustdesk' => 'RustDesk', 'dwagent' => 'DWService', 'vncviewer' => 'VNC Viewer', 'screenconnect.windowsclient' => 'ScreenConnect',
        'quickassist' => 'Asistencia rápida', 'msra' => 'Asistencia remota de Windows',
        // Windows: escritorio, busqueda, configuracion y herramientas del sistema
        'explorer' => 'Explorador de archivos', 'searchhost' => 'Búsqueda de Windows', 'searchapp' => 'Búsqueda de Windows', 'searchui' => 'Búsqueda de Windows',
        'shellexperiencehost' => 'Inicio y barra de tareas de Windows', 'startmenuexperiencehost' => 'Menú Inicio de Windows',
        'applicationframehost' => 'Aplicaciones de Windows', 'textinputhost' => 'Experiencia de entrada de Windows',
        'systemsettings' => 'Configuración de Windows', 'systemsettingsadminflows' => 'Configuración de Windows', 'control' => 'Panel de control',
        'taskmgr' => 'Administrador de tareas', 'mmc' => 'Consola de administración de Microsoft (MMC)', 'regedit' => 'Editor del Registro',
        'msinfo32' => 'Información del sistema', 'openwith' => 'Abrir con', 'lockapp' => 'Pantalla de bloqueo de Windows',
        'logonui' => 'Inicio de sesión de Windows', 'consent' => 'Control de cuentas de usuario', 'dwm' => 'Administrador de ventanas del escritorio',
        'sechealthui' => 'Seguridad de Windows', 'msiexec' => 'Windows Installer', 'werfault' => 'Informe de errores de Windows',
        'sndvol' => 'Mezclador de volumen', 'widgets' => 'Widgets de Windows', 'winstore.app' => 'Microsoft Store', 'gamebar' => 'Xbox Game Bar',
        'conhost' => 'Host de ventana de consola',
        // Windows: accesorios y aplicaciones incluidas
        'notepad' => 'Bloc de notas', 'mspaint' => 'Paint', 'wordpad' => 'WordPad', 'write' => 'WordPad', 'calc' => 'Calculadora',
        'calculator' => 'Calculadora', 'calculatorapp' => 'Calculadora', 'snippingtool' => 'Recortes', 'screenclippinghost' => 'Recorte de pantalla',
        'screensketch' => 'Recorte y anotación', 'osk' => 'Teclado en pantalla', 'tabtip' => 'Teclado táctil', 'magnify' => 'Lupa', 'narrator' => 'Narrador',
        'microsoft.notes' => 'Notas rápidas', 'microsoft.photos' => 'Fotos', 'microsoft.media.player' => 'Reproductor multimedia',
        'wmplayer' => 'Reproductor de Windows Media', 'windowscamera' => 'Cámara', 'yourphone' => 'Enlace Móvil', 'phoneexperiencehost' => 'Enlace Móvil',
        'solitaire' => 'Microsoft Solitaire Collection', 'xboxapp' => 'Xbox', 'xboxpcapp' => 'Xbox',
        // Consolas y herramientas de desarrollo
        'cmd' => 'Símbolo del sistema', 'powershell' => 'Windows PowerShell', 'powershell_ise' => 'Windows PowerShell ISE', 'pwsh' => 'PowerShell',
        'windowsterminal' => 'Terminal de Windows', 'code' => 'Visual Studio Code', 'code - insiders' => 'Visual Studio Code Insiders',
        'devenv' => 'Visual Studio', 'ssms' => 'SQL Server Management Studio', 'azuredatastudio' => 'Azure Data Studio', 'notepad++' => 'Notepad++',
        'sublime_text' => 'Sublime Text', 'idea64' => 'IntelliJ IDEA', 'pycharm64' => 'PyCharm', 'studio64' => 'Android Studio', 'dbeaver' => 'DBeaver',
        'mysqlworkbench' => 'MySQL Workbench', 'pgadmin4' => 'pgAdmin 4', 'postman' => 'Postman', 'githubdesktop' => 'GitHub Desktop',
        'git-bash' => 'Git Bash', 'putty' => 'PuTTY', 'winscp' => 'WinSCP', 'filezilla' => 'FileZilla', 'virtualbox' => 'Oracle VirtualBox',
        'virtualboxvm' => 'Oracle VirtualBox', 'vmware' => 'VMware Workstation', 'docker desktop' => 'Docker Desktop',
        // Adobe, diseno y CAD
        'creative cloud' => 'Adobe Creative Cloud', 'adobe desktop service' => 'Adobe Creative Cloud', 'photoshop' => 'Adobe Photoshop',
        'illustrator' => 'Adobe Illustrator', 'indesign' => 'Adobe InDesign', 'afterfx' => 'Adobe After Effects', 'adobe premiere pro' => 'Adobe Premiere Pro',
        'lightroom' => 'Adobe Lightroom', 'figma' => 'Figma', 'canva' => 'Canva', 'acad' => 'AutoCAD',
        // Notas, asistentes, archivos y utilidades
        'notion' => 'Notion', 'evernote' => 'Evernote', 'obsidian' => 'Obsidian', 'chatgpt' => 'ChatGPT', 'claude' => 'Claude', 'grammarly.desktop' => 'Grammarly',
        'dropbox' => 'Dropbox', 'googledrivefs' => 'Google Drive', '7zfm' => '7-Zip', 'winrar' => 'WinRAR', 'keepass' => 'KeePass',
        '1password' => '1Password', 'bitwarden' => 'Bitwarden', 'snagit32' => 'Snagit', 'snagiteditor' => 'Snagit', 'obs64' => 'OBS Studio',
        'qbw32' => 'QuickBooks', 'qbw' => 'QuickBooks', 'saplogon' => 'SAP Logon',
        // Musica, video y juegos
        'spotify' => 'Spotify', 'vlc' => 'VLC media player', 'netflix' => 'Netflix', 'tiktok' => 'TikTok', 'steam' => 'Steam',
        'epicgameslauncher' => 'Epic Games Launcher',
        // Controladores y utilidades del fabricante
        'syntpenh' => 'Panel táctil Synaptics', 'syntphelper' => 'Panel táctil Synaptics', 'etdctrl' => 'Panel táctil ELAN',
        'ravcpl64' => 'Administrador de audio Realtek HD', 'rtkngui64' => 'Administrador de audio Realtek HD',
        'igcc' => 'Centro de comando de gráficos Intel', 'nvcplui' => 'Panel de control de NVIDIA', 'radeonsoftware' => 'AMD Radeon Software',
        'logioptionsplus' => 'Logi Options+', 'lghub' => 'Logitech G HUB',
    ];

    /** Etiquetas del catalogo (clave en minusculas): las de la empresa mandan sobre las de la base. Se leen una vez, al primer uso. */
    private ?array $labels = null;

    public function __construct(private Database $db, private string $tenant) {}

    /** Nombre del diccionario o null si el proceso no esta: sin distinguir mayusculas y sin el «.exe» final. */
    public static function known(string $process): ?string
    {
        $key = mb_strtolower($process, 'UTF-8');
        if (str_ends_with($key, '.exe')) { $key = substr($key, 0, -4); }
        return self::NAMES[$key] ?? null;
    }

    /** Nombre legible del proceso: etiqueta de la empresa -> etiqueta de la base -> diccionario -> el proceso tal cual. */
    public function name(string $process): string
    {
        return $this->label($process) ?? $process;
    }

    /** Lo mismo sin el ultimo paso: null si ni el catalogo ni el diccionario conocen el proceso. */
    public function label(string $process): ?string
    {
        return $this->labels()[mb_strtolower($process, 'UTF-8')] ?? self::known($process);
    }

    /**
     * La etiqueta es de la fila del catalogo: se busca por su clave sin distinguir mayusculas, como la busca la
     * clasificacion (ProductivityWorker); el «.exe» final solo lo ignora el diccionario.
     */
    private function labels(): array
    {
        if ($this->labels === null) {
            $own = []; $base = [];
            $rows = $this->db->run("SELECT tenant_id,process_name,label FROM app_classification WHERE tenant_id IN (?,?) AND label IS NOT NULL AND label<>''",
                [$this->tenant, Util::bin(AdminAuth::PLATFORM)])->fetchAll();
            foreach ($rows as $r) {
                $key = mb_strtolower($r['process_name'], 'UTF-8');
                if ($r['tenant_id'] === $this->tenant) { $own[$key] = $r['label']; } else { $base[$key] = $r['label']; }
            }
            $this->labels = $own + $base;
        }
        return $this->labels;
    }
}
