<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * A CPF that was only typed may be on two records, and one that HR checked
 * may not (BAJAAPP-162).
 *
 * It adds a column and changes a key. The ones checked until today are
 * marked. The same is in baja-infra/mysql/init/27-voluntarios-cpf.sql for
 * fresh dev databases. docs/voluntarios.md explains it.
 */
class PropelMigration_1798775200
{
    public $comment = 'Only a CPF that HR checked is of one person (BAJAAPP-162)';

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
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /** MySQL refuses it while two people have the same number. The code from before works with the new table, so it may stay. */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `pessoa_documento`
    ADD UNIQUE KEY `pessoa_documento_cpf_indice_unique` (`cpf_indice`),
    DROP KEY `pessoa_documento_conferido_unique`,
    DROP COLUMN `conferido`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
