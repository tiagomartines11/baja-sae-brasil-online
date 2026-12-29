-- Our own phone notifications (BAJAAPP-153), for the dev database.
-- schema.xml explains the tables.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1799400000, and records that migration as applied so
-- `propel migration:migrate` on a fresh dev database does not run it again.

USE baja_resultados;

-- >>> DDL
CREATE TABLE IF NOT EXISTS `push_aparelho` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `programa_id` varchar(16) NOT NULL,
  `endereco_hash` binary(32) NOT NULL,
  `endereco` varchar(1000) NOT NULL,
  `p256dh` varchar(100) NOT NULL,
  `auth` varchar(40) NOT NULL,
  `servico` varchar(10) NOT NULL,
  `par` char(16) NOT NULL,
  `criado_em` bigint NOT NULL,
  `visto_em` bigint NOT NULL,
  `de_verdade` tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `push_aparelho_endereco` (`endereco_hash`),
  KEY `push_aparelho_visto` (`visto_em`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE IF NOT EXISTS `push_segue` (
  `evento_id` char(4) NOT NULL,
  `equipe_id` int NOT NULL,
  `aparelho_id` bigint NOT NULL,
  PRIMARY KEY (`evento_id`,`equipe_id`,`aparelho_id`),
  KEY `push_segue_aparelho` (`aparelho_id`),
  CONSTRAINT `push_segue_evento` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `push_segue_aparelho_id` FOREIGN KEY (`aparelho_id`) REFERENCES `push_aparelho` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE IF NOT EXISTS `push_mensagem` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `programa_id` varchar(16) NOT NULL,
  `evento_id` char(4) DEFAULT NULL,
  `tipo` varchar(10) NOT NULL,
  `prioridade` tinyint NOT NULL,
  `equipes` json DEFAULT NULL,
  `aparelho_id` bigint DEFAULT NULL,
  `titulo` varchar(120) CHARACTER SET utf8mb4 NOT NULL,
  `texto` varchar(400) CHARACTER SET utf8mb4 NOT NULL,
  `link` varchar(500) CHARACTER SET utf8mb4 NOT NULL,
  `autor` varchar(255) CHARACTER SET utf8mb4 DEFAULT NULL,
  `pedido` char(36) DEFAULT NULL,
  `criada_em` bigint NOT NULL,
  `vale_ate` bigint NOT NULL,
  `estado` varchar(10) NOT NULL DEFAULT 'nova',
  `terminada_em` bigint DEFAULT NULL,
  `modo` varchar(8) DEFAULT NULL,
  `aparelhos` int NOT NULL DEFAULT 0,
  `entregues` int NOT NULL DEFAULT 0,
  `capturados` int NOT NULL DEFAULT 0,
  `outro_par` int NOT NULL DEFAULT 0,
  `removidos` int NOT NULL DEFAULT 0,
  `falharam` int NOT NULL DEFAULT 0,
  `descartados` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `push_mensagem_pedido` (`pedido`),
  KEY `push_mensagem_estado` (`estado`,`prioridade`,`id`),
  KEY `push_mensagem_evento` (`evento_id`,`id`),
  KEY `push_mensagem_criada` (`criada_em`),
  CONSTRAINT `push_mensagem_evento_id` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE IF NOT EXISTS `push_envio` (
  `mensagem_id` bigint NOT NULL,
  `aparelho_id` bigint NOT NULL,
  `prioridade` tinyint NOT NULL,
  `servico` varchar(10) NOT NULL,
  `proxima_em` bigint NOT NULL,
  `tentativas` tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`mensagem_id`,`aparelho_id`),
  KEY `push_envio_proxima` (`prioridade`,`proxima_em`),
  KEY `push_envio_aparelho` (`aparelho_id`),
  CONSTRAINT `push_envio_mensagem_id` FOREIGN KEY (`mensagem_id`) REFERENCES `push_mensagem` (`id`) ON DELETE CASCADE,
  CONSTRAINT `push_envio_aparelho_id` FOREIGN KEY (`aparelho_id`) REFERENCES `push_aparelho` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

CREATE TABLE IF NOT EXISTS `push_processo` (
  `nome` varchar(10) NOT NULL,
  `visto_em` bigint NOT NULL,
  PRIMARY KEY (`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

ALTER TABLE `fila_aviso` ADD `mensagem_id` bigint DEFAULT NULL;
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799400000);
