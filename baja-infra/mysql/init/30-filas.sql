-- The queues in the new app (BAJAAPP-149), for the dev database: `senha` in
-- InnoDB, fila.versao, fila_historico and fila_aviso. schema.xml explains them.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1799200000, and records that migration as applied so
-- `propel migration:migrate` on a fresh dev database does not run it again.

USE baja_resultados;

-- >>> DDL
ALTER TABLE `fila` ADD `versao` int unsigned NOT NULL DEFAULT 0;

ALTER TABLE `senha`
  MODIFY `senha` int NOT NULL,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (`evento_id`,`fila_id`,`senha`),
  ADD KEY `senha_carro` (`evento_id`,`fila_id`,`equipe_id`,`status`),
  ADD `chamada_em` bigint DEFAULT NULL,
  ADD `espera_ate` bigint DEFAULT NULL,
  ADD `aviso_vez_em` bigint DEFAULT NULL,
  ADD CONSTRAINT `senha_evento_id` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  ENGINE=InnoDB;

UPDATE `senha` SET `chamada_em` = `ts_status` WHERE `status` IN (1, 2, 3);

UPDATE `senha` JOIN `fila` USING (`evento_id`, `fila_id`)
   SET `senha`.`espera_ate` = `senha`.`ts_status` + `fila`.`tempo_espera` * 1000
 WHERE `senha`.`status` = 2;

CREATE TABLE IF NOT EXISTS `fila_historico` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `evento_id` char(4) NOT NULL,
  `fila_id` int NOT NULL,
  `senha` int DEFAULT NULL,
  `equipe_id` int DEFAULT NULL,
  `quando` bigint NOT NULL,
  `user_id` int DEFAULT NULL,
  `usuario` varchar(45) DEFAULT NULL,
  `acao` varchar(20) NOT NULL,
  `de` tinyint DEFAULT NULL,
  `para` tinyint DEFAULT NULL,
  `detalhes` json DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fila_historico_senha` (`evento_id`,`fila_id`,`senha`),
  CONSTRAINT `fila_historico_evento` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE IF NOT EXISTS `fila_aviso` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `evento_id` char(4) NOT NULL,
  `fila_id` int NOT NULL,
  `senha` int NOT NULL,
  `equipe_id` int NOT NULL,
  `tipo` varchar(10) NOT NULL,
  `titulo` varchar(120) CHARACTER SET utf8mb4 NOT NULL,
  `texto` varchar(400) CHARACTER SET utf8mb4 NOT NULL,
  `criado_em` bigint NOT NULL,
  `estado` varchar(12) NOT NULL DEFAULT 'pendente',
  `terminado_em` bigint DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fila_aviso_fila` (`evento_id`,`fila_id`,`estado`),
  CONSTRAINT `fila_aviso_evento` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799200000);
