-- Pantallazos (decisiones de Koichi 2026-11-27, plan docs/superpowers/plans/2026-11-27-pantallazos.md): una fila por
-- imagen subida (la imagen va cifrada en disco, fuera de la web: ScreenshotStore) y una por medicion del modo medir.
-- Se guardan tantos dias como minutos tiene el intervalo (expires_at). La funcion 'pantallazos' no se enciende aqui
-- para ningun cliente (tenant_features): la enciende Koichi. Entra al plan Completo, que tiene todas las funciones de
-- persona; una persona solo la tiene si su plan la incluye Y su empresa la tiene encendida (PersonPlans).
CREATE TABLE IF NOT EXISTS screenshots (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  device_id BINARY(16) NOT NULL,
  user_id BINARY(16) NULL,
  event_id BINARY(16) NOT NULL,
  taken_at DATETIME(6) NOT NULL,
  day DATE NOT NULL,
  monitor TINYINT UNSIGNED NOT NULL,
  width SMALLINT UNSIGNED NOT NULL,
  height SMALLINT UNSIGNED NOT NULL,
  quality TINYINT UNSIGNED NOT NULL,
  grayscale BOOLEAN NOT NULL,
  interval_minutes TINYINT UNSIGNED NOT NULL,
  bytes INT UNSIGNED NOT NULL,
  sha256 BINARY(32) NOT NULL,
  received_at DATETIME(6) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY screenshots_event (tenant_id, device_id, event_id, monitor),
  KEY screenshots_user_day (tenant_id, user_id, day, taken_at),
  KEY screenshots_expires (expires_at),
  CONSTRAINT screenshots_device_fk FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id),
  CONSTRAINT screenshots_interval CHECK (interval_minutes IN (10, 15, 30)),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS screenshot_measures (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  device_id BINARY(16) NOT NULL,
  user_id BINARY(16) NULL,
  event_id BINARY(16) NOT NULL,
  taken_at DATETIME(6) NOT NULL,
  monitor TINYINT UNSIGNED NOT NULL,
  source_width SMALLINT UNSIGNED NOT NULL,
  source_height SMALLINT UNSIGNED NOT NULL,
  width SMALLINT UNSIGNED NOT NULL,
  quality TINYINT UNSIGNED NOT NULL,
  grayscale BOOLEAN NOT NULL,
  bytes INT UNSIGNED NOT NULL,
  encode_ms SMALLINT UNSIGNED NOT NULL,
  interval_minutes TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY screenshot_measures_event (tenant_id, device_id, event_id, monitor, width, quality, grayscale),
  KEY screenshot_measures_taken (tenant_id, taken_at),
  CONSTRAINT screenshot_measures_device_fk FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id),
  CONSTRAINT screenshot_measures_interval CHECK (interval_minutes IN (10, 15, 30)),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

INSERT INTO permissions (code, label, resource, action, delegable, platform_only)
SELECT 'pantallazos.ver', 'pantallazos.ver', 'pantallazos', 'ver', 1, 0
WHERE NOT EXISTS (SELECT 1 FROM permissions WHERE code = 'pantallazos.ver');

INSERT INTO person_plan_items (tenant_id, plan_id, feature_code)
SELECT p.tenant_id, p.id, 'pantallazos' FROM person_plans p
WHERE p.tenant_id = 0x00000000000040008000000000000001 AND p.name = 'Completo'
  AND NOT EXISTS (SELECT 1 FROM person_plan_items i WHERE i.tenant_id = p.tenant_id AND i.plan_id = p.id AND i.feature_code = 'pantallazos');
