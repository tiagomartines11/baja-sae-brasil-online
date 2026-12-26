-- Volunteers, stage 2b (BAJAAPP-119), for the dev database.
--
-- Runs once, on the first boot of the mysql container, after 16. The same SQL
-- as PropelMigration_1798600000 (tables), _1798600100 (permission and role) and _1798600200
-- (answers about teams), which explain it, and records the three as applied.

SET NAMES utf8mb4;

USE baja_resultados;

CREATE TABLE IF NOT EXISTS `voluntario_programa` (
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `formulario_id` INT NULL COMMENT 'the registration form',
    `privacidade_texto_id` INT NULL COMMENT 'the privacy notice shown with it',
    `contas_confirmadas_desde` DATE NULL COMMENT 'forum accounts created before this day do not count as having a confirmed address. Empty: none does',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `atualizado_em` DATETIME NOT NULL,
    PRIMARY KEY (`programa_id`),
    KEY `voluntario_programa_formulario_id_idx` (`formulario_id`),
    KEY `voluntario_programa_privacidade_texto_id_idx` (`privacidade_texto_id`),
    KEY `voluntario_programa_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_programa_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_programa_formulario_id` FOREIGN KEY (`formulario_id`) REFERENCES `voluntario_formulario` (`formulario_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_programa_privacidade_texto_id` FOREIGN KEY (`privacidade_texto_id`) REFERENCES `voluntario_texto` (`texto_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_programa_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='How a program works with volunteers. A program with no row uses the nearest one above it.';

CREATE TABLE IF NOT EXISTS `voluntario_cadastro` (
    `cadastro_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL COMMENT 'also serves the programs under it',
    `estado` VARCHAR(20) NOT NULL COMMENT 'see Baja\Voluntario\EstadoCadastro',
    `origem` VARCHAR(12) NOT NULL COMMENT 'inscricao or importacao',
    `enviado_em` DATETIME NULL COMMENT 'when the person last sent the form. Empty: only an import put them here',
    `cpf_situacao` VARCHAR(12) NULL COMMENT 'what they said about the CPF: informado, nao_tem, em_conflito (it is on another record) or nao_guardado (the key was missing)',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`cadastro_id`),
    UNIQUE KEY `voluntario_cadastro_pessoa_programa_unique` (`pessoa_id`, `programa_id`),
    KEY `voluntario_cadastro_programa_estado_idx` (`programa_id`, `estado`),
    CONSTRAINT `voluntario_cadastro_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_cadastro_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A persons registration as a volunteer of a program. HR approves it once, and it lasts.';

CREATE TABLE IF NOT EXISTS `voluntario_cadastro_mudanca` (
    `mudanca_id` BIGINT NOT NULL AUTO_INCREMENT,
    `cadastro_id` INT NOT NULL,
    `de` VARCHAR(20) NULL COMMENT 'empty for the first state',
    `para` VARCHAR(20) NOT NULL,
    `origem` VARCHAR(12) NOT NULL COMMENT 'pessoa, rh or importacao',
    `motivo` VARCHAR(500) NULL COMMENT 'what HR wrote for itself. Never shown to the person',
    `mensagem` VARCHAR(1000) NULL COMMENT 'what the person reads',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`mudanca_id`),
    KEY `voluntario_cadastro_mudanca_cadastro_id_idx` (`cadastro_id`),
    KEY `voluntario_cadastro_mudanca_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_cadastro_mudanca_cadastro_id` FOREIGN KEY (`cadastro_id`) REFERENCES `voluntario_cadastro` (`cadastro_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_cadastro_mudanca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every change of a registration: from, to, who, when, why.';

CREATE TABLE IF NOT EXISTS `voluntario_sigilosa_guardada` (
    `pessoa_id` INT NOT NULL,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `pergunta_codigo` VARCHAR(60) NOT NULL,
    `texto_id` INT NOT NULL COMMENT 'the consent it was given under',
    `valor_cifrado` TEXT NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`pessoa_id`, `programa_id`, `pergunta_codigo`),
    KEY `voluntario_sigilosa_guardada_programa_id_idx` (`programa_id`),
    KEY `voluntario_sigilosa_guardada_texto_id_idx` (`texto_id`),
    CONSTRAINT `voluntario_sigilosa_guardada_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_sigilosa_guardada_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_sigilosa_guardada_texto_id` FOREIGN KEY (`texto_id`) REFERENCES `voluntario_texto` (`texto_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A sensitive answer (diet) the person asked to keep for the next event: only the newest, encrypted. Left out of the nightly backup, like the answers themselves.';

ALTER TABLE `voluntario_rodada`
    ADD COLUMN `resultado_publicado_em` DATETIME NULL COMMENT 'until then the person only reads that they signed up',
    ADD COLUMN `resultado_publicado_por` INT NULL COMMENT 'who published it',
    ADD KEY `voluntario_rodada_resultado_publicado_por_idx` (`resultado_publicado_por`),
    ADD CONSTRAINT `voluntario_rodada_resultado_publicado_por` FOREIGN KEY (`resultado_publicado_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL;

ALTER TABLE `voluntario_envio`
    ADD COLUMN `cadastro_id` INT NULL COMMENT 'for a registration form, which has no inscricao_id',
    ADD KEY `voluntario_envio_cadastro_id_idx` (`cadastro_id`),
    ADD CONSTRAINT `voluntario_envio_cadastro_id` FOREIGN KEY (`cadastro_id`) REFERENCES `voluntario_cadastro` (`cadastro_id`) ON DELETE CASCADE;

ALTER TABLE `voluntario_envio`
    MODIFY `inscricao_id` INT NULL,
    ADD CONSTRAINT `voluntario_envio_check_1` CHECK ((`inscricao_id` IS NULL) <> (`cadastro_id` IS NULL)),
    COMMENT='One filled in form: the sign-up, the questions of an item, or a registration.';

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_hr', 'RH de voluntários', 'Cadastro e inscrições de voluntários do programa, com a decisão: aprovar cadastros, decidir sobre candidatos, aprovar e publicar a seleção.', 0, 'programa');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'volunteer_hr';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.approve' FROM `role` WHERE `code` IN ('volunteer_hr', 'platform_admin');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.approve'), 'source', 'PropelMigration_1798600100')
FROM `role` WHERE `code` = 'platform_admin';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798600100')
FROM `role` WHERE `code` = 'volunteer_hr';

ALTER TABLE `tipo_vinculo`
    DROP COLUMN `conflita`;

ALTER TABLE `pessoa_acesso_restrito`
    MODIFY `tipo` VARCHAR(20) NOT NULL COMMENT 'cpf, motivo_situacao, resposta_sigilosa or contato';

CREATE TABLE IF NOT EXISTS `pessoa_relacao_equipe` (
    `relacao_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL COMMENT 'the program that keeps the registration',
    `texto` VARCHAR(2000) NOT NULL,
    `criado_em` DATETIME NOT NULL,
    `substituida_em` DATETIME NULL COMMENT 'a newer answer took its place',
    PRIMARY KEY (`relacao_id`),
    KEY `pessoa_relacao_equipe_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_relacao_equipe_programa_id_idx` (`programa_id`),
    CONSTRAINT `pessoa_relacao_equipe_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_relacao_equipe_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What a person answered, in their own words, when asked about relations with teams. One row for each text: another answer is another row, so that what HR decided always belongs to the text they read. Nothing reads the text by itself: while its row has no pessoa_relacao_avaliacao, it waits for HR.';

CREATE TABLE IF NOT EXISTS `pessoa_relacao_avaliacao` (
    `avaliacao_id` INT NOT NULL AUTO_INCREMENT,
    `relacao_id` INT NOT NULL,
    `resultado` VARCHAR(20) NOT NULL COMMENT 'sem_impedimento, restrito or nao_elegivel',
    `motivo` VARCHAR(1000) NULL COMMENT 'for HR only, the person never reads it. Only sem_impedimento may have none',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`avaliacao_id`),
    KEY `pessoa_relacao_avaliacao_relacao_id_idx` (`relacao_id`),
    KEY `pessoa_relacao_avaliacao_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_relacao_avaliacao_relacao_id` FOREIGN KEY (`relacao_id`) REFERENCES `pessoa_relacao_equipe` (`relacao_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_relacao_avaliacao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What HR decided about one answer. Added to, never changed: the newest one counts.';

CREATE TABLE IF NOT EXISTS `pessoa_relacao_restricao` (
    `restricao_id` INT NOT NULL AUTO_INCREMENT,
    `avaliacao_id` INT NOT NULL,
    `equipe` VARCHAR(200) NULL COMMENT 'name of the team, as HR wrote it',
    `atividade_catalogo_id` INT NULL COMMENT 'this activity and everything under it',
    PRIMARY KEY (`restricao_id`),
    KEY `pessoa_relacao_restricao_avaliacao_id_idx` (`avaliacao_id`),
    KEY `pessoa_relacao_restricao_atividade_catalogo_id_idx` (`atividade_catalogo_id`),
    CONSTRAINT `pessoa_relacao_restricao_avaliacao_id` FOREIGN KEY (`avaliacao_id`) REFERENCES `pessoa_relacao_avaliacao` (`avaliacao_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_relacao_restricao_atividade_catalogo_id` FOREIGN KEY (`atividade_catalogo_id`) REFERENCES `atividade_catalogo` (`atividade_catalogo_id`) ON DELETE RESTRICT,
    CONSTRAINT `pessoa_relacao_restricao_check_1` CHECK ((`equipe` IS NULL) <> (`atividade_catalogo_id` IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What a "restrito" keeps the person away from: a team or an activity, one of the two in each row.';

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798600000),
  (NULL, 1798600100),
  (NULL, 1798600200);
