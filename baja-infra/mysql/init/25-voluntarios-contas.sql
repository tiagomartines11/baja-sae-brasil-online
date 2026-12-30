-- ============================================================
-- People and their forum accounts (BAJAAPP-162). The same as
-- PropelMigration_1798775000.php in baja-php/generated-migrations; this file
-- is for fresh dev databases. Explained in docs/voluntarios.md.
-- ============================================================
SET NAMES utf8mb4;
USE baja_resultados;

ALTER TABLE `voluntario_atividade_lider`
    ADD COLUMN `grant_id` BIGINT NULL COMMENT 'the role this appointment gave, in user_role: taking the lead away ends this one, whoever has an account today. Empty: they had no account',
    ADD KEY `voluntario_atividade_lider_grant_id_idx` (`grant_id`),
    ADD CONSTRAINT `voluntario_atividade_lider_grant_id` FOREIGN KEY (`grant_id`) REFERENCES `user_role` (`grant_id`) ON DELETE SET NULL;

ALTER TABLE `pessoa_email`
    ADD COLUMN `trazido_por_conta` INT NULL COMMENT 'forum user id of the account that brought this address. Empty: it was on file in another way';

ALTER TABLE `pessoa_conta_mudanca`
    MODIFY COLUMN `acao` VARCHAR(12) NOT NULL COMMENT 'conectada, desconectada, or separada: this account never connects to this record again',
    ADD COLUMN `email_antes_id` INT NULL COMMENT 'which address was the main one before this account, in pessoa_email. It may not exist any more';

CREATE TABLE IF NOT EXISTS `pessoa_email_correcao` (
    `correcao_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `email_antigo` VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL COMMENT 'the address there was, which is told that it was changed. Empty: the record had none',
    `motivo` VARCHAR(500) NOT NULL COMMENT 'only HR reads it',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`correcao_id`),
    KEY `pessoa_email_correcao_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_email_correcao_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_email_correcao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_email_correcao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Each time HR corrected the address of a record that has no forum account.';

-- Written down as applied, or `propel migration:migrate` would add the columns again and stop.
INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES (NULL, 1798775000);
