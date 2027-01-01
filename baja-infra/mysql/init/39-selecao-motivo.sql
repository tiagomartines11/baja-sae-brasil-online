-- Why somebody got no place in a selection, as a code (BAJAAPP-176), for the
-- dev database.
--
-- Runs once, on the first boot of the mysql container, after 38. The same SQL
-- as PropelMigration_1800000000, which explains it, and records it as applied
-- so `propel migration:migrate` does not run it again.

SET NAMES utf8mb4;

USE baja_resultados;

ALTER TABLE `voluntario_selecao_candidato`
    ADD COLUMN `motivo_codigo` VARCHAR(20) NULL COMMENT 'why they got no place, to count people by it: Motor::PORQUES. Empty: selected, or a run from before this column' AFTER `motivo`;

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1800000000);
