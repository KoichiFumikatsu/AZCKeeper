-- Reglas y apagados por firma (fase 4 del motor, decision del dueno 2026-11-25): la firma va entre el area y la persona.
-- Las restricciones y el indice unico los nombro el motor de la base al crearlos (MySQL y MariaDB les ponen nombres
-- distintos): se buscan por su texto y se reemplazan por unos con nombre, como en 0035.

-- 1) Indice unico sobre scope_target: hay que soltarlo para rehacer la columna generada.
SET @pa_idx = (SELECT index_name FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'policy_assignments' AND column_name = 'scope_target' AND non_unique = 0 LIMIT 1);
SET @pa_sql = IF(@pa_idx IS NULL, 'DO 0', CONCAT('ALTER TABLE policy_assignments DROP INDEX `', @pa_idx, '`'));
PREPARE pa_stmt FROM @pa_sql; EXECUTE pa_stmt; DEALLOCATE PREPARE pa_stmt;

-- 2) CHECK de tipos (area_kind/site_kind/priority).
SET @pa_kinds = (SELECT c.constraint_name FROM information_schema.table_constraints c
  JOIN information_schema.check_constraints k ON k.constraint_schema = c.constraint_schema AND k.constraint_name = c.constraint_name
  WHERE c.table_schema = DATABASE() AND c.table_name = 'policy_assignments' AND c.constraint_type = 'CHECK'
    AND k.check_clause LIKE '%area_kind%' LIMIT 1);
SET @pa_sql = IF(@pa_kinds IS NULL, 'DO 0', CONCAT('ALTER TABLE policy_assignments DROP CONSTRAINT `', @pa_kinds, '`'));
PREPARE pa_stmt FROM @pa_sql; EXECUTE pa_stmt; DEALLOCATE PREPARE pa_stmt;

-- 3) CHECK de forma por alcance (nombra user_id y device_id; el de global solo nombra tenant_id).
SET @pa_shape = (SELECT c.constraint_name FROM information_schema.table_constraints c
  JOIN information_schema.check_constraints k ON k.constraint_schema = c.constraint_schema AND k.constraint_name = c.constraint_name
  WHERE c.table_schema = DATABASE() AND c.table_name = 'policy_assignments' AND c.constraint_type = 'CHECK'
    AND k.check_clause LIKE '%user_id%' AND k.check_clause LIKE '%device_id%' LIMIT 1);
SET @pa_sql = IF(@pa_shape IS NULL, 'DO 0', CONCAT('ALTER TABLE policy_assignments DROP CONSTRAINT `', @pa_shape, '`'));
PREPARE pa_stmt FROM @pa_sql; EXECUTE pa_stmt; DEALLOCATE PREPARE pa_stmt;

-- 4) Columnas de la firma y alcance nuevo.
ALTER TABLE policy_assignments
  DROP COLUMN scope_target,
  MODIFY scope ENUM('global','tenant','area','site','firm','user','device') NOT NULL,
  ADD COLUMN firm_id BINARY(16) NULL AFTER site_kind,
  ADD COLUMN firm_kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'firm' AFTER firm_id;

-- 5) La columna generada, su indice unico y las restricciones, ahora con la firma y con nombre.
ALTER TABLE policy_assignments
  ADD COLUMN scope_target BINARY(16) GENERATED ALWAYS AS (COALESCE(area_id,site_id,firm_id,user_id,device_id,tenant_id)) STORED AFTER enabled,
  ADD UNIQUE KEY policy_assignments_target (tenant_id, scope, scope_target, priority),
  ADD CONSTRAINT policy_assignments_firm FOREIGN KEY (tenant_id, firm_id, firm_kind) REFERENCES org_units (tenant_id, id, kind),
  ADD CONSTRAINT policy_assignments_kinds CHECK (area_kind = 'area' AND site_kind = 'site' AND firm_kind = 'firm' AND priority <= 10000),
  ADD CONSTRAINT policy_assignments_shape CHECK (
    (scope IN ('global','tenant') AND area_id IS NULL AND site_id IS NULL AND firm_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'area' AND area_id IS NOT NULL AND site_id IS NULL AND firm_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'site' AND site_id IS NOT NULL AND area_id IS NULL AND firm_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'firm' AND firm_id IS NOT NULL AND area_id IS NULL AND site_id IS NULL AND user_id IS NULL AND device_id IS NULL)
    OR (scope = 'user' AND user_id IS NOT NULL AND area_id IS NULL AND site_id IS NULL AND firm_id IS NULL AND device_id IS NULL)
    OR (scope = 'device' AND device_id IS NOT NULL AND area_id IS NULL AND site_id IS NULL AND firm_id IS NULL AND user_id IS NULL));

-- 6) Apagado programado por firma.
ALTER TABLE power_schedule_targets MODIFY kind ENUM('tenant','site','area','firm','user','device') NOT NULL;
