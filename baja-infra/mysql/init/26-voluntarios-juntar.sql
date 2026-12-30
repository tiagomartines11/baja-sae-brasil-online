-- ============================================================
-- A pair of records that waits for the person (BAJAAPP-162). The same as
-- PropelMigration_1798775100.php in baja-php/generated-migrations; this file
-- is for fresh dev databases. Explained in docs/voluntarios.md.
-- ============================================================
SET NAMES utf8mb4;
USE baja_resultados;

ALTER TABLE `pessoa_duplicata`
    ADD COLUMN `espera_decisao` VARCHAR(20) NULL COMMENT 'mesma or mesma-cpf-errado: what HR decided, while the person has not confirmed it. Empty: nobody is waited for',
    ADD COLUMN `espera_fica_id` INT NULL COMMENT 'the record that stays',
    ADD COLUMN `espera_conta` INT NULL COMMENT 'forum user id of the account that has to open the link',
    ADD COLUMN `espera_por` INT NULL COMMENT 'who decided, empty when that login is deleted',
    ADD COLUMN `espera_em` DATETIME NULL,
    ADD KEY `pessoa_duplicata_espera_fica_id_idx` (`espera_fica_id`),
    ADD KEY `pessoa_duplicata_espera_conta_idx` (`espera_conta`),
    ADD KEY `pessoa_duplicata_espera_por_idx` (`espera_por`),
    ADD CONSTRAINT `pessoa_duplicata_espera_fica_id` FOREIGN KEY (`espera_fica_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    ADD CONSTRAINT `pessoa_duplicata_espera_por` FOREIGN KEY (`espera_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL;

-- Written down as applied, or `propel migration:migrate` would add the columns again and stop.
INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES (NULL, 1798775100);
