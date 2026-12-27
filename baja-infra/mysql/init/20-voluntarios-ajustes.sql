-- What João asked for after the first test of the volunteers' pages
-- (BAJAAPP-141), for fresh dev databases and CI: the same SQL as
-- PropelMigration_1798770000, which explains it, and records it as applied.

SET NAMES utf8mb4;

USE baja_resultados;

ALTER TABLE `pessoa_relacao_equipe`
    MODIFY `texto` VARCHAR(2000) NULL COMMENT 'empty for a "não"',
    ADD COLUMN `tem_vinculo` TINYINT(1) NULL COMMENT 'what they chose: yes or no. Empty: an answer in words only, from before there was a choice' AFTER `programa_id`,
    ADD COLUMN `precisa_avaliar` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'HR has to decide about it. Not for a "não", unless it took the place of another answer' AFTER `texto`,
    ADD CONSTRAINT `pessoa_relacao_equipe_check_1` CHECK ((`tem_vinculo` <=> 0) = (`texto` IS NULL)),
    ADD CONSTRAINT `pessoa_relacao_equipe_check_2` CHECK (`precisa_avaliar` = 1 OR `tem_vinculo` <=> 0),
    COMMENT='What a person answered when asked about relations with teams. One row for each answer, so that what HR decided always belongs to what they read. Nothing reads the text by itself: while its row has no pessoa_relacao_avaliacao and precisa_avaliar is 1, it waits for HR.';

CREATE TABLE IF NOT EXISTS `curso` (
    `curso_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(120) NOT NULL,
    `siglas` VARCHAR(200) NULL COMMENT 'other ways to look for it, separated by commas',
    `ordem` INT NOT NULL DEFAULT 0,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`curso_id`),
    UNIQUE KEY `curso_programa_codigo_unique` (`programa_id`, `codigo`),
    CONSTRAINT `curso_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Courses to suggest while somebody writes their education. Only suggestions: any other text is accepted.';

ALTER TABLE `pessoa_formacao`
    ADD COLUMN `curso_codigo` VARCHAR(40) NULL COMMENT 'the code of the list the course came from (curso.codigo). Empty: it is in no list' AFTER `curso`,
    ADD COLUMN `escola_codigo` VARCHAR(120) NULL COMMENT 'the same for the school. For now the list is the schools of the teams, and the code is made from the name' AFTER `escola`;

ALTER TABLE `voluntario_rodada`
    ADD COLUMN `evento_vinculado_em` DATETIME NULL COMMENT 'when evento_id was last set. Empty: before this was written down' AFTER `evento_id`,
    ADD COLUMN `evento_vinculado_por` INT NULL COMMENT 'who set it, empty when that login is deleted' AFTER `evento_vinculado_em`,
    ADD KEY `voluntario_rodada_evento_vinculado_por_idx` (`evento_vinculado_por`),
    ADD CONSTRAINT `voluntario_rodada_evento_vinculado_por` FOREIGN KEY (`evento_vinculado_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL;

ALTER TABLE `voluntario_programa`
    ADD COLUMN `regras_texto_id` INT NULL COMMENT 'the rules for volunteers, shown at sign-up. Empty: none' AFTER `privacidade_texto_id`,
    ADD KEY `voluntario_programa_regras_texto_id_idx` (`regras_texto_id`),
    ADD CONSTRAINT `voluntario_programa_regras_texto_id` FOREIGN KEY (`regras_texto_id`) REFERENCES `voluntario_texto` (`texto_id`) ON DELETE RESTRICT;

ALTER TABLE `voluntario_texto`
    MODIFY `endereco` VARCHAR(500) NULL COMMENT 'where the text is published, or where to read more',
    DROP CHECK `voluntario_texto_check_1`,
    ADD CONSTRAINT `voluntario_texto_check_1` CHECK (`endereco` IS NOT NULL OR `corpo` IS NOT NULL);

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798770000);
