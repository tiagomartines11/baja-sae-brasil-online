<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The queues in the new app (BAJAAPP-149, docs/filas.md):
 *
 *   senha           InnoDB, one row per event, queue and number. The number
 *                   is given by Baja\Fila\QueueService, no longer by the table
 *   fila.versao     raised by every change of the queue
 *   fila_historico  who changed what, and when
 *   fila_aviso      the phone notifications, sent after the change is saved
 *
 * schema.xml explains each column. Written by hand in Propel's format.
 *
 * The old code CANNOT give numbers on the changed table, and the new code
 * does not work on the old one: change both together, with no queue open.
 *
 * `senha` changes in ONE statement, so it changes whole or not at all. It is
 * refused when a number belongs to an event that no longer exists;
 * docs/filas.md has the question to ask first.
 *
 * Going back keeps every number, also those given after the change, and the
 * old code goes on from the last one. fila_historico and fila_aviso stay, as
 * nothing in the old code looks at them; that is why they are created only
 * IF NOT EXISTS. FilaMigrationTest tries all of this.
 *
 * The same DDL is in baja-infra/mysql/init/30-filas.sql for fresh dev
 * databases.
 */
class PropelMigration_1799200000
{
    public $comment = 'senha to InnoDB, fila.versao, fila_historico and fila_aviso: the queues in the new app (BAJAAPP-149)';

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
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /**
     * Loses when each number was called and until when it waits, never a
     * number or its status. The foreign key goes in a statement of its own:
     * MySQL does not change the engine of a table that still has one.
     */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `senha` DROP FOREIGN KEY `senha_evento_id`;

ALTER TABLE `senha`
  DROP `chamada_em`,
  DROP `espera_ate`,
  DROP `aviso_vez_em`,
  DROP KEY `senha_carro`,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (`evento_id`,`fila_id`,`senha`,`equipe_id`),
  MODIFY `senha` int NOT NULL AUTO_INCREMENT,
  ENGINE=MyISAM;

ALTER TABLE `fila` DROP `versao`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
