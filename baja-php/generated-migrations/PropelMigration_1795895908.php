<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Written by hand, like PropelMigration_1795895907, for the reason
 * PropelMigration_1787507406 records: the dev database has drifted from
 * schema.xml in ways that predate this branch, and `migration:diff` emits
 * all of it.
 *
 * Adds certificado_requerimento.funcao (BAJAAPP-104, addendum 3): what a
 * person reporting a missing certificate did at the event. schema.xml
 * explains the column; Baja\Certificado\Requerimento\FuncaoInformada
 * owns the list of answers.
 *
 * No row is changed. The column is NULL for every existing report, which is
 * the truth: nobody was asked.
 *
 * Data object containing the SQL and PHP code to migrate the database
 * up to version 1795895908.
 */
class PropelMigration_1795895908{
    /**
     * @var string
     */
    public $comment = 'certificado_requerimento.funcao: what the person did at the event, for a missing certificate (BAJAAPP-104)';

    /**
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @return null|false|void
     */
    public function preUp(MigrationManager $manager)
    {
        // add the pre-migration code here
    }

    /**
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @return null|false|void
     */
    public function postUp(MigrationManager $manager)
    {
        // add the post-migration code here
    }

    /**
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @return null|false|void
     */
    public function preDown(MigrationManager $manager)
    {
        // add the pre-migration code here
    }

    /**
     * @param \Propel\Generator\Manager\MigrationManager $manager
     *
     * @return null|false|void
     */
    public function postDown(MigrationManager $manager)
    {
        // add the post-migration code here
    }

    /**
     * Get the SQL statements for the Up migration
     *
     * @return array list of the SQL strings to execute for the Up migration
     *               the keys being the datasources
     */
    public function getUpSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `certificado_requerimento`
    ADD COLUMN `funcao` VARCHAR(45) NULL AFTER `respondido_em`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /**
     * Get the SQL statements for the Down migration
     *
     * Drops what the people reporting missing certificates said they did at
     * the event. The reports stay.
     *
     * @return array list of the SQL strings to execute for the Down migration
     *               the keys being the datasources
     */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `certificado_requerimento`
    DROP COLUMN `funcao`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

}
