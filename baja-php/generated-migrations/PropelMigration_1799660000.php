<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * push_aparelho.falhas and falha_desde: the messages in a row that did not
 * reach a device; recebeu_em: when it last got one. And an index for the last call of a queue (senha).
 *
 * Written by hand. It only adds, so the code before it may go on running, and
 * may come back after it. The new code needs it: run it first.
 *
 * The same SQL is in baja-infra/mysql/init/36-notificacoes-falhas.sql for
 * fresh dev databases.
 *
 * Tests: tests/Push/Db/FailuresMigrationTest.php (there and back).
 */
class PropelMigration_1799660000
{
    public $comment = 'failures of a phone, and the index of the last call of a queue (BAJAAPP-167)';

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
ALTER TABLE `push_aparelho`
  ADD `falhas` SMALLINT UNSIGNED DEFAULT 0 NOT NULL,
  ADD `falha_desde` BIGINT NULL,
  ADD `recebeu_em` BIGINT NULL;

ALTER TABLE `senha`
  ADD KEY `senha_chamada` (`evento_id`, `fila_id`, `chamada_em`);
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `senha`
  DROP KEY `senha_chamada`;

ALTER TABLE `push_aparelho`
  DROP `falhas`,
  DROP `falha_desde`,
  DROP `recebeu_em`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
