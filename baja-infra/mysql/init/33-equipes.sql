-- Schools, campuses and permanent teams (BAJAAPP-13), for the dev database.
-- schema.xml explains the tables.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1799600000 (the tables) and PropelMigration_1799600100 (the
-- permission), and records both as applied so `propel migration:migrate` on a
-- fresh dev database does not run them again.
--
-- No school and no team is made here: they come from the import or from the
-- screens (docs/equipes.md).

USE baja_resultados;

-- >>> DDL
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
-- <<< DDL

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'equipe_permanente.manage' FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('equipe_permanente.manage'), 'source', 'PropelMigration_1799600100')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799600000),
  (NULL, 1799600100);
