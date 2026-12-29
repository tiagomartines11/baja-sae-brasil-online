-- Saves already accepted from the app (BAJAAPP-136), for the dev database:
-- nota_envio. schema.xml explains it.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1798900000, and records that migration as applied so
-- `propel migration:migrate` on a fresh dev database does not run it again.

USE baja_resultados;

-- >>> DDL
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
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798900000);
