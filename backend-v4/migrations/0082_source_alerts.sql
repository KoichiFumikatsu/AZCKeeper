-- Aviso de fuentes caidas o frenadas (docs/superpowers/specs/2026-12-01-aviso-fuente-caida-design.md): un episodio por
-- fila. SourceHealth (config/source-health.php) lo abre, lo actualiza y lo cierra; cada correo sale una sola vez.
-- open_source_id solo tiene valor mientras el episodio esta abierto: un solo episodio abierto por fuente y tipo.
-- Sin ON DELETE CASCADE (MySQL no lo permite sobre la columna base de una columna generada): DataSources::delete los borra.
CREATE TABLE IF NOT EXISTS source_alerts (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  source_id BINARY(16) NOT NULL,
  kind ENUM('stale','blocked') NOT NULL,
  opened_at DATETIME(6) NOT NULL,
  last_good_at DATETIME(6) NULL,
  last_error VARCHAR(80) NULL,
  failed_runs INT UNSIGNED NOT NULL DEFAULT 0,
  closed_at DATETIME(6) NULL,
  open_mail ENUM('pending','sent','skipped','failed') NOT NULL,
  close_mail ENUM('pending','sent','skipped','failed') NULL,
  mail_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  open_source_id BINARY(16) GENERATED ALWAYS AS (IF(closed_at IS NULL, source_id, NULL)) STORED,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY source_alerts_open (tenant_id, open_source_id, kind),
  KEY source_alerts_source (tenant_id, source_id, closed_at),
  FOREIGN KEY (tenant_id, source_id) REFERENCES data_sources (tenant_id, id),
  CONSTRAINT source_alerts_close CHECK ((closed_at IS NULL) = (close_mail IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
