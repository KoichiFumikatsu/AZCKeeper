-- Ventanas propias de Windows como «sistema» en la base de la plataforma (decision del dueno 2026-11-24): no suman a
-- productividad, focus, distraccion ni sin clasificar. La inactividad no cambia: la decide el teclado y el raton (resumen
-- del agente), no la ventana que quede al frente. Fuera a proposito: explorer, ApplicationFrameHost, SnippingTool, Taskmgr,
-- mmc, msiexec, rundll32 y QuickAssist (uso real, o conviene verlas).
--
-- Solo datos de la base de la plataforma; «sistema» manda sobre la categoria de la empresa (0056). Repetible. No recalcula
-- dias pasados: aplica desde el proximo calculo de cada dia.
INSERT INTO app_classification (tenant_id,id,process_name,category,label) VALUES
  (0x00000000000040008000000000000001, UNHEX(MD5('app:shellhost')), 'ShellHost', 'system', 'Paneles de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:shellexperiencehost')), 'ShellExperienceHost', 'system', 'Paneles de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:searchhost')), 'SearchHost', 'system', 'Búsqueda de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:searchapp')), 'SearchApp', 'system', 'Búsqueda de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:startmenuexperiencehost')), 'StartMenuExperienceHost', 'system', 'Menú Inicio de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:pickerhost')), 'PickerHost', 'system', 'Elegir archivo (Windows)'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:dwm')), 'dwm', 'system', 'Escritorio de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:credentialuibroker')), 'CredentialUIBroker', 'system', 'Contraseña de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:openwith')), 'OpenWith', 'system', 'Abrir con (Windows)'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:werfault')), 'WerFault', 'system', 'Aviso de error de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:easeofaccessdialog')), 'EaseOfAccessDialog', 'system', 'Accesibilidad de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:splwow64')), 'splwow64', 'system', 'Impresión de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:widgetboard')), 'WidgetBoard', 'system', 'Widgets de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:webexperiencehostapp')), 'WebExperienceHostApp', 'system', 'Widgets de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:systemsettingsadminflows')), 'SystemSettingsAdminFlows', 'system', 'Permisos de Windows'),
  (0x00000000000040008000000000000001, UNHEX(MD5('app:dllhost')), 'dllhost', 'system', 'Componente de Windows')
ON DUPLICATE KEY UPDATE category = 'system', label = VALUES(label), version = version + 1;
