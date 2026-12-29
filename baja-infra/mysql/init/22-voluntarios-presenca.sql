-- Volunteers, who came to work (BAJAAPP-154), for the dev database.
--
-- Runs once, on the first boot of the mysql container, after 20. The same SQL
-- as PropelMigration_1798772000, which explains it, and records it as applied.

SET NAMES utf8mb4;

USE baja_resultados;

CREATE TABLE IF NOT EXISTS `voluntario_presenca` (
    `candidatura_id` INT NOT NULL,
    `atividade_id` INT NOT NULL,
    `dia` DATE NOT NULL COMMENT 'the day of the work, also when it went on after midnight',
    `marca` VARCHAR(8) NOT NULL COMMENT 'veio, parte (only part of the day) or faltou. No row: nobody checked, which is not faltou',
    `autor_id` INT NULL COMMENT 'who marked it, or changed it last',
    `marcado_em` DATETIME NOT NULL,
    PRIMARY KEY (`candidatura_id`, `atividade_id`, `dia`),
    KEY `voluntario_presenca_atividade_id_idx` (`atividade_id`, `dia`),
    KEY `voluntario_presenca_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_presenca_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_presenca_atividade_id` FOREIGN KEY (`atividade_id`) REFERENCES `voluntario_atividade` (`atividade_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_presenca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_presenca_check_1` CHECK (`marca` IN ('veio', 'parte', 'faltou'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who came, by person, activity and day, as whoever leads the activity or HR marked it. A mark stays when the allocation changes. Each change is in voluntario_registro.';

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798772000);
