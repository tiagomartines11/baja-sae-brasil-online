<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * pessoa.outras_areas: the areas of expertise a person writes by hand, when
 * the list (area_atuacao) does not have theirs (BAJAAPP-173,
 * docs/voluntarios.md, "The profile, for every person").
 *
 * Only adds a column that may be empty, so the code from before it goes on
 * working. Nothing a person writes goes into area_atuacao.
 *
 * Written by hand in Propel's format, like the ones before it. The same DDL
 * is in baja-infra/mysql/init/37-pessoa-outras-areas.sql for fresh dev databases.
 */
class PropelMigration_1799710000
{
    public $comment = 'pessoa.outras_areas: areas of expertise in the person\'s own words (BAJAAPP-173)';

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
ALTER TABLE `pessoa`
    ADD COLUMN `outras_areas` VARCHAR(200) NULL COMMENT 'areas of expertise that are not in area_atuacao, as the person wrote them, separated by commas';
EOT];
    }

    /** Deletes what people wrote there. */
    public function getDownSQL(): array
    {
        return ['resultados' => <<<'EOT'
ALTER TABLE `pessoa`
    DROP COLUMN `outras_areas`;
EOT];
    }
}
