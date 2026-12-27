-- The profile of every person, and the audience of a campaign (BAJAAPP-135), for
-- fresh dev databases and CI: the same SQL as PropelMigration_1798650000,
-- PropelMigration_1798650100 and PropelMigration_1798650200, which explain it,
-- and records them as applied. The "z" puts it after
-- 17-voluntarios-cadastro.sql, which it changes.

SET NAMES utf8mb4;

USE baja_resultados;

ALTER TABLE `pessoa`
    ADD COLUMN `camiseta` VARCHAR(8) NULL COMMENT 'shirt size',
    ADD COLUMN `cpf_situacao` VARCHAR(12) NULL COMMENT 'what they said about the CPF: informado, nao_tem, em_conflito (it is on another record) or nao_guardado (the key was missing)',
    ADD COLUMN `cpf_final` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'only for em_conflito: the last digits, so that the person sees it masked like any other and learns nothing';

UPDATE `pessoa` p JOIN `voluntario_cadastro` c USING (`pessoa_id`) SET p.`cpf_situacao` = c.`cpf_situacao` WHERE c.`cpf_situacao` IS NOT NULL;

ALTER TABLE `pessoa_formacao`
    MODIFY `nivel` VARCHAR(20) NOT NULL COMMENT 'medio, tecnico, graduacao, especializacao, mestrado or doutorado',
    MODIFY `ano_conclusao` SMALLINT NULL COMMENT 'year only: nobody is asked for the date. When not finished yet, the year they expect to',
    ADD COLUMN `confirmada_em` DATETIME NULL COMMENT 'when the person last said that it is right. Empty: only an import said so';

ALTER TABLE `voluntario_historico`
    ADD COLUMN `da_pessoa` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'the person wrote it on their own page: they may correct or remove it';

ALTER TABLE `voluntario_cadastro`
    ADD COLUMN `motivacao` VARCHAR(1000) NULL COMMENT 'why they want to take part. Optional, and only asked of who has no history',
    ADD COLUMN `nunca_participou_em` DATETIME NULL COMMENT 'when they ticked "Nunca participei". Counts only while there is nothing on record';

ALTER TABLE `voluntario_campanha`
    ADD COLUMN `publico` VARCHAR(12) NOT NULL DEFAULT 'todos' COMMENT 'who it is for: todos, nao_formados (no finished degree, studying or not) or formados (a finished degree)';

ALTER TABLE `voluntario_inscricao`
    ADD COLUMN `equipes_confirmada_em` DATETIME NULL COMMENT 'when they looked at their answer about teams in this sign-up, and kept or changed it';

ALTER TABLE `voluntario_email_modelo`
    ADD COLUMN `campanha_id` INT NULL COMMENT 'the text of this campaign only. Empty: the one of the program',
    DROP INDEX `voluntario_email_modelo_programa_codigo_unique`,
    ADD UNIQUE KEY `voluntario_email_modelo_programa_codigo_campanha_unique` (`programa_id`, `codigo`, (COALESCE(`campanha_id`, 0))),
    ADD KEY `voluntario_email_modelo_campanha_id_idx` (`campanha_id`),
    ADD CONSTRAINT `voluntario_email_modelo_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE CASCADE;

CREATE TABLE IF NOT EXISTS `pessoa_email_pendente` (
    `pendente_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `email` VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'lower case, as in pessoa_email',
    `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'SHA-256 of the random token of the link: the token itself is only in the e-mail. Empty until it is sent',
    `expira_em` DATETIME NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`pendente_id`),
    UNIQUE KEY `pessoa_email_pendente_pessoa_email_unique` (`pessoa_id`, `email`),
    UNIQUE KEY `pessoa_email_pendente_token_hash_unique` (`token_hash`),
    CONSTRAINT `pessoa_email_pendente_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Addresses somebody typed and has not proved yet. Apart from pessoa_email on purpose: an address there connects a forum account, so one that nobody proved must never be in it.';

ALTER TABLE `voluntario_email`
    ADD COLUMN `pendente_id` INT NULL COMMENT 'for the link that proves an address: the address is there',
    ADD KEY `voluntario_email_pendente_id_idx` (`pendente_id`),
    ADD CONSTRAINT `voluntario_email_pendente_id` FOREIGN KEY (`pendente_id`) REFERENCES `pessoa_email_pendente` (`pendente_id`) ON DELETE CASCADE;

