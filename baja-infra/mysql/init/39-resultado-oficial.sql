-- The official results of ended events (BAJAAPP-160), for the dev database.
-- schema.xml explains the tables. They start empty.
--
-- Runs once, on the first boot of the mysql container, after 38. The same SQL
-- as PropelMigration_1799800000, which it records as applied so that
-- `propel migration:migrate` does not run it again.

USE baja_resultados;

-- >>> DDL
CREATE TABLE `resultado_oficial` (
  `oficial_id` int unsigned NOT NULL AUTO_INCREMENT,
  `evento_id` char(4) CHARACTER SET latin1 NOT NULL,
  `versao` smallint unsigned NOT NULL,
  `tipo` varchar(12) NOT NULL,
  `motivo` varchar(500) DEFAULT NULL,
  `usuario` varchar(255) NOT NULL,
  `criado_em_ms` bigint NOT NULL,
  `origem` varchar(60) NOT NULL,
  `codigo_versao` varchar(60) DEFAULT NULL,
  `motor_formulas` varchar(10) DEFAULT NULL,
  `avisos` mediumtext,
  `assinatura` char(64) CHARACTER SET ascii NOT NULL,
  PRIMARY KEY (`oficial_id`),
  UNIQUE KEY `resultado_oficial_versao` (`evento_id`,`versao`),
  CONSTRAINT `resultado_oficial_evento` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `resultado_oficial_item` (
  `oficial_id` int unsigned NOT NULL,
  `tipo` varchar(12) NOT NULL,
  `item_id` varchar(8) CHARACTER SET latin1 NOT NULL,
  `nome` varchar(120) NOT NULL DEFAULT '',
  `formato` smallint unsigned NOT NULL,
  `corpo` mediumtext NOT NULL,
  `sha256` char(64) CHARACTER SET ascii NOT NULL,
  PRIMARY KEY (`oficial_id`,`tipo`,`item_id`),
  CONSTRAINT `resultado_oficial_item_versao` FOREIGN KEY (`oficial_id`) REFERENCES `resultado_oficial` (`oficial_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `resultado_oficial_linha` (
  `oficial_id` int unsigned NOT NULL,
  `resultado_id` char(8) CHARACTER SET latin1 NOT NULL,
  `linha` smallint unsigned NOT NULL,
  `evento_id` char(4) CHARACTER SET latin1 NOT NULL,
  `equipe_id` int NOT NULL,
  `posicao` smallint unsigned DEFAULT NULL,
  `valor` double DEFAULT NULL,
  PRIMARY KEY (`oficial_id`,`resultado_id`,`linha`),
  KEY `resultado_oficial_linha_carro` (`evento_id`,`equipe_id`),
  CONSTRAINT `resultado_oficial_linha_versao` FOREIGN KEY (`oficial_id`) REFERENCES `resultado_oficial` (`oficial_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799800000);
