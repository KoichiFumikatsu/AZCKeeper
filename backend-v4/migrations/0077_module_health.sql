-- Estado de los modulos del motor (fase 2, 2026-11-25): lo escribe config/health-cron.php cada 10 minutos y lo leen las
-- pantallas de Modulos y el diagnostico de la ficha. Son datos que se recalculan solos: se pueden vaciar sin perder nada.
--
-- module_health: una fila por empresa y modulo (EngineModules). steps, failures y facts son listas cortas, sin nombres ni
-- titulos. module_health_devices: una fila por empresa, modulo y equipo activo, para los modulos que se miden por equipo.
--
-- Solo crea dos tablas nuevas y vacias: no modifica ni recorre ninguna existente. Repetible: IF NOT EXISTS. Va antes que el
-- codigo que las usa.

CREATE TABLE IF NOT EXISTS module_health (
  tenant_id BINARY(16) NOT NULL,
  module VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state ENUM('failing','ok','off','unknown') NOT NULL,
  with_data INT UNSIGNED NULL,
  expected INT UNSIGNED NULL,
  last_data_at DATETIME(6) NULL,
  steps JSON NOT NULL,
  failures JSON NOT NULL,
  facts JSON NOT NULL,
  calculated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, module),
  CONSTRAINT module_health_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS module_health_devices (
  tenant_id BINARY(16) NOT NULL,
  module VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  device_id BINARY(16) NOT NULL,
  state ENUM('failing','ok','off','missing') NOT NULL,
  reason VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  amount INT UNSIGNED NULL,
  last_data_at DATETIME(6) NULL,
  PRIMARY KEY (tenant_id, module, device_id),
  KEY module_health_device (tenant_id, device_id),
  CONSTRAINT module_health_devices_tenant_fk FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id),
  CONSTRAINT module_health_devices_device_fk FOREIGN KEY (tenant_id, device_id) REFERENCES devices (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
