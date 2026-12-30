<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Two records of one person (BAJAAPP-162): a pair remembers what HR decided
 * while the person has not confirmed it yet.
 *
 * It only adds columns. The same is in
 * baja-infra/mysql/init/26-voluntarios-juntar.sql for fresh dev databases.
 * docs/voluntarios.md explains it.
 */
class PropelMigration_1798775100
{
    public $comment = 'A pair of records that waits for the person (BAJAAPP-162)';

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
ALTER TABLE `pessoa_duplicata`
    ADD COLUMN `espera_decisao` VARCHAR(20) NULL COMMENT 'mesma or mesma-cpf-errado: what HR decided, while the person has not confirmed it. Empty: nobody is waited for',
    ADD COLUMN `espera_fica_id` INT NULL COMMENT 'the record that stays',
    ADD COLUMN `espera_conta` INT NULL COMMENT 'forum user id of the account that has to open the link',
    ADD COLUMN `espera_por` INT NULL COMMENT 'who decided, empty when that login is deleted',
    ADD COLUMN `espera_em` DATETIME NULL,
    ADD KEY `pessoa_duplicata_espera_fica_id_idx` (`espera_fica_id`),
    ADD KEY `pessoa_duplicata_espera_conta_idx` (`espera_conta`),
    ADD KEY `pessoa_duplicata_espera_por_idx` (`espera_por`),
    ADD CONSTRAINT `pessoa_duplicata_espera_fica_id` FOREIGN KEY (`espera_fica_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    ADD CONSTRAINT `pessoa_duplicata_espera_por` FOREIGN KEY (`espera_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `pessoa_duplicata`
    DROP FOREIGN KEY `pessoa_duplicata_espera_fica_id`,
    DROP FOREIGN KEY `pessoa_duplicata_espera_por`,
    DROP KEY `pessoa_duplicata_espera_fica_id_idx`,
    DROP KEY `pessoa_duplicata_espera_conta_idx`,
    DROP KEY `pessoa_duplicata_espera_por_idx`,
    DROP COLUMN `espera_decisao`,
    DROP COLUMN `espera_fica_id`,
    DROP COLUMN `espera_conta`,
    DROP COLUMN `espera_por`,
    DROP COLUMN `espera_em`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
