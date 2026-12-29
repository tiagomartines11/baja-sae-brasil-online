<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Schools, campuses and permanent teams (BAJAAPP-13, docs/equipes.md):
 *
 *   instituicao         a school, shared by every program
 *   campus              where it teaches; every school has at least one
 *   equipe_permanente   a team that comes back year after year, in one program
 *   equipe_historico    who changed any of them, and each car's link, when
 *   equipe.equipe_permanente_id   the permanent team that brought this car
 *
 * schema.xml explains each column. Written by hand in Propel's format.
 *
 * It only adds, and the old code works on the changed tables, so this runs
 * BEFORE the new code. Going back deletes every team and every link; the cars
 * themselves stay as they were. EquipesMigrationTest tries both ways.
 *
 * The same DDL is in baja-infra/mysql/init/33-equipes.sql for fresh dev
 * databases.
 */
class PropelMigration_1799600000
{
    public $comment = 'instituicao, campus, equipe_permanente, equipe_historico, equipe.equipe_permanente_id: permanent teams (BAJAAPP-13)';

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
CREATE TABLE IF NOT EXISTS `instituicao` (
  `instituicao_id` int unsigned NOT NULL AUTO_INCREMENT,
  `nome` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL,
  `nome_curto` varchar(100) DEFAULT NULL,
  `sigla` varchar(20) DEFAULT NULL,
  `site` varchar(500) DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`instituicao_id`),
  UNIQUE KEY `instituicao_nome` (`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `campus` (
  `campus_id` int unsigned NOT NULL AUTO_INCREMENT,
  `instituicao_id` int unsigned NOT NULL,
  `nome` varchar(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL,
  `nome_curto` varchar(100) DEFAULT NULL,
  `cidade` varchar(100) DEFAULT NULL,
  `estado` char(2) DEFAULT NULL,
  `pais` char(2) NOT NULL DEFAULT 'BR',
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`campus_id`),
  UNIQUE KEY `campus_nome` (`instituicao_id`,`nome`),
  CONSTRAINT `campus_instituicao` FOREIGN KEY (`instituicao_id`) REFERENCES `instituicao` (`instituicao_id`) ON DELETE RESTRICT,
  CONSTRAINT `campus_estado` CHECK (`pais` = 'BR' OR `estado` IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `equipe_permanente` (
  `equipe_permanente_id` int unsigned NOT NULL AUTO_INCREMENT,
  `programa_id` varchar(16) CHARACTER SET latin1 NOT NULL,
  `campus_id` int unsigned NOT NULL,
  `nome` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL,
  `nome_curto` varchar(100) DEFAULT NULL,
  `ano_fundacao` smallint unsigned DEFAULT NULL,
  `texto` varchar(1000) DEFAULT NULL,
  `site` varchar(500) DEFAULT NULL,
  `redes` json DEFAULT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`equipe_permanente_id`),
  UNIQUE KEY `equipe_permanente_nome` (`programa_id`,`campus_id`,`nome`),
  KEY `equipe_permanente_campus` (`campus_id`),
  CONSTRAINT `equipe_permanente_programa` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `equipe_permanente_campus_id` FOREIGN KEY (`campus_id`) REFERENCES `campus` (`campus_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `equipe_historico` (
  `historico_id` int unsigned NOT NULL AUTO_INCREMENT,
  `tipo` varchar(12) CHARACTER SET ascii NOT NULL,
  `registro_id` varchar(12) CHARACTER SET ascii NOT NULL,
  `equipe_permanente_id` int unsigned DEFAULT NULL,
  `acao` varchar(12) CHARACTER SET ascii NOT NULL,
  `user` varchar(255) NOT NULL,
  `quando` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `motivo` varchar(500) DEFAULT NULL,
  `antes` json DEFAULT NULL,
  `depois` json DEFAULT NULL,
  PRIMARY KEY (`historico_id`),
  KEY `equipe_historico_registro` (`tipo`,`registro_id`,`historico_id`),
  KEY `equipe_historico_equipe` (`equipe_permanente_id`,`historico_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `equipe`
  ADD `equipe_permanente_id` int unsigned DEFAULT NULL,
  ADD KEY `equipe_permanente_idx` (`equipe_permanente_id`),
  ADD CONSTRAINT `equipe_da_permanente` FOREIGN KEY (`equipe_permanente_id`) REFERENCES `equipe_permanente` (`equipe_permanente_id`) ON DELETE RESTRICT;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `equipe`
  DROP FOREIGN KEY `equipe_da_permanente`,
  DROP KEY `equipe_permanente_idx`,
  DROP `equipe_permanente_id`;

DROP TABLE IF EXISTS `equipe_historico`;

DROP TABLE IF EXISTS `equipe_permanente`;

DROP TABLE IF EXISTS `campus`;

DROP TABLE IF EXISTS `instituicao`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
