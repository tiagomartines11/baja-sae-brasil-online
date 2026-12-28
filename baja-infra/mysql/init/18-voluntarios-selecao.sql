-- Volunteers, stage 3 (BAJAAPP-119), for the dev database.
--
-- Runs once, on the first boot of the mysql container, after 17. The same SQL
-- as PropelMigration_1798700000 (tables) and _1798700100 (permission and role), which
-- explain it, and records both as applied.

SET NAMES utf8mb4;

USE baja_resultados;

CREATE TABLE IF NOT EXISTS `voluntario_rodada_mudanca` (
    `mudanca_id` BIGINT NOT NULL AUTO_INCREMENT,
    `rodada_id` INT NOT NULL,
    `campo` VARCHAR(30) NOT NULL COMMENT 'horas, limite_pessoas or aprovacoes_necessarias',
    `de` VARCHAR(40) NULL COMMENT 'empty: it was not set',
    `para` VARCHAR(40) NULL COMMENT 'empty: it was cleared',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`mudanca_id`),
    KEY `voluntario_rodada_mudanca_rodada_id_idx` (`rodada_id`),
    KEY `voluntario_rodada_mudanca_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_rodada_mudanca_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_rodada_mudanca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every change HR makes to the settings of a round the selection reads: normal hours of a day, limit of people, approvals needed.';

CREATE TABLE IF NOT EXISTS `voluntario_demanda` (
    `demanda_id` INT NOT NULL AUTO_INCREMENT,
    `rodada_id` INT NOT NULL,
    `recurso` VARCHAR(12) NOT NULL DEFAULT 'pessoa' COMMENT 'only pessoa today. Leaves room for equipment',
    `dia` DATE NULL COMMENT 'empty in a round of reports',
    `inicio` DATETIME NULL COMMENT 'own hours of this line. Empty: the normal day of the round, whatever it is now',
    `fim` DATETIME NULL COMMENT 'may be on the next day',
    `tipo` VARCHAR(8) NOT NULL DEFAULT 'pedida' COMMENT 'pedida: the demand. padrao: the default activity of the day. mao: one extra place HR made for one person',
    `quantidade` SMALLINT NULL COMMENT 'empty only for a default activity without a maximum',
    `cargo_id` INT NULL COMMENT 'the rank needed. Empty: any',
    `cargo_exato` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: that rank only. 0: that one or higher',
    `pede_comite` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: asks for whoever is Comite at the event. Never together with a rank',
    `tipo_credencial_id` INT NULL COMMENT 'the credential needed. Empty: none',
    `nota` VARCHAR(200) NULL,
    `estado` VARCHAR(10) NOT NULL DEFAULT 'aberta' COMMENT 'aberta or fechada (no longer needed)',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`demanda_id`),
    KEY `voluntario_demanda_rodada_dia_idx` (`rodada_id`, `dia`),
    KEY `voluntario_demanda_cargo_id_idx` (`cargo_id`),
    KEY `voluntario_demanda_tipo_credencial_id_idx` (`tipo_credencial_id`),
    KEY `voluntario_demanda_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_demanda_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_demanda_cargo_id` FOREIGN KEY (`cargo_id`) REFERENCES `cargo` (`cargo_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_demanda_tipo_credencial_id` FOREIGN KEY (`tipo_credencial_id`) REFERENCES `tipo_credencial` (`tipo_credencial_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_demanda_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_demanda_check_1` CHECK ((`inicio` IS NULL) = (`fim` IS NULL)),
    CONSTRAINT `voluntario_demanda_check_2` CHECK (`pede_comite` = 0 OR `cargo_id` IS NULL),
    CONSTRAINT `voluntario_demanda_check_3` CHECK (`quantidade` IS NOT NULL OR `tipo` = 'padrao')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What a round needs: one line is one persons job for one day, times how many. A person has at most one line a day.';

CREATE TABLE IF NOT EXISTS `voluntario_demanda_atividade` (
    `demanda_id` INT NOT NULL,
    `ordem` SMALLINT NOT NULL,
    `atividade_id` INT NOT NULL,
    PRIMARY KEY (`demanda_id`, `ordem`),
    UNIQUE KEY `voluntario_demanda_atividade_demanda_atividade_unique` (`demanda_id`, `atividade_id`),
    KEY `voluntario_demanda_atividade_atividade_id_idx` (`atividade_id`),
    CONSTRAINT `voluntario_demanda_atividade_demanda_id` FOREIGN KEY (`demanda_id`) REFERENCES `voluntario_demanda` (`demanda_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_demanda_atividade_atividade_id` FOREIGN KEY (`atividade_id`) REFERENCES `voluntario_atividade` (`atividade_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The activities of a line, in the order they are done: one job may be FIN, then DIN, then SPP.';

