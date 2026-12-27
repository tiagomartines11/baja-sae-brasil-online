<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * One profile for every person ("Meu perfil"), and campaigns meant for some
 * people only (BAJAAPP-135). docs/voluntarios.md explains it, schema.xml every
 * column.
 *
 * It only adds: four tables, and columns in others. What people had answered
 * about their CPF is copied from voluntario_cadastro to pessoa, because it is
 * about the person and not about volunteering.
 *
 * Needs the tables of PropelMigration_1798600200. The same SQL is in
 * baja-infra/mysql/init/17-z-perfil.sql for fresh dev databases.
 *
 * Going down deletes what the new columns and tables have, the e-mail texts of
 * single campaigns and what was sent with them, and education of level "medio".
 */
class PropelMigration_1798650000
{
    public $comment = 'A profile for every person, and the audience of a campaign (BAJAAPP-135)';

    public function preUp(MigrationManager $manager)
    {
    }

    public function postUp(MigrationManager $manager)
    {
    }

    public function preDown(MigrationManager $manager)
    {
    }

    public function postDown(MigrationManager $manager)
    {
    }

    public function getUpSQL(): array
    {
        $connection_resultados = <<< 'EOT'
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
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `voluntario_campanha_excecao`;

DROP TABLE IF EXISTS `voluntario_historico_apontamento`;

DROP TABLE IF EXISTS `pessoa_nome_mudanca`;

DELETE e FROM `voluntario_email` e JOIN `voluntario_email_modelo` m USING (`modelo_id`) WHERE m.`codigo` = 'confirmar_email';

DELETE FROM `voluntario_email_modelo` WHERE `codigo` = 'confirmar_email';

ALTER TABLE `voluntario_email`
    DROP FOREIGN KEY `voluntario_email_pendente_id`,
    DROP INDEX `voluntario_email_pendente_id_idx`,
    DROP COLUMN `pendente_id`;

DROP TABLE IF EXISTS `pessoa_email_pendente`;

DELETE e FROM `voluntario_email` e JOIN `voluntario_email_modelo` m USING (`modelo_id`) WHERE m.`campanha_id` IS NOT NULL;

DELETE FROM `voluntario_email_modelo` WHERE `campanha_id` IS NOT NULL;

ALTER TABLE `voluntario_email_modelo`
    DROP FOREIGN KEY `voluntario_email_modelo_campanha_id`,
    DROP INDEX `voluntario_email_modelo_campanha_id_idx`,
    DROP INDEX `voluntario_email_modelo_programa_codigo_campanha_unique`,
    ADD UNIQUE KEY `voluntario_email_modelo_programa_codigo_unique` (`programa_id`, `codigo`),
    DROP COLUMN `campanha_id`;

ALTER TABLE `voluntario_inscricao`
    DROP COLUMN `equipes_confirmada_em`;

ALTER TABLE `voluntario_campanha`
    DROP COLUMN `publico`;

ALTER TABLE `voluntario_cadastro`
    DROP COLUMN `motivacao`,
    DROP COLUMN `nunca_participou_em`;

ALTER TABLE `voluntario_historico`
    DROP COLUMN `da_pessoa`;

DELETE FROM `pessoa_formacao` WHERE `nivel` = 'medio';

ALTER TABLE `pessoa_formacao`
    MODIFY `nivel` VARCHAR(20) NOT NULL COMMENT 'tecnico, graduacao, especializacao, mestrado or doutorado',
    MODIFY `ano_conclusao` SMALLINT NULL COMMENT 'year only: nobody is asked for the date',
    DROP COLUMN `confirmada_em`;

ALTER TABLE `pessoa`
    DROP COLUMN `camiseta`,
    DROP COLUMN `cpf_situacao`,
    DROP COLUMN `cpf_final`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
