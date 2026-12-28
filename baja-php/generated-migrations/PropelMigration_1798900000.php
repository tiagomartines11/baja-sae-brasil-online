<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Judges' saves already accepted from the app (BAJAAPP-136, docs/notas.md):
 * the table nota_envio, so that a save sent twice counts once. schema.xml
 * explains each column. Written by hand in Propel's format.
 *
 * It only adds, and today's pages do not use it: only the app's API does.
 *
 * The same DDL is in baja-infra/mysql/init/21-notas-envio.sql for fresh dev
 * databases.
 */
class PropelMigration_1798900000
{
    public $comment = 'nota_envio: a judge\'s save sent twice counts once (BAJAAPP-136)';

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
CREATE TABLE `nota_envio` (
  `envio_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `user` varchar(45) NOT NULL,
  `evento_id` char(4) NOT NULL,
  `prova_id` char(3) NOT NULL,
  `equipe_id` int NOT NULL,
  `resultado` varchar(10) NOT NULL,
  `versao` int unsigned NOT NULL,
  `criado_em` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`envio_id`),
  KEY `nota_envio_criado_em` (`criado_em`),
  KEY `nota_envio_prova` (`evento_id`,`prova_id`),
  CONSTRAINT `nota_envio_prova` FOREIGN KEY (`evento_id`, `prova_id`) REFERENCES `prova` (`evento_id`, `prova_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /** Loses only the memory of what was already sent, never a score. */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `nota_envio`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
