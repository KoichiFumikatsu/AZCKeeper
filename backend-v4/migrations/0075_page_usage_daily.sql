-- Paginas de navegador sin reconocer, por fecha, persona y nombre de pagina (decision del dueno 2026-11-24: una pagina que no
-- se reconoce cuenta como sin clasificar y queda a la vista para revisarla). La llena ProductivityWorker con AppUsage, en el
-- mismo recorrido y las mismas fechas (event_date, UTC) que app_usage_daily (0074); GET /app-classification suma 7 dias de
-- esta tabla para «paginas por revisar» y nunca recorre episodes.
--
-- page = ultimo segmento del titulo sin el nombre del navegador (Ingest::pageName), hasta 120 caracteres (el largo del texto
-- que reconoce un sitio, app_sites.pattern). Toma la intercalacion real de episodes.window_title, como 0074 con process_name.
-- Puede traer nombres de clientes: la respuesta solo lista los de 3 o mas personas; el resto va sumado sin nombre.
--
-- Solo crea una tabla nueva y vacia: no modifica ni recorre episodes. Repetible: IF NOT EXISTS. Va antes que el codigo que la
-- usa. No hay nada que llenar: solo cuentan los episodios que entren desde el despliegue.

SET @page_collation = COALESCE((SELECT collation_name FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'episodes' AND column_name = 'window_title'), 'utf8mb4_0900_ai_ci');
SET @sql = CONCAT('CREATE TABLE IF NOT EXISTS page_usage_daily (
  tenant_id BINARY(16) NOT NULL,
  day DATE NOT NULL,
  user_id BINARY(16) NOT NULL,
  page VARCHAR(120) CHARACTER SET utf8mb4 COLLATE ', @page_collation, ' NOT NULL,
  active_seconds BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (tenant_id, day, user_id, page),
  CONSTRAINT page_usage_daily_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
