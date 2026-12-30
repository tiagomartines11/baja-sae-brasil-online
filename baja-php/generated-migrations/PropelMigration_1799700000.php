<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * evento.teste: whether an event is only for trying things out (BAJAAPP-160,
 * docs/evento.md). schema.xml says what it changes.
 *
 * Every event of today starts as a real one. The ones that are tests are
 * marked once, by scripts/marcar-eventos-teste.php, from a list a person gives.
 *
 * Written by hand in Propel's format, like the ones before it. The same DDL
 * is in baja-infra/mysql/init/35-evento-teste.sql for fresh dev databases.
 */
class PropelMigration_1799700000
{
    public $comment = 'evento.teste: test events (BAJAAPP-160)';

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
ALTER TABLE `evento`

  ADD `teste` TINYINT(1) DEFAULT 0 NOT NULL AFTER `carga_horaria`;
EOT];
    }

    /** Forgets which events are tests: they would appear in the public lists again. */
    public function getDownSQL(): array
    {
        return ['resultados' => <<<'EOT'
ALTER TABLE `evento`

  DROP `teste`;
EOT];
    }
}
