-- Llave del Portal (servidor a servidor, decision de Koichi 2026-11-26). Una integracion de tipo 'portal' por llave,
-- con su principal 'integration' para la auditoria. El token va con hash; el secreto de la firma, cifrado (Keeper lo
-- necesita para verificar). portal_requests: un pedido por fila, entregado o negado con su motivo; se borra a los 90 dias.
ALTER TABLE integrations MODIFY auth_type ENUM('api_key','oauth2','portal') NOT NULL;

CREATE TABLE IF NOT EXISTS portal_keys (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  token_hash BINARY(32) NOT NULL,
  secret_ciphertext VARBINARY(128) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  revoked_at DATETIME(6) NULL,
  last_used_at DATETIME(6) NULL,
  PRIMARY KEY (tenant_id, id),
  UNIQUE KEY portal_keys_token (token_hash),
  FOREIGN KEY (tenant_id, id) REFERENCES integrations (tenant_id, id),
  FOREIGN KEY (tenant_id) REFERENCES tenants (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS portal_key_nonces (
  tenant_id BINARY(16) NOT NULL,
  key_id BINARY(16) NOT NULL,
  nonce_hash BINARY(32) NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  PRIMARY KEY (tenant_id, key_id, nonce_hash),
  KEY portal_key_nonces_expires (tenant_id, key_id, expires_at),
  FOREIGN KEY (tenant_id, key_id) REFERENCES portal_keys (tenant_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS portal_requests (
  tenant_id BINARY(16) NOT NULL,
  id BINARY(16) NOT NULL,
  key_id BINARY(16) NOT NULL,
  at DATETIME(6) NOT NULL,
  subject_kind ENUM('firm','person','boss') NULL,
  subject_id BINARY(16) NULL,
  portal_account VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
  operation VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_user_id BINARY(16) NULL,
  outcome ENUM('delivered','denied') NOT NULL,
  reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  http_status SMALLINT UNSIGNED NOT NULL,
  request_id BINARY(16) NOT NULL,
  PRIMARY KEY (tenant_id, id),
  KEY portal_requests_subject (tenant_id, subject_kind, subject_id, at),
  KEY portal_requests_target (tenant_id, target_user_id, at),
  KEY portal_requests_at (tenant_id, at),
  FOREIGN KEY (tenant_id, key_id) REFERENCES portal_keys (tenant_id, id),
  CONSTRAINT portal_requests_subject_pair CHECK ((subject_kind IS NULL) = (subject_id IS NULL)),
  CONSTRAINT portal_requests_reason CHECK (outcome = 'delivered' OR reason IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
