-- ============================================================
-- Only a CPF that HR checked is of one person (BAJAAPP-162). The same as
-- PropelMigration_1798775200.php in baja-php/generated-migrations; this file
-- is for fresh dev databases. Explained in docs/voluntarios.md.
-- ============================================================
SET NAMES utf8mb4;
USE baja_resultados;

ALTER TABLE `pessoa_documento`
    ADD COLUMN `conferido` TINYINT(1) NULL COMMENT '1: HR compared a document with it. Empty: only typed, and others may have typed the same. Never 0, so that the unique key is only about the checked ones',
    ADD UNIQUE KEY `pessoa_documento_conferido_unique` (`cpf_indice`, `conferido`),
    DROP KEY `pessoa_documento_cpf_indice_unique`;

UPDATE `pessoa_documento` d JOIN (
        WITH RECURSIVE dono AS (
            SELECT `pessoa_id`, `pessoa_id` AS raiz FROM `pessoa` WHERE `unida_a_id` IS NULL
            UNION ALL SELECT p.`pessoa_id`, o.raiz FROM `pessoa` p JOIN dono o ON p.`unida_a_id` = o.`pessoa_id`
        )
        SELECT DISTINCT x.`pessoa_id` FROM `pessoa_documento` x JOIN dono a ON a.`pessoa_id` = x.`pessoa_id` JOIN dono b ON b.raiz = a.raiz JOIN `pessoa` c ON c.`pessoa_id` = b.`pessoa_id`
        WHERE c.`identidade_conferida_em` IS NOT NULL AND c.`identidade_indice` = x.`cpf_indice`
    ) conferidos ON conferidos.`pessoa_id` = d.`pessoa_id`
    SET d.`conferido` = 1;

-- Until today a number that somebody else had typed was not kept, checked or not. These people are asked for it again.
UPDATE `pessoa` SET `cpf_situacao` = 'de_novo', `cpf_final` = NULL WHERE `cpf_situacao` = 'em_conflito';

-- Written down as applied, or `propel migration:migrate` would add the column again and stop.
INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES (NULL, 1798775200);
