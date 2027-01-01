<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * pessoa_foto_remocao.codigo_novo: HR may also put another photo in the place
 * of a person's (BAJAAPP-175, docs/voluntarios.md, "The photo"). The table
 * already has who did it, when, and the reason the person reads.
 *
 * Only adds a column that may be empty, so the code from before it goes on
 * working.
 *
 * Written by hand in Propel's format, like the ones before it. The same DDL
 * is in baja-infra/mysql/init/38-foto-trocada.sql for fresh dev databases.
 */
class PropelMigration_1799720000
{
    public $comment = 'pessoa_foto_remocao.codigo_novo: HR puts another photo in the place of a person\'s (BAJAAPP-175)';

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
ALTER TABLE `pessoa_foto_remocao`
    ADD COLUMN `codigo_novo` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'the photo HR put in its place (pessoa_foto.codigo). Empty: HR only removed it' AFTER `motivo`;
EOT];
    }

    /** A photo HR changed would then read as one it removed, so those rows go too. */
    public function getDownSQL(): array
    {
        return ['resultados' => <<<'EOT'
DELETE FROM `pessoa_foto_remocao` WHERE `codigo_novo` IS NOT NULL;

ALTER TABLE `pessoa_foto_remocao`
    DROP COLUMN `codigo_novo`;
EOT];
    }
}