CREATE TABLE IF NOT EXISTS `voluntario_demanda_mudanca` (
    `mudanca_id` BIGINT NOT NULL AUTO_INCREMENT,
    `demanda_id` INT NOT NULL,
    `antes` TEXT NULL COMMENT 'JSON. Empty: the line was created',
    `depois` TEXT NOT NULL COMMENT 'JSON',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`mudanca_id`),
    KEY `voluntario_demanda_mudanca_demanda_id_idx` (`demanda_id`),
    KEY `voluntario_demanda_mudanca_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_demanda_mudanca_demanda_id` FOREIGN KEY (`demanda_id`) REFERENCES `voluntario_demanda` (`demanda_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_demanda_mudanca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every change of a line: how it was, how it is, who and when.';

CREATE TABLE IF NOT EXISTS `voluntario_regra_versao` (
    `versao_id` INT NOT NULL AUTO_INCREMENT,
    `rodada_id` INT NOT NULL,
    `numero` SMALLINT NOT NULL,
    `definicao` TEXT NOT NULL COMMENT 'JSON, see Baja\Voluntario\Selecao\DefinicaoRegras',
    `publicada_em` DATETIME NULL COMMENT 'empty: still a draft',
    `publicada_por` INT NULL,
    `descartada_em` DATETIME NULL COMMENT 'a draft HR gave up on. It counts for nothing, and stays because runs may point at it',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `atualizado_em` DATETIME NOT NULL,
    PRIMARY KEY (`versao_id`),
    UNIQUE KEY `voluntario_regra_versao_rodada_numero_unique` (`rodada_id`, `numero`),
    KEY `voluntario_regra_versao_publicada_por_idx` (`publicada_por`),
    KEY `voluntario_regra_versao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_regra_versao_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_regra_versao_publicada_por` FOREIGN KEY (`publicada_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_regra_versao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The rules of a round, as data. A published version never changes: another wording is another version.';

CREATE TABLE IF NOT EXISTS `voluntario_pedido_chefe` (
    `pedido_id` INT NOT NULL AUTO_INCREMENT,
    `rodada_id` INT NOT NULL,
    `pessoa_id` INT NOT NULL,
    `solicitante` VARCHAR(120) NOT NULL COMMENT 'who asked, in words',
    `motivo` VARCHAR(500) NOT NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `retirado_em` DATETIME NULL,
    PRIMARY KEY (`pedido_id`),
    KEY `voluntario_pedido_chefe_rodada_pessoa_idx` (`rodada_id`, `pessoa_id`),
    KEY `voluntario_pedido_chefe_pessoa_id_idx` (`pessoa_id`),
    KEY `voluntario_pedido_chefe_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_pedido_chefe_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_pedido_chefe_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_pedido_chefe_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A head judge asks for a person. Only breaks ties, and only so many count.';

CREATE TABLE IF NOT EXISTS `voluntario_selecao` (
    `selecao_id` INT NOT NULL AUTO_INCREMENT,
    `rodada_id` INT NOT NULL,
    `estado` VARCHAR(12) NOT NULL COMMENT 'proposta, aprovada or substituida (another run took its place)',
    `algoritmo` SMALLINT NOT NULL COMMENT 'version of the code that decides. Only the same version promises the same result',
    `semente` VARCHAR(32) NOT NULL COMMENT 'of the draw',
    `regra_versao_id` INT NOT NULL,
    `configuracao` MEDIUMTEXT NOT NULL COMMENT 'JSON: the round, its hours, the demand and the rules, as they were',
    `configuracao_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `entrada_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'of everything the run read, people included',
    `resultado_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'changes when a person changes the proposal, and then earlier approvals no longer count',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `aprovada_em` DATETIME NULL COMMENT 'when it had all the approvals and took effect',
    PRIMARY KEY (`selecao_id`),
    KEY `voluntario_selecao_rodada_estado_idx` (`rodada_id`, `estado`),
    KEY `voluntario_selecao_regra_versao_id_idx` (`regra_versao_id`),
    KEY `voluntario_selecao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_selecao_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_selecao_regra_versao_id` FOREIGN KEY (`regra_versao_id`) REFERENCES `voluntario_regra_versao` (`versao_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_selecao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One run of the selection. The copies it worked with are here and in voluntario_selecao_candidato, so the same run can be done again.';

CREATE TABLE IF NOT EXISTS `voluntario_selecao_candidato` (
    `selecao_id` INT NOT NULL,
    `candidatura_id` INT NOT NULL,
    `dados` MEDIUMTEXT NOT NULL COMMENT 'JSON: the facts the rules read, days, preferences. No name and no contact',
    `resultado` VARCHAR(20) NOT NULL COMMENT 'selecionado, lista_de_espera, nao_elegivel or decidir (a person has to)',
    `ordem` INT NULL COMMENT 'place among the selected, or in the waitlist',
    `faixa` SMALLINT NULL COMMENT 'which priority, 1 being the first. Empty: none',
    `reservado` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'took one of the places kept for newcomers',
    `motivo` VARCHAR(1000) NOT NULL COMMENT 'in Portuguese, for HR',
    `explicacao` VARCHAR(500) NULL COMMENT 'what the person may read when a published rule keeps them out',
    `lugares` TEXT NULL COMMENT 'JSON: the lines they are counted on',
    PRIMARY KEY (`selecao_id`, `candidatura_id`),
    KEY `voluntario_selecao_candidato_selecao_resultado_ordem_idx` (`selecao_id`, `resultado`, `ordem`),
    KEY `voluntario_selecao_candidato_candidatura_id_idx` (`candidatura_id`),
    CONSTRAINT `voluntario_selecao_candidato_selecao_id` FOREIGN KEY (`selecao_id`) REFERENCES `voluntario_selecao` (`selecao_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_selecao_candidato_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A person in a run: what was known about them, and what came out. Goes with the person.';

CREATE TABLE IF NOT EXISTS `voluntario_selecao_alteracao` (
    `alteracao_id` INT NOT NULL AUTO_INCREMENT,
    `selecao_id` INT NOT NULL,
    `candidatura_id` INT NOT NULL,
    `decisao` VARCHAR(15) NOT NULL COMMENT 'selecionar, concorrer, espera or nao_elegivel',
    `regra` SMALLINT NULL COMMENT 'for nao_elegivel: which published rule, 1 being the first',
    `motivo` VARCHAR(500) NOT NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `desfeita_em` DATETIME NULL,
    PRIMARY KEY (`alteracao_id`),
    KEY `voluntario_selecao_alteracao_selecao_candidatura_idx` (`selecao_id`, `candidatura_id`),
    KEY `voluntario_selecao_alteracao_candidatura_id_idx` (`candidatura_id`),
    KEY `voluntario_selecao_alteracao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_selecao_alteracao_selecao_id` FOREIGN KEY (`selecao_id`) REFERENCES `voluntario_selecao` (`selecao_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_selecao_alteracao_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_selecao_alteracao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What a person changed in a proposal, always with a reason. A new run takes them along.';

CREATE TABLE IF NOT EXISTS `voluntario_selecao_aprovacao` (
    `aprovacao_id` INT NOT NULL AUTO_INCREMENT,
    `selecao_id` INT NOT NULL,
    `resultado_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'the approval counts only while the result is this one',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`aprovacao_id`),
    KEY `voluntario_selecao_aprovacao_selecao_id_idx` (`selecao_id`),
    KEY `voluntario_selecao_aprovacao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_selecao_aprovacao_selecao_id` FOREIGN KEY (`selecao_id`) REFERENCES `voluntario_selecao` (`selecao_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_selecao_aprovacao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who approved which result.';

CREATE TABLE IF NOT EXISTS `voluntario_alocacao` (
    `alocacao_id` INT NOT NULL AUTO_INCREMENT,
    `candidatura_id` INT NOT NULL,
    `demanda_id` INT NOT NULL,
    `origem` VARCHAR(12) NOT NULL COMMENT 'selecao, or chamada (from the waitlist)',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `encerrada_em` DATETIME NULL COMMENT 'they left, or were moved. Empty: it counts',
    PRIMARY KEY (`alocacao_id`),
    KEY `voluntario_alocacao_demanda_encerrada_em_idx` (`demanda_id`, `encerrada_em`),
    KEY `voluntario_alocacao_candidatura_id_idx` (`candidatura_id`),
    KEY `voluntario_alocacao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_alocacao_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_alocacao_demanda_id` FOREIGN KEY (`demanda_id`) REFERENCES `voluntario_demanda` (`demanda_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_alocacao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The line a selected person is counted on. Provisional: the allocation of stage 4 goes on from here.';

ALTER TABLE `voluntario_rodada`
    ADD COLUMN `dia_comeca` TIME NULL COMMENT 'the normal day: a demand line without hours means these. Set by HR, there is no default',
    ADD COLUMN `dia_termina` TIME NULL COMMENT 'the normal day ends. Empty with dia_comeca: not set yet';

ALTER TABLE `voluntario_item`
    ADD COLUMN `dias_para_chamados` SMALLINT NULL COMMENT 'somebody called from the waitlist has at least this many days, even after the deadline';

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('activity_leader', 'Líder de atividade', 'Demanda de voluntários de uma atividade e das que ficam abaixo dela, e quem foi alocado nelas.', 0, 'atividade');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.demand' FROM `role` WHERE `code` IN ('platform_admin', 'program_manager', 'volunteer_manager', 'volunteer_hr', 'activity_leader');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'role.grant' FROM `role` WHERE `code` IN ('volunteer_hr');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.demand'), 'source', 'PropelMigration_1798700100')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager', 'volunteer_manager');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.demand', 'role.grant'), 'source', 'PropelMigration_1798700100')
FROM `role` WHERE `code` IN ('volunteer_hr');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798700100')
FROM `role` WHERE `code` IN ('activity_leader');

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798700000),
  (NULL, 1798700100),
  (NULL, 1798700200),
  (NULL, 1798700300),
  (NULL, 1798770300);
