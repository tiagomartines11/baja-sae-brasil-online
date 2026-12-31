-- The areas of expertise a person writes by hand (BAJAAPP-173), for the dev
-- database.
--
-- Runs once, on the first boot of the mysql container, after 36. The same SQL
-- as PropelMigration_1799710000, which explains it, and records it as applied
-- so `propel migration:migrate` does not run it again.

SET NAMES utf8mb4;

USE baja_resultados;

ALTER TABLE `pessoa`
    ADD COLUMN `outras_areas` VARCHAR(200) NULL COMMENT 'areas of expertise that are not in area_atuacao, as the person wrote them, separated by commas';

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799710000);
