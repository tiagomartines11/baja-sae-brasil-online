<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * voluntario_selecao_candidato.motivo_codigo: why somebody got no place, as a
 * code, so that the page "Seleção" can count people by it (BAJAAPP-176,
 * docs/voluntarios.md). The words stay in "motivo", as they were.
 *
 * Only adds a column that may be empty, so the code from before it goes on
 * working. Runs from before it stay empty: the page says "motivo não
 * registrado".
 *
 * Written by hand in Propel's format, like the ones before it. The same DDL
 * is in baja-infra/mysql/init/39-selecao-motivo.sql for fresh dev databases.
 */
class PropelMigration_1800000000
{
    public $comment = 'voluntario_selecao_candidato.motivo_codigo: why somebody got no place, as a code (BAJAAPP-176)';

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
        return ['resultados' => <<<'EOT'
ALTER TABLE `voluntario_selecao_candidato`
    ADD COLUMN `motivo_codigo` VARCHAR(20) NULL COMMENT 'why they got no place, to count people by it: Motor::PORQUES. Empty: selected, or a run from before this column' AFTER `motivo`;
EOT];
    }

    public function getDownSQL(): array
    {
        return ['resultados' => <<<'EOT'
ALTER TABLE `voluntario_selecao_candidato`
    DROP COLUMN `motivo_codigo`;
EOT];
    }
}
