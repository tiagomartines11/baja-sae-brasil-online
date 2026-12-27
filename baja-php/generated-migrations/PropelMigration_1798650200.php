<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The rank an import asks HR to look at (BAJAAPP-135). "Comitê" in an old
 * spreadsheet is not a rank, so that person waits for HR with the rank the
 * mapping file suggests. docs/voluntarios.md explains it.
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/17-z-perfil.sql for
 * fresh dev databases.
 */
class PropelMigration_1798650200
{
    public $comment = 'The rank an import asks HR to look at (BAJAAPP-135)';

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
ALTER TABLE `voluntario_cadastro`
    ADD COLUMN `cargo_sugerido_id` INT NULL COMMENT 'the rank an import asks HR to look at. Empty: the first rank for their education is suggested' AFTER `nunca_participou_em`,
    ADD KEY `voluntario_cadastro_cargo_sugerido_id_idx` (`cargo_sugerido_id`),
    ADD CONSTRAINT `voluntario_cadastro_cargo_sugerido_id` FOREIGN KEY (`cargo_sugerido_id`) REFERENCES `cargo` (`cargo_id`) ON DELETE SET NULL;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_cadastro`
    DROP FOREIGN KEY `voluntario_cadastro_cargo_sugerido_id`,
    DROP KEY `voluntario_cadastro_cargo_sugerido_id_idx`,
    DROP COLUMN `cargo_sugerido_id`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
