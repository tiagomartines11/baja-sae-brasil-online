-- Who turned off the e-mail about changes of the allocation (BAJAAPP-174), for
-- the dev database.
--
-- Runs once, on the first boot of the mysql container, after 38. The same SQL
-- as PropelMigration_1799900000, which explains it, and records it as applied
-- so `propel migration:migrate` does not run it again.

SET NAMES utf8mb4;

USE baja_resultados;

CREATE TABLE IF NOT EXISTS `voluntario_aviso_desligado` (
    `campanha_id` INT NOT NULL,
    `pessoa_id` INT NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`campanha_id`, `pessoa_id`),
    KEY `voluntario_aviso_desligado_pessoa_id_idx` (`pessoa_id`),
    CONSTRAINT `voluntario_aviso_desligado_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_aviso_desligado_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who turned off the e-mail about changes of the allocation, in this campaign. No row: it is on.';

ALTER TABLE `voluntario_atividade`
    MODIFY COLUMN `mostrar_ao_voluntario` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0: the sign-up form does not offer it. Whoever works there reads its name all the same';

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799900000);