CREATE TABLE IF NOT EXISTS `pessoa_nome_mudanca` (
    `mudanca_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `nome_antes` VARCHAR(200) NOT NULL,
    `nome_depois` VARCHAR(200) NOT NULL,
    `criado_em` DATETIME NOT NULL,
    `decidido_em` DATETIME NULL COMMENT 'empty: it waits for HR',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    PRIMARY KEY (`mudanca_id`),
    KEY `pessoa_nome_mudanca_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_nome_mudanca_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_nome_mudanca_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_nome_mudanca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A name the person changed after their identity was checked. The check stays until HR looks at it.';

CREATE TABLE IF NOT EXISTS `voluntario_historico_apontamento` (
    `apontamento_id` INT NOT NULL AUTO_INCREMENT,
    `historico_id` BIGINT NOT NULL COMMENT 'the fact the person says is wrong',
    `texto` VARCHAR(500) NOT NULL COMMENT 'in their words',
    `criado_em` DATETIME NOT NULL,
    `respondido_em` DATETIME NULL COMMENT 'empty: it waits for HR',
    `corrigido` TINYINT(1) NULL COMMENT 'what HR did: 1 corrected the fact, 0 it is right as it is',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    PRIMARY KEY (`apontamento_id`),
    KEY `voluntario_historico_apontamento_historico_id_idx` (`historico_id`),
    KEY `voluntario_historico_apontamento_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_historico_apontamento_historico_id` FOREIGN KEY (`historico_id`) REFERENCES `voluntario_historico` (`historico_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_historico_apontamento_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='"This is wrong", said by the person about something we recorded. It changes nothing by itself: HR corrects the fact, or not.';

CREATE TABLE IF NOT EXISTS `voluntario_campanha_excecao` (
    `campanha_id` INT NOT NULL,
    `pessoa_id` INT NOT NULL,
    `motivo` VARCHAR(500) NOT NULL COMMENT 'for HR only',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`campanha_id`, `pessoa_id`),
    KEY `voluntario_campanha_excecao_pessoa_id_idx` (`pessoa_id`),
    KEY `voluntario_campanha_excecao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_campanha_excecao_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_campanha_excecao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_campanha_excecao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='HR let this person sign up to a campaign that is not for them.';

DELETE FROM `voluntario_envio` WHERE `cadastro_id` IS NOT NULL;

ALTER TABLE `voluntario_envio`
    DROP CHECK `voluntario_envio_check_1`,
    DROP FOREIGN KEY `voluntario_envio_cadastro_id`,
    DROP KEY `voluntario_envio_cadastro_id_idx`,
    DROP COLUMN `cadastro_id`,
    MODIFY `inscricao_id` INT NOT NULL,
    COMMENT='One filled in form: the sign-up, or the questions of an item.';

ALTER TABLE `voluntario_programa`
    DROP FOREIGN KEY `voluntario_programa_formulario_id`,
    DROP KEY `voluntario_programa_formulario_id_idx`,
    DROP COLUMN `formulario_id`,
    MODIFY `privacidade_texto_id` INT NULL COMMENT 'the privacy notice shown with the profile and the sign-up';

ALTER TABLE `voluntario_cadastro`
    DROP COLUMN `cpf_situacao`,
    MODIFY `enviado_em` DATETIME NULL COMMENT 'when the person last asked. Empty: only an import put them here';

ALTER TABLE `voluntario_cadastro`
    ADD COLUMN `cargo_sugerido_id` INT NULL COMMENT 'the rank an import asks HR to look at. Empty: the first rank for their education is suggested' AFTER `nunca_participou_em`,
    ADD KEY `voluntario_cadastro_cargo_sugerido_id_idx` (`cargo_sugerido_id`),
    ADD CONSTRAINT `voluntario_cadastro_cargo_sugerido_id` FOREIGN KEY (`cargo_sugerido_id`) REFERENCES `cargo` (`cargo_id`) ON DELETE SET NULL;

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798650000),
  (NULL, 1798650100),
  (NULL, 1798650200);
