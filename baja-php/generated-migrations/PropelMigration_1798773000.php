<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * "Outra atividade" in somebody's experience says nothing by itself. An
 * activity of the catalogue may now ask "Qual?" (pede_qual), and the answer is
 * in the history (atividade_texto). docs/voluntarios.md explains it
 * (BAJAAPP-157).
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/21-voluntarios-qual.sql
 * for fresh dev databases. Going down deletes what people wrote.
 */
class PropelMigration_1798773000
{
    public $comment = '"Outra atividade" says which (BAJAAPP-157)';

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
ALTER TABLE `atividade_catalogo`
    ADD COLUMN `pede_qual` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'whoever says they did it also writes what it was: for "Outra atividade"' AFTER `nome`;

ALTER TABLE `voluntario_historico`
    ADD COLUMN `atividade_texto` VARCHAR(100) NULL COMMENT 'what it was, for an activity with pede_qual. Written by the person' AFTER `atividade_catalogo_id`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_historico`
    DROP COLUMN `atividade_texto`;

ALTER TABLE `atividade_catalogo`
    DROP COLUMN `pede_qual`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
