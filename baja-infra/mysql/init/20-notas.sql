-- Judges saving at the same time (BAJAAPP-136), for the dev database:
-- input.versao, recalculo and nota_apagada. schema.xml explains them.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1798800000, and records that migration as applied so
-- `propel migration:migrate` on a fresh dev database does not run it again.

USE baja_resultados;

-- >>> DDL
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
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798800000);
