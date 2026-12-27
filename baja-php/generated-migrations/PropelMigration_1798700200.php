<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * A draft of the rules of a round can be discarded (BAJAAPP-131). The row
 * stays, because runs that tried the draft point at it.
 * docs/voluntarios.md explains it.
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/18-voluntarios-selecao.sql
 * for fresh dev databases.
 */
class PropelMigration_1798700200
{
    public $comment = 'Discarding a draft of the rules (BAJAAPP-131)';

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
ALTER TABLE `voluntario_regra_versao`
    ADD COLUMN `descartada_em` DATETIME NULL COMMENT 'a draft HR gave up on. It counts for nothing, and stays because runs may point at it' AFTER `publicada_por`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_regra_versao`
    DROP COLUMN `descartada_em`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
