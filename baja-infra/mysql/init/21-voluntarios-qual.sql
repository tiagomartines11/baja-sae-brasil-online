-- "Outra atividade" says which (BAJAAPP-157), for fresh dev databases and CI:
-- the same SQL as PropelMigration_1798773000, which explains it, and records it
-- as applied.

SET NAMES utf8mb4;

USE baja_resultados;

ALTER TABLE `atividade_catalogo`
    ADD COLUMN `pede_qual` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'whoever says they did it also writes what it was: for "Outra atividade"' AFTER `nome`;

ALTER TABLE `voluntario_historico`
    ADD COLUMN `atividade_texto` VARCHAR(100) NULL COMMENT 'what it was, for an activity with pede_qual. Written by the person' AFTER `atividade_catalogo_id`;

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798773000);
