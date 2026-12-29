<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * A demand line may ask for "Comitê": whoever has a seat in a committee of the
 * event's own program. It is not a rank, so it is not in the table of ranks.
 * docs/voluntarios.md explains it (BAJAAPP-119).
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/18-voluntarios-selecao.sql
 * for fresh dev databases.
 */
class PropelMigration_1798700300
{
    public $comment = 'Demand lines that ask for Comite (BAJAAPP-119)';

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
ALTER TABLE `voluntario_demanda`
    ADD COLUMN `pede_comite` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: asks for whoever is Comite at the event. Never together with a rank' AFTER `cargo_exato`,
    ADD CONSTRAINT `voluntario_demanda_check_2` CHECK (`pede_comite` = 0 OR `cargo_id` IS NULL);
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_demanda`
    DROP CHECK `voluntario_demanda_check_2`,
    DROP COLUMN `pede_comite`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
