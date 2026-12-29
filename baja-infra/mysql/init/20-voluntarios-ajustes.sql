-- What João asked for after the first test of the volunteers' pages
-- (BAJAAPP-141), for fresh dev databases and CI: the same SQL as
-- PropelMigration_1798770000 and PropelMigration_1798770100, which explain it,
-- and records both as applied. At the end, what setting up an event on screen
-- needs (BAJAAPP-134): PropelMigration_1798771000.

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

ALTER TABLE `voluntario_programa`
    ADD COLUMN `foto` VARCHAR(20) NULL COMMENT 'obrigatoria: needed to send the registration; opcional. Empty: not asked for' AFTER `regras_texto_id`;

CREATE TABLE IF NOT EXISTS `pessoa_foto` (
    `foto_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `armazem` VARCHAR(40) NOT NULL COMMENT 'the store the files are in, by its name in the server configuration (ARMAZENS)',
    `codigo` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'random, another one for each photo. The files are called after it',
    `bytes` INT NOT NULL COMMENT 'of the large and the small one together',
    `enviada_em` DATETIME NOT NULL,
    PRIMARY KEY (`foto_id`),
    UNIQUE KEY `pessoa_foto_pessoa_id_unique` (`pessoa_id`),
    UNIQUE KEY `pessoa_foto_codigo_unique` (`codigo`),
    CONSTRAINT `pessoa_foto_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Where the photo of a person is. The pictures are files, and never in the database.';

CREATE TABLE IF NOT EXISTS `pessoa_foto_remocao` (
    `remocao_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `motivo` VARCHAR(500) NOT NULL COMMENT 'written for the person, who reads it',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `trocada_em` DATETIME NULL COMMENT 'when the person sent another photo. Empty: they are still asked for one',
    PRIMARY KEY (`remocao_id`),
    KEY `pessoa_foto_remocao_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_foto_remocao_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_foto_remocao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_foto_remocao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Each photo that HR removed, and why.';

CREATE TABLE IF NOT EXISTS `voluntario_registro` (
    `registro_id` BIGINT NOT NULL AUTO_INCREMENT,
    `criado_em` DATETIME NOT NULL,
    `dentro_de_id` BIGINT NULL COMMENT 'the load of a file that made this change: the row that has the file',
    `quem` VARCHAR(12) NOT NULL COMMENT 'usuario: somebody of the staff, in autor_id; pessoa: the person in pessoa_id, on their own page; sistema: nobody, a command that runs by itself or was run without --autor; desconhecido: a page or a service forgot to say who, which is a mistake in the code',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `comando` VARCHAR(40) NULL COMMENT 'the command it was done with. Empty: a page',
    `acao` VARCHAR(40) NOT NULL COMMENT 'what about, and what happened: rodada.mudar',
    `alvo` VARCHAR(200) NULL COMMENT 'which one, by its codes, which never change',
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL,
    `pessoa_id` INT NULL COMMENT 'the person it is about, if any',
    `campos` JSON NOT NULL COMMENT 'each field that changed: entrou (it was empty), mudou or saiu',
    `antes` JSON NULL COMMENT 'the values before, only of settings: never what a person told us, nor a secret',
    `depois` JSON NULL,
    PRIMARY KEY (`registro_id`),
    KEY `voluntario_registro_criado_em_idx` (`criado_em`),
    KEY `voluntario_registro_dentro_de_id_idx` (`dentro_de_id`),
    KEY `voluntario_registro_autor_id_idx` (`autor_id`),
    KEY `voluntario_registro_programa_id_idx` (`programa_id`),
    KEY `voluntario_registro_pessoa_id_idx` (`pessoa_id`),
    CONSTRAINT `voluntario_registro_dentro_de_id` FOREIGN KEY (`dentro_de_id`) REFERENCES `voluntario_registro` (`registro_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_registro_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_registro_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_registro_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every change that has no history of its own. Rows are only added: MySQL refuses UPDATE (trigger). They go with the person, or after a period (Retencao).';

CREATE TRIGGER IF NOT EXISTS `voluntario_registro_no_update` BEFORE UPDATE ON `voluntario_registro`
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voluntario_registro is append-only: a row says what happened, and never changes (BAJAAPP-141)';

ALTER TABLE `voluntario_campanha`
    ADD COLUMN `evento_nome` VARCHAR(120) NULL COMMENT 'the event it is part of, as HR calls it: "Nacional 2028". Campaigns of one program with the same name are shown together. Empty: the ones of the same linked event are';

ALTER TABLE `voluntario_rodada`
    ADD COLUMN `copiada_de_id` INT NULL COMMENT 'the round this one was copied from: it says which prova or queue each activity had last time',
    ADD KEY `voluntario_rodada_copiada_de_id_idx` (`copiada_de_id`),
    ADD CONSTRAINT `voluntario_rodada_copiada_de_id` FOREIGN KEY (`copiada_de_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE SET NULL;

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798770000),
  (NULL, 1798770100),
  (NULL, 1798770200),
  (NULL, 1798771000);
