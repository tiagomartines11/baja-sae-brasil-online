<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * What HR writes to a person when it sends them their activities. It is kept
 * with the version it went with. Voluntario\EnviosAlocacao and
 * Voluntario\Alocacoes write it, and docs/voluntarios.md explains it
 * (BAJAAPP-119).
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/19-voluntarios-alocacao.sql
 * for fresh dev databases. Going down deletes the messages.
 */
class PropelMigration_1798770450
{
    public $comment = 'The message to a person, with their activities (BAJAAPP-119)';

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
ALTER TABLE `voluntario_alocacao_envio`
    ADD COLUMN `mensagem` VARCHAR(500) NULL COMMENT 'what HR wrote to the person with this version: on their page and in the e-mail. Not the reason of the change, which only HR reads' AFTER `impressao`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_alocacao_envio`
    DROP COLUMN `mensagem`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
