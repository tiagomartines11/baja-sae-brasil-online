-- Volunteers, stage 4 (BAJAAPP-119), for the dev database.
--
-- Runs once, on the first boot of the mysql container, after 18. The same SQL
-- as PropelMigration_1798750000, _1798750100, _1798770400, _1798770450,
-- _1798770500 and _1798770600, which explain it, and records them as applied.

SET NAMES utf8mb4;

USE baja_resultados;

CREATE TABLE IF NOT EXISTS `voluntario_alocacao_envio` (
    `envio_id` INT NOT NULL AUTO_INCREMENT,
    `candidatura_id` INT NOT NULL,
    `numero` SMALLINT NOT NULL COMMENT '1 is the first one sent to this person',
    `conteudo` TEXT NOT NULL COMMENT 'JSON: days, hours and activities. An empty list: they were told that they have none for now',
    `impressao` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'fingerprint of conteudo without the names, to see whether anything changed since',
    `autor_id` INT NULL COMMENT 'who sent it',
    `criado_em` DATETIME NOT NULL,
    `encerrado_em` DATETIME NULL COMMENT 'they lost their place: this version and its answers no longer count',
    PRIMARY KEY (`envio_id`),
    UNIQUE KEY `voluntario_alocacao_envio_candidatura_numero_unique` (`candidatura_id`, `numero`),
    KEY `voluntario_alocacao_envio_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_alocacao_envio_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_alocacao_envio_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What a person was told about their activities: one row for each version sent, exactly as shown. Never edited. The person reads the newest one, whatever HR changes meanwhile.';

CREATE TABLE IF NOT EXISTS `voluntario_alocacao_resposta` (
    `resposta_id` INT NOT NULL AUTO_INCREMENT,
    `envio_id` INT NOT NULL,
    `resposta` VARCHAR(12) NOT NULL COMMENT 'confirmada or nao_posso (they keep the place until HR decides)',
    `dias` VARCHAR(1000) NULL COMMENT 'JSON: the days they cannot, for nao_posso',
    `comentario` VARCHAR(500) NULL COMMENT 'in the words of the person',
    `origem` VARCHAR(10) NOT NULL COMMENT 'pessoa, or rh: they told HR, who wrote it down',
    `autor_id` INT NULL COMMENT 'for rh, who wrote it down',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`resposta_id`),
    KEY `voluntario_alocacao_resposta_envio_id_idx` (`envio_id`),
    KEY `voluntario_alocacao_resposta_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_alocacao_resposta_envio_id` FOREIGN KEY (`envio_id`) REFERENCES `voluntario_alocacao_envio` (`envio_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_alocacao_resposta_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What the person answered to a version. They may change their mind, so rows are added and the newest one counts.';

CREATE TABLE IF NOT EXISTS `voluntario_papel_dado` (
    `grant_id` BIGINT NOT NULL,
    `candidatura_id` INT NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`grant_id`),
    KEY `voluntario_papel_dado_candidatura_id_idx` (`candidatura_id`),
    CONSTRAINT `voluntario_papel_dado_grant_id` FOREIGN KEY (`grant_id`) REFERENCES `user_role` (`grant_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_papel_dado_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which roles of the judge area were given because of an allocation. Only these are ever offered to be taken away because of one.';

ALTER TABLE `voluntario_alocacao`
    ADD COLUMN `motivo` VARCHAR(500) NULL COMMENT 'why they were put here all the same, when something was in the way. Only HR reads it',
    ADD COLUMN `encerrada_por` INT NULL COMMENT 'who ended it',
    ADD KEY `voluntario_alocacao_encerrada_por_idx` (`encerrada_por`),
    ADD CONSTRAINT `voluntario_alocacao_encerrada_por` FOREIGN KEY (`encerrada_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    ADD COLUMN `encerrada_motivo` VARCHAR(500) NULL COMMENT 'why it ended. Only HR reads it';

ALTER TABLE `voluntario_demanda_mudanca`
    ADD COLUMN `motivo` VARCHAR(500) NULL COMMENT 'why it was changed although it no longer suits somebody on it. Only HR reads it';

ALTER TABLE `voluntario_atividade`
    ADD COLUMN `papel_id` INT NULL COMMENT 'the role people need for this activity, on its prova or queue, or else on the event. It gives nothing by itself: a person does',
    ADD KEY `voluntario_atividade_papel_id_idx` (`papel_id`),
    ADD CONSTRAINT `voluntario_atividade_papel_id` FOREIGN KEY (`papel_id`) REFERENCES `role` (`role_id`) ON DELETE SET NULL;

ALTER TABLE `voluntario_alocacao`
    MODIFY `origem` VARCHAR(12) NOT NULL COMMENT 'selecao, chamada (from the waitlist) or rh (put there by HR)';

ALTER TABLE `voluntario_item`
    MODIFY `tipo` VARCHAR(12) NOT NULL COMMENT 'perguntas, confirmacao or alocacao (the person answers), documento, equipe (staff tick it)';

ALTER TABLE `voluntario_item`
    MODIFY `dias_para_chamados` SMALLINT NULL COMMENT 'somebody called from the waitlist, or sent another allocation, has at least this many days, even after the deadline';

ALTER TABLE `voluntario_atividade`
    ADD COLUMN `grupo_whatsapp` VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'invitation link of its group. Whoever has it can enter: only for who works there. Empty: the one of the activity above',
    ADD COLUMN `orientacao` VARCHAR(300) NULL COMMENT 'a short note for who works there. Empty: the one of the activity above',
    ADD CONSTRAINT `voluntario_atividade_check_3` CHECK (`grupo_whatsapp` LIKE 'https://chat.whatsapp.com/_%');

ALTER TABLE `voluntario_alocacao`
    ADD COLUMN `trabalhou_de` DATETIME NULL COMMENT 'HR took them off this place after they worked there for a while: from when. Empty: they never did',
    ADD COLUMN `trabalhou_ate` DATETIME NULL COMMENT 'until when they worked there. On the same day, their next place is only from then on',
    ADD CONSTRAINT `voluntario_alocacao_check_1` CHECK ((`trabalhou_de` IS NULL) = (`trabalhou_ate` IS NULL) AND (`trabalhou_ate` IS NULL OR (`trabalhou_de` < `trabalhou_ate` AND `encerrada_em` IS NOT NULL)));

ALTER TABLE `voluntario_alocacao_envio`
    ADD COLUMN `mensagem` VARCHAR(500) NULL COMMENT 'what HR wrote to the person with this version: on their page and in the e-mail. Not the reason of the change, which only HR reads' AFTER `impressao`;

CREATE TABLE IF NOT EXISTS `voluntario_inclusao` (
    `inclusao_id` INT NOT NULL AUTO_INCREMENT,
    `candidatura_id` INT NOT NULL,
    `autor_id` INT NULL COMMENT 'who did it',
    `motivo` VARCHAR(500) NOT NULL COMMENT 'why, and what they confirmed. Only HR reads it',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`inclusao_id`),
    KEY `voluntario_inclusao_candidatura_id_idx` (`candidatura_id`),
    KEY `voluntario_inclusao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_inclusao_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_inclusao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who HR put in a round, after its result, without a sign-up of their own. The lists mark them. Rows are only added.';

ALTER TABLE `pessoa_link`
    MODIFY `finalidade` VARCHAR(12) NOT NULL COMMENT 'convite, conta or inclusao (complete the registration)';

ALTER TABLE `pessoa_duplicata`
    MODIFY `sinais` VARCHAR(100) NOT NULL COMMENT 'codes only: nome, email, telefone, cpf, usuario_forum';

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_late_includer', 'Inclusão de última hora', 'Dar lugar em um evento a quem não se inscreveu, depois do resultado. Só vale junto com um papel de gestão de voluntários.', 0, 'programa');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.include_late' FROM `role` WHERE `code` IN ('volunteer_late_includer', 'platform_admin');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798770500')
FROM `role` WHERE `code` = 'volunteer_late_includer';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.include_late'), 'source', 'PropelMigration_1798770500')
FROM `role` WHERE `code` = 'platform_admin';

CREATE TABLE IF NOT EXISTS `voluntario_cozinha_nome` (
    `envio_id` INT NOT NULL,
    `pergunta_id` INT NOT NULL,
    `nomes_cifrados` TEXT NOT NULL COMMENT 'JSON: one or more names',
    `autor_id` INT NULL COMMENT 'who gave them',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`envio_id`, `pergunta_id`),
    KEY `voluntario_cozinha_nome_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_cozinha_nome_resposta` FOREIGN KEY (`envio_id`, `pergunta_id`) REFERENCES `voluntario_resposta_sigilosa` (`envio_id`, `pergunta_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_cozinha_nome_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What the kitchen calls something a person wrote about food, encrypted. It goes away with the answer. Left out of the nightly backup, like the answers.';

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_kitchen_reader', 'Lista da cozinha', 'Ver as restrições alimentares de um evento, com o número de cada uma por dia e sem o nome das pessoas. Cada leitura fica registrada.', 1, 'programa,evento');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_kitchen' FROM `role` WHERE `code` IN ('volunteer_kitchen_reader', 'platform_admin');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798770600')
FROM `role` WHERE `code` = 'volunteer_kitchen_reader';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.read_kitchen'), 'source', 'PropelMigration_1798770600')
FROM `role` WHERE `code` = 'platform_admin';

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798750000),
  (NULL, 1798750100),
  (NULL, 1798770400),
  (NULL, 1798770450),
  (NULL, 1798770500),
  (NULL, 1798770600);
