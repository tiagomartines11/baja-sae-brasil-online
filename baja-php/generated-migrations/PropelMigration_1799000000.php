<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The history of the configs of provas, resultados and menus (BAJAAPP-35,
 * docs/configuracao.md): who changed what, when and why. schema.xml explains
 * each column. Written by hand in Propel's format.
 *
 * It only adds, and today's pages neither read nor write it.
 *
 * The same DDL is in baja-infra/mysql/init/22-config-historico.sql for fresh
 * dev databases.
 */
class PropelMigration_1799000000
{
    public $comment = 'config_historico: who changed each config, when and why (BAJAAPP-35)';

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
CREATE TABLE `config_historico` (
  `historico_id` int unsigned NOT NULL AUTO_INCREMENT,
  `evento_id` char(4) NOT NULL,
  `tipo` varchar(10) NOT NULL,
  `config_id` varchar(8) NOT NULL DEFAULT '',
  `acao` varchar(10) NOT NULL,
  `user` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL,
  `quando` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `motivo` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL,
  `origem` varchar(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL,
  `antes` json DEFAULT NULL,
  `depois` json NOT NULL,
  `versao_antes` char(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `versao_depois` char(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`historico_id`),
  KEY `config_historico_config` (`evento_id`,`tipo`,`config_id`,`historico_id`),
  CONSTRAINT `config_historico_evento` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /** Loses the history. The configs themselves are not touched. */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `config_historico`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
