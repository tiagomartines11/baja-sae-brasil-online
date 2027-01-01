-- HR may put another photo in the place of a person's (BAJAAPP-175), for the
-- dev database.
--
-- Runs once, on the first boot of the mysql container, after 37. The same SQL
-- as PropelMigration_1799720000, which explains it, and records it as applied
-- so `propel migration:migrate` does not run it again.

SET NAMES utf8mb4;

USE baja_resultados;

ALTER TABLE `pessoa_foto_remocao`
    ADD COLUMN `codigo_novo` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'the photo HR put in its place (pessoa_foto.codigo). Empty: HR only removed it' AFTER `motivo`;

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799720000);
