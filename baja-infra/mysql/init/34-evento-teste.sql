-- Test events (BAJAAPP-160) for the dev database.
--
-- Runs once, on the first boot of the mysql container, after 33. Leaves the
-- database as PropelMigration_1799700000 leaves an existing one, and records
-- that migration as applied so `propel migration:migrate` does not run it again.

USE baja_resultados;

-- >>> DDL
ALTER TABLE `evento`

  ADD `teste` TINYINT(1) DEFAULT 0 NOT NULL AFTER `carga_horaria`;
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799700000);
