-- The history of the configs (BAJAAPP-35), for the dev database:
-- config_historico. schema.xml explains it.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1799000000, and records that migration as applied so
-- `propel migration:migrate` on a fresh dev database does not run it again.

USE baja_resultados;

-- >>> DDL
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
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799000000);
