<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Somebody works in one place in the morning, and HR moves them at noon. What
 * they did in the morning stays with them: from when until when they worked
 * there. Voluntario\Alocacao\Plano writes it, and docs/voluntarios.md explains
 * it (BAJAAPP-119).
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/19-voluntarios-alocacao.sql
 * for fresh dev databases. Going down deletes the hours people worked in a place
 * they left during the day.
 */
class PropelMigration_1798770400
{
    public $comment = 'Hours worked in a place somebody left during the day (BAJAAPP-119)';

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
ALTER TABLE `voluntario_alocacao`
    ADD COLUMN `trabalhou_de` DATETIME NULL COMMENT 'HR took them off this place after they worked there for a while: from when. Empty: they never did',
    ADD COLUMN `trabalhou_ate` DATETIME NULL COMMENT 'until when they worked there. On the same day, their next place is only from then on',
    ADD CONSTRAINT `voluntario_alocacao_check_1` CHECK ((`trabalhou_de` IS NULL) = (`trabalhou_ate` IS NULL) AND (`trabalhou_ate` IS NULL OR (`trabalhou_de` < `trabalhou_ate` AND `encerrada_em` IS NOT NULL)));
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_alocacao`
    DROP CHECK `voluntario_alocacao_check_1`,
    DROP COLUMN `trabalhou_ate`,
    DROP COLUMN `trabalhou_de`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
