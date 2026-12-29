<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Our own phone notifications (BAJAAPP-153, docs/notificacoes.md):
 *
 *   push_aparelho   a browser that turned notifications on
 *   push_segue      what each one follows: an event, or a team in an event
 *   push_mensagem   every message: the queue to send, and then the history
 *   push_envio      one row for each message and device still to be sent
 *   push_processo   when each of the worker's processes was last alive
 *   fila_aviso.mensagem_id   the message that carries a queue's notice
 *
 * schema.xml explains each column. Written by hand in Propel's format.
 *
 * The old code works on the changed tables, so this runs BEFORE the new code.
 * Going back deletes everybody's subscriptions: they turn notifications on
 * again. PushMigrationTest tries both ways.
 *
 * The same DDL is in baja-infra/mysql/init/32-notificacoes.sql for fresh dev
 * databases.
 */
class PropelMigration_1799400000
{
    public $comment = 'push_aparelho, push_segue, push_mensagem, push_envio, push_processo: our own notifications (BAJAAPP-153)';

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
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `fila_aviso` DROP `mensagem_id`;

DROP TABLE IF EXISTS `push_envio`;

DROP TABLE IF EXISTS `push_segue`;

DROP TABLE IF EXISTS `push_mensagem`;

DROP TABLE IF EXISTS `push_aparelho`;

DROP TABLE IF EXISTS `push_processo`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
