-- Puntaje de la persona por la llave del Portal (decision de Koichi 2026-11-30): pesos y limite de la puntualidad, cada
-- cambio con la fecha desde la que rige. Sin filas: 30/50/20 y 60 (ScoreSettings::DEFAULTS). La tolerancia no esta aqui:
-- es el margen de la empresa (punctuality_margins), el mismo del reporte de presencia.
CREATE TABLE IF NOT EXISTS score_settings (
  tenant_id BINARY(16) NOT NULL,
  from_day DATE NOT NULL,
  attendance_weight TINYINT UNSIGNED NOT NULL,
  productive_weight TINYINT UNSIGNED NOT NULL,
  punctuality_weight TINYINT UNSIGNED NOT NULL,
  late_limit_minutes SMALLINT UNSIGNED NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, from_day),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id),
  CONSTRAINT score_settings_weights CHECK (attendance_weight + productive_weight + punctuality_weight = 100),
  CONSTRAINT score_settings_limit CHECK (late_limit_minutes > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
