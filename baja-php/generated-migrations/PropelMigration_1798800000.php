<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Judges saving at the same time (BAJAAPP-136, docs/notas.md):
 *
 *   input.versao   how many times a person saved the car's score. A form
 *                  opened before somebody else's save is refused
 *   recalculo      provas whose points have to be worked out again
 *   nota_apagada   the version of a car whose score was deleted
 *
 * schema.xml explains each column. Written by hand in Propel's format.
 *
 * It only adds, so the code from before it keeps working on the changed
 * database. The new code does NOT work without it (every read of a score
 * names the new column): run the migration first, then change the code.
 *
 * MySQL 8 adds the column without copying the table (ALGORITHM=INSTANT).
 * It waits for the queries that are using `input` at that moment, so do
 * not run it while judges are saving.
 *
 * The same DDL is in baja-infra/mysql/init/20-notas.sql for fresh dev
 * databases.
 */
class PropelMigration_1798800000
{
    public $comment = 'input.versao, recalculo and nota_apagada: judges saving at the same time (BAJAAPP-136)';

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
ALTER TABLE `input` ADD `versao` int unsigned NOT NULL DEFAULT 0;

CREATE TABLE `recalculo` (
  `evento_id` char(4) NOT NULL,
  `prova_id` char(3) NOT NULL,
  `pedido` bigint NOT NULL DEFAULT 0,
  `feito` bigint NOT NULL DEFAULT 0,
  `pendente_desde` datetime DEFAULT NULL,
  `avisos` json DEFAULT NULL,
  PRIMARY KEY (`evento_id`,`prova_id`),
  CONSTRAINT `recalculo_prova` FOREIGN KEY (`evento_id`, `prova_id`) REFERENCES `prova` (`evento_id`, `prova_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE `nota_apagada` (
  `evento_id` char(4) NOT NULL,
  `prova_id` char(3) NOT NULL,
  `equipe_id` int NOT NULL,
  `versao` int unsigned NOT NULL,
  PRIMARY KEY (`evento_id`,`prova_id`,`equipe_id`),
  KEY `nota_apagada_equipe` (`evento_id`,`equipe_id`),
  CONSTRAINT `nota_apagada_prova` FOREIGN KEY (`evento_id`, `prova_id`) REFERENCES `prova` (`evento_id`, `prova_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `nota_apagada_equipe` FOREIGN KEY (`evento_id`, `equipe_id`) REFERENCES `equipe` (`evento_id`, `equipe_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /** Loses only the version numbers and the pending marks, never a score. */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `nota_apagada`;

DROP TABLE IF EXISTS `recalculo`;

ALTER TABLE `input` DROP `versao`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
