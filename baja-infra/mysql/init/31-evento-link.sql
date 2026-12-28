-- The links of each event's page (BAJAAPP-148), for the dev database:
-- evento_link. schema.xml explains it.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1799300000, and records that migration as applied so
-- `propel migration:migrate` on a fresh dev database does not run it again.
--
-- It stays empty: scripts/importar-links-dos-menus.php puts in the links that
-- are in the events' menus.

USE baja_resultados;

-- >>> DDL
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
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799300000);
