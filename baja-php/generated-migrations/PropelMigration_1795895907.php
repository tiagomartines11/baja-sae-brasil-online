<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Written by hand, like PropelMigration_1793747906, for the reason
 * PropelMigration_1787507406 records: the dev database has drifted from
 * schema.xml in ways that predate this branch, and `migration:diff` emits
 * all of it. The CREATE TABLE is `propel sql:build`'s, unchanged.
 *
 * Adds certificado_lote_correcao (BAJAAPP-104): the CPFs an operator
 * corrected on the batch review screen, kept with the batch so juiz/lote.php
 * can say what was typed in by hand, over what, by whom and when.
 * schema.xml explains the columns; Baja\Certificado\Insercao\Gravador
 * writes the rows, inside the same transaction as the batch.
 *
 * No existing row is changed. IF NOT EXISTS so that running this on a
 * server where the table was created by hand is harmless.
 *
 * Data object containing the SQL and PHP code to migrate the database
 * up to version 1795895907.
 */
class PropelMigration_1795895907{
    /**
     * @var string
     */
    public $comment = 'certificado_lote_correcao: CPFs corrected on the batch review screen (BAJAAPP-104)';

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
CREATE TABLE IF NOT EXISTS `certificado_lote_correcao`
(
    `correcao_id` INTEGER NOT NULL AUTO_INCREMENT,
    `lote_id` CHAR(22) CHARACTER SET 'ascii' COLLATE 'ascii_bin' NOT NULL,
    `documento_original` VARCHAR(64) NOT NULL,
    `cpf_corrigido` CHAR(11) CHARACTER SET 'ascii' NOT NULL,
    `linhas` TEXT NOT NULL,
    `criado_por` INTEGER,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`correcao_id`),
    INDEX `certificado_lote_correcao_lote_id_idx` (`lote_id`),
    INDEX `certificado_lote_correcao_criado_por_idx` (`criado_por`),
    CONSTRAINT `certificado_lote_correcao_criado_por`
        FOREIGN KEY (`criado_por`)
        REFERENCES `user` (`user_id`)
        ON UPDATE CASCADE
        ON DELETE SET NULL
) ENGINE=InnoDB CHARACTER SET='utf8mb4' COLLATE='utf8mb4_unicode_ci';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /**
     * Get the SQL statements for the Down migration
     *
     * Drops every reply staff wrote through the status page. The reports
     * stay, with their status and internal note.
     *
     * @return array list of the SQL strings to execute for the Down migration
     *               the keys being the datasources
     */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `certificado_lote_correcao`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

}
