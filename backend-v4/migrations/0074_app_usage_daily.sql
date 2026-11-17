-- Uso por aplicacion de los ultimos 30 dias para la clasificacion (GET /app-classification, 2026-11-17). Se sumaba en cada
-- consulta desde episodes: ~17 s para un cliente de ~300 personas (3,9 M episodios en 30 dias, servidor con HDD). Ahora
-- ProductivityWorker deja el uso por fecha, persona y clave al recalcular cada dia y la clasificacion suma esta tabla.
--
-- app_usage_daily: day = episodes.event_date (fecha UTC del inicio, la misma que filtraba la consulta); app_key = la clave
-- de la clasificacion, IF(site IS NULL, process_name, CONCAT('site:', site)); todas las apps, tambien las de sistema.
-- app_key toma la intercalacion real de episodes.process_name: agrupar por clave da los mismos grupos que la consulta anterior.
-- app_usage_days: una fila por cliente y fecha con data_through (desde cuando los datos escritos de esa fecha ya incluian
-- todo lo confirmado). Recalcular un dia local reescribe tres fechas UTC y dos recalculos vecinos comparten fechas: esta fila
-- ordena esas escrituras (se toma en exclusivo) y evita que un calculo con datos mas viejos pise a uno mas nuevo.
--
-- Solo crea dos tablas nuevas y vacias: no modifica ni recorre episodes ni episode_daily. Repetible: IF NOT EXISTS.
-- Los ultimos 31 dias se llenan despues de desplegar con tools/backfill-app-usage.php.

SET @app_key_collation = COALESCE((SELECT collation_name FROM information_schema.columns WHERE table_schema = DATABASE()
    AND table_name = 'episodes' AND column_name = 'process_name'), 'utf8mb4_0900_ai_ci');
SET @sql = CONCAT('CREATE TABLE IF NOT EXISTS app_usage_daily (
  tenant_id BINARY(16) NOT NULL,
  day DATE NOT NULL,
  user_id BINARY(16) NOT NULL,
  app_key VARCHAR(160) CHARACTER SET utf8mb4 COLLATE ', @app_key_collation, ' NOT NULL,
  active_seconds BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (tenant_id, day, user_id, app_key),
  CONSTRAINT app_usage_daily_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS app_usage_days (
  tenant_id BINARY(16) NOT NULL,
  day DATE NOT NULL,
  data_through DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, day),
  CONSTRAINT app_usage_days_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
