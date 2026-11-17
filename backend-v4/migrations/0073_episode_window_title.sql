-- Titulos de ventana (decision del dueno 2026-11-17: «Keeper debe entregar tambien los titulos de ventana; el Keeper
-- anterior ya los tenia»). Desde ahora Ingest guarda el titulo cuando la persona tiene la funcion «Sitios web visitados»
-- (sitios), la misma que ya decide si se deriva el sitio. El agente (SessionProtocol) y el contrato (Episode.window_title)
-- aceptan hasta 1024 caracteres y la columna tenia 512: se amplia para guardar el titulo completo, sin recortarlo.
-- Sin indice sobre la columna; utf8mb4 ya usaba 2 bytes de longitud (512 x 4 > 255) y los sigue usando (1024 x 4), asi
-- que MySQL 8 y MariaDB pueden ampliar el VARCHAR en el sitio (sin copiar la tabla); las particiones no cambian.
ALTER TABLE episodes MODIFY COLUMN window_title VARCHAR(1024) NULL;
