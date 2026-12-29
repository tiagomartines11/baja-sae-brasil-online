<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The links of each event's page (BAJAAPP-148, docs/evento.md): the regulation,
 * the bulletins and so on. schema.xml explains each column. Written by hand in
 * Propel's format.
 *
 * It only adds. The links that are in the menus today are put in by
 * scripts/importar-links-dos-menus.php.
 *
 * The same DDL is in baja-infra/mysql/init/31-evento-link.sql for fresh dev
 * databases.
 */
class PropelMigration_1799300000
{
    public $comment = 'evento_link: the links of the page of each event (BAJAAPP-148)';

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
CREATE TABLE `evento_link` (
  `link_id` int unsigned NOT NULL AUTO_INCREMENT,
  `evento_id` char(4) NOT NULL,
  `secao` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `ordem` smallint unsigned NOT NULL,
  `tipo` varchar(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'link',
  `nome` varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL,
  `endereco` varchar(2000) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `visivel` tinyint(1) NOT NULL DEFAULT 1,
  `copiado_de` char(4) DEFAULT NULL,
  PRIMARY KEY (`link_id`),
  KEY `evento_link_ordem` (`evento_id`,`ordem`),
  CONSTRAINT `evento_link_evento` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /** Loses the links. Their history stays in config_historico. */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `evento_link`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
