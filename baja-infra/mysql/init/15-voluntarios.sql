-- Volunteers, stage 1 (BAJAAPP-119), for the dev database.
--
-- Runs once, on the first boot of the mysql container, after 14. The same SQL
-- as PropelMigration_1798400000 (tables), _1798400100 (triggers) and _1798400200
-- (permissions and roles), which explain it, and records the three as applied.

SET NAMES utf8mb4;

USE baja_resultados;

CREATE TABLE IF NOT EXISTS `voluntario_importacao` (
    `importacao_id` INT NOT NULL AUTO_INCREMENT,
    `tipo` VARCHAR(30) NOT NULL COMMENT 'which mapping: the "tipo" of the mapping file',
    `arquivo_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'fingerprint of the imported file, to recognise it later',
    `mapa_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'fingerprint of the mapping file used',
    `linhas` INT NOT NULL COMMENT 'rows read',
    `importadas` INT NOT NULL COMMENT 'rows whose person was found or created',
    `pendentes` INT NOT NULL COMMENT 'rows waiting for a decision',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`importacao_id`),
    KEY `voluntario_importacao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_importacao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One run of the importer that wrote something. No personal data: fingerprints and counts.';

CREATE TABLE IF NOT EXISTS `pessoa` (
    `pessoa_id` INT NOT NULL AUTO_INCREMENT,
    `codigo` CHAR(22) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'random and never reused: what the erasure log stores',
    `nome` VARCHAR(200) NOT NULL COMMENT 'to address the person and print certificates',
    `apelido` VARCHAR(60) NULL COMMENT 'what the team calls them at the event',
    `telefone` VARCHAR(30) NULL COMMENT 'to reach them during the event',
    `empresa` VARCHAR(120) NULL COMMENT 'conflicts of interest and experience',
    `empresa_cidade` VARCHAR(100) NULL COMMENT 'travel planning',
    `usuario_forum` VARCHAR(100) NULL COMMENT 'forum username as typed in the old spreadsheets, for matching imports only: it does not connect an account',
    `forum_user_id` INT NULL COMMENT 'phpbb_users.user_id of the connected account (Baja forum)',
    `user_id` INT NULL COMMENT 'judge-area login, only once someone gave this person a role',
    `sae_associado` TINYINT(1) NULL COMMENT 'SAE BRASIL membership, as declared',
    `unida_a_id` INT NULL COMMENT 'this record is a duplicate, merged into that one',
    `identidade_meio` VARCHAR(12) NULL COMMENT 'how the identity was checked: gov.br, e-cpf, presencial',
    `identidade_conferida_em` DATETIME NULL COMMENT 'when the identity was checked',
    `identidade_conferida_por` INT NULL COMMENT 'who checked it',
    `identidade_indice` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'fingerprint of the CPF that was checked: if the CPF changes, the check no longer counts',
    `origem` VARCHAR(12) NOT NULL COMMENT 'inscricao, importacao or manual',
    `importacao_id` INT NULL COMMENT 'the import that created the record',
    `chave_importacao` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'recognises a row with no identifier that a person decided was someone new',
    `criado_em` DATETIME NOT NULL,
    `atualizado_em` DATETIME NULL,
    PRIMARY KEY (`pessoa_id`),
    UNIQUE KEY `pessoa_codigo_unique` (`codigo`),
    UNIQUE KEY `pessoa_forum_user_unique` (`forum_user_id`),
    UNIQUE KEY `pessoa_user_unique` (`user_id`),
    UNIQUE KEY `pessoa_chave_importacao_unique` (`chave_importacao`),
    KEY `pessoa_usuario_forum_idx` (`usuario_forum`),
    KEY `pessoa_unida_a_id_idx` (`unida_a_id`),
    KEY `pessoa_identidade_conferida_por_idx` (`identidade_conferida_por`),
    KEY `pessoa_importacao_id_idx` (`importacao_id`),
    CONSTRAINT `pessoa_user_id` FOREIGN KEY (`user_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `pessoa_unida_a_id` FOREIGN KEY (`unida_a_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_identidade_conferida_por` FOREIGN KEY (`identidade_conferida_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `pessoa_importacao_id` FOREIGN KEY (`importacao_id`) REFERENCES `voluntario_importacao` (`importacao_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A person, once, shared by all programs. Every row about a person hangs from here by ON DELETE CASCADE, so deleting the row erases them.';

CREATE TABLE IF NOT EXISTS `pessoa_email` (
    `email_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `email` VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'lower case, how we write to the person. Compared exactly: an equal address connects an account',
    `principal` TINYINT(1) NOT NULL COMMENT 'the one we write to',
    `confirmado_em` DATETIME NULL COMMENT 'when the person proved it is theirs',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`email_id`),
    UNIQUE KEY `pessoa_email_pessoa_email_unique` (`pessoa_id`, `email`),
    KEY `pessoa_email_email_idx` (`email`),
    CONSTRAINT `pessoa_email_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='E-mail addresses. Not unique across people: two records may hold the same one until someone decides if they are the same person.';

CREATE TABLE IF NOT EXISTS `pessoa_documento` (
    `pessoa_id` INT NOT NULL,
    `cpf_cifrado` VARCHAR(255) NOT NULL COMMENT 'encrypted, key derived from STORAGE_ENCRYPTION_KEY',
    `cpf_indice` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'keyed fingerprint, to find a person by CPF without decrypting',
    `origem` VARCHAR(12) NOT NULL COMMENT 'inscricao, importacao or manual',
    `criado_em` DATETIME NOT NULL,
    `atualizado_em` DATETIME NULL,
    PRIMARY KEY (`pessoa_id`),
    UNIQUE KEY `pessoa_documento_cpf_indice_unique` (`cpf_indice`),
    CONSTRAINT `pessoa_documento_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='CPF, apart from everything else. Only Baja\Pessoa\CofreCpf reads or writes this table.';

CREATE TABLE IF NOT EXISTS `pessoa_acesso_restrito` (
    `acesso_id` BIGINT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `tipo` VARCHAR(20) NOT NULL COMMENT 'cpf, motivo_situacao or resposta_sigilosa',
    `finalidade` VARCHAR(120) NOT NULL COMMENT 'why it was read, as given by the page or command',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`acesso_id`),
    KEY `pessoa_acesso_restrito_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_acesso_restrito_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_acesso_restrito_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_acesso_restrito_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every read of a CPF or of a sensitive text: who, about whom, when, why.';

CREATE TABLE IF NOT EXISTS `area_atuacao` (
    `area_id` INT NOT NULL AUTO_INCREMENT,
    `nome` VARCHAR(100) NOT NULL,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`area_id`),
    UNIQUE KEY `area_atuacao_nome_unique` (`nome`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Areas of expertise people choose from.';

CREATE TABLE IF NOT EXISTS `pessoa_area` (
    `pessoa_id` INT NOT NULL,
    `area_id` INT NOT NULL,
    PRIMARY KEY (`pessoa_id`, `area_id`),
    KEY `pessoa_area_area_id_idx` (`area_id`),
    CONSTRAINT `pessoa_area_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_area_area_id` FOREIGN KEY (`area_id`) REFERENCES `area_atuacao` (`area_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A persons areas of expertise, used to suggest activities.';

CREATE TABLE IF NOT EXISTS `pessoa_formacao` (
    `formacao_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `nivel` VARCHAR(20) NOT NULL COMMENT 'tecnico, graduacao, especializacao, mestrado or doutorado',
    `curso` VARCHAR(120) NULL,
    `escola` VARCHAR(200) NULL,
    `ano_conclusao` SMALLINT NULL COMMENT 'year only: nobody is asked for the date',
    `concluida` TINYINT(1) NULL COMMENT 'empty: not known',
    PRIMARY KEY (`formacao_id`),
    KEY `pessoa_formacao_pessoa_id_idx` (`pessoa_id`),
    CONSTRAINT `pessoa_formacao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Education: a rule needs the graduation year, and the school shows ties.';

CREATE TABLE IF NOT EXISTS `tipo_vinculo` (
    `tipo_vinculo_id` INT NOT NULL AUTO_INCREMENT,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(100) NOT NULL,
    `conflita` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'does this tie matter when the person evaluates that team?',
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`tipo_vinculo_id`),
    UNIQUE KEY `tipo_vinculo_codigo_unique` (`codigo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Kinds of tie to a team (member, adviser...).';

CREATE TABLE IF NOT EXISTS `pessoa_vinculo` (
    `vinculo_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `tipo_vinculo_id` INT NOT NULL,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL,
    `escola` VARCHAR(200) NULL,
    `equipe` VARCHAR(200) NULL,
    `inicio` DATE NULL,
    `fim` DATE NULL COMMENT 'empty: still tied',
    `origem` VARCHAR(12) NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`vinculo_id`),
    KEY `pessoa_vinculo_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_vinculo_tipo_vinculo_id_idx` (`tipo_vinculo_id`),
    KEY `pessoa_vinculo_programa_id_idx` (`programa_id`),
    CONSTRAINT `pessoa_vinculo_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_vinculo_tipo_vinculo_id` FOREIGN KEY (`tipo_vinculo_id`) REFERENCES `tipo_vinculo` (`tipo_vinculo_id`) ON DELETE RESTRICT,
    CONSTRAINT `pessoa_vinculo_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A persons tie to a team. Free text: when permanent teams exist, a nullable link goes here.';

CREATE TABLE IF NOT EXISTS `tipo_credencial` (
    `tipo_credencial_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(100) NOT NULL,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`tipo_credencial_id`),
    UNIQUE KEY `tipo_credencial_programa_codigo_unique` (`programa_id`, `codigo`),
    CONSTRAINT `tipo_credencial_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Kinds of credential HR gives (for example: local track crew).';

CREATE TABLE IF NOT EXISTS `pessoa_credencial` (
    `credencial_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `tipo_credencial_id` INT NOT NULL,
    `inicio` DATE NOT NULL,
    `fim` DATE NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`credencial_id`),
    KEY `pessoa_credencial_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_credencial_tipo_credencial_id_idx` (`tipo_credencial_id`),
    KEY `pessoa_credencial_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_credencial_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_credencial_tipo_credencial_id` FOREIGN KEY (`tipo_credencial_id`) REFERENCES `tipo_credencial` (`tipo_credencial_id`) ON DELETE RESTRICT,
    CONSTRAINT `pessoa_credencial_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A credential a person holds, for a period.';

CREATE TABLE IF NOT EXISTS `comite` (
    `comite_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `parent_id` INT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(120) NOT NULL,
    `abrangencia` VARCHAR(10) NOT NULL COMMENT 'nacional or regional',
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`comite_id`),
    UNIQUE KEY `comite_programa_codigo_unique` (`programa_id`, `codigo`),
    KEY `comite_parent_id_idx` (`parent_id`),
    CONSTRAINT `comite_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `comite_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `comite` (`comite_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Committees and subcommittees, a tree of any depth.';

CREATE TABLE IF NOT EXISTS `comite_funcao` (
    `comite_funcao_id` INT NOT NULL AUTO_INCREMENT,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(80) NOT NULL,
    `ordem` INT NOT NULL DEFAULT 0,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`comite_funcao_id`),
    UNIQUE KEY `comite_funcao_codigo_unique` (`codigo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Roles inside a committee.';

CREATE TABLE IF NOT EXISTS `pessoa_comite` (
    `pessoa_comite_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `comite_id` INT NOT NULL,
    `comite_funcao_id` INT NOT NULL,
    `inicio` DATE NOT NULL,
    `fim` DATE NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`pessoa_comite_id`),
    KEY `pessoa_comite_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_comite_comite_id_idx` (`comite_id`),
    KEY `pessoa_comite_comite_funcao_id_idx` (`comite_funcao_id`),
    KEY `pessoa_comite_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_comite_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_comite_comite_id` FOREIGN KEY (`comite_id`) REFERENCES `comite` (`comite_id`) ON DELETE RESTRICT,
    CONSTRAINT `pessoa_comite_comite_funcao_id` FOREIGN KEY (`comite_funcao_id`) REFERENCES `comite_funcao` (`comite_funcao_id`) ON DELETE RESTRICT,
    CONSTRAINT `pessoa_comite_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A seat on a committee, for a period.';

CREATE TABLE IF NOT EXISTS `cargo` (
    `cargo_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(100) NOT NULL,
    `ordem` INT NOT NULL DEFAULT 0,
    `inicial_para` VARCHAR(12) NULL COMMENT 'suggested first rank of a newcomer: estudante or formado (empty for the others)',
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`cargo_id`),
    UNIQUE KEY `cargo_programa_codigo_unique` (`programa_id`, `codigo`),
    UNIQUE KEY `cargo_programa_inicial_para_unique` (`programa_id`, `inicial_para`),
    CONSTRAINT `cargo_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Ranks of a program, lowest first.';

CREATE TABLE IF NOT EXISTS `pessoa_cargo` (
    `pessoa_cargo_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `cargo_id` INT NOT NULL,
    `inicio` DATE NOT NULL,
    `expira_em` DATE NULL COMMENT 'last day it counts, empty: no end',
    `motivo` VARCHAR(500) NOT NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`pessoa_cargo_id`),
    KEY `pessoa_cargo_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_cargo_cargo_id_idx` (`cargo_id`),
    KEY `pessoa_cargo_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_cargo_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_cargo_cargo_id` FOREIGN KEY (`cargo_id`) REFERENCES `cargo` (`cargo_id`) ON DELETE RESTRICT,
    CONSTRAINT `pessoa_cargo_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every rank a person has had, never overwritten.';

CREATE TABLE IF NOT EXISTS `pessoa_situacao` (
    `situacao_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `situacao` VARCHAR(15) NOT NULL COMMENT 'probatorio, regular, observacao or suspenso',
    `inicio` DATE NOT NULL,
    `expira_em` DATE NULL COMMENT 'last day it counts, after it the person is regular again',
    `motivo` VARCHAR(1000) NOT NULL COMMENT 'sensitive: read only through Baja\Pessoa\FichaPessoa, and logged',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`situacao_id`),
    KEY `pessoa_situacao_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_situacao_programa_id_idx` (`programa_id`),
    KEY `pessoa_situacao_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_situacao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_situacao_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `pessoa_situacao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every standing a person has had in a program. No row means regular.';

CREATE TABLE IF NOT EXISTS `pessoa_participacoes` (
    `pessoa_id` INT NOT NULL,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `quantidade` SMALLINT NOT NULL,
    `declarado_em` DATE NOT NULL,
    PRIMARY KEY (`pessoa_id`, `programa_id`),
    KEY `pessoa_participacoes_programa_id_idx` (`programa_id`),
    CONSTRAINT `pessoa_participacoes_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_participacoes_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='How many times the person says they took part. A count without events, so it is not history.';

CREATE TABLE IF NOT EXISTS `pessoa_duplicata` (
    `duplicata_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_a_id` INT NOT NULL,
    `pessoa_b_id` INT NOT NULL,
    `sinais` VARCHAR(100) NOT NULL COMMENT 'codes only: nome, email, cpf, usuario_forum',
    `decisao` VARCHAR(12) NULL COMMENT 'mesma or diferente',
    `decidido_por` INT NULL,
    `decidido_em` DATETIME NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`duplicata_id`),
    UNIQUE KEY `pessoa_duplicata_pessoa_a_pessoa_b_unique` (`pessoa_a_id`, `pessoa_b_id`),
    KEY `pessoa_duplicata_pessoa_b_id_idx` (`pessoa_b_id`),
    KEY `pessoa_duplicata_decidido_por_idx` (`decidido_por`),
    CONSTRAINT `pessoa_duplicata_pessoa_a_id` FOREIGN KEY (`pessoa_a_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_duplicata_pessoa_b_id` FOREIGN KEY (`pessoa_b_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_duplicata_decidido_por` FOREIGN KEY (`decidido_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `pessoa_duplicata_check_1` CHECK (`pessoa_a_id` < `pessoa_b_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Two records that may be the same person, for someone to decide.';

CREATE TABLE IF NOT EXISTS `exclusao_pessoa` (
    `exclusao_id` INT NOT NULL AUTO_INCREMENT,
    `pedido` VARCHAR(40) NOT NULL COMMENT 'reference of the request, as in the erasure log',
    `pessoa_codigo` CHAR(22) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'pessoa.codigo of the deleted record',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `registrada_no_log_em` DATETIME NULL COMMENT 'when the operator confirmed the erasure log has it',
    PRIMARY KEY (`exclusao_id`),
    UNIQUE KEY `exclusao_pessoa_pessoa_codigo_unique` (`pessoa_codigo`),
    KEY `exclusao_pessoa_autor_id_idx` (`autor_id`),
    CONSTRAINT `exclusao_pessoa_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='An erasure that was carried out. Stays after the person is gone, with nothing that identifies them.';

CREATE TABLE IF NOT EXISTS `atividade_catalogo` (
    `atividade_catalogo_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `parent_id` INT NULL,
    `codigo` VARCHAR(40) NOT NULL COMMENT 'short and stable, unique in the program',
    `nome` VARCHAR(120) NOT NULL,
    `ordem` INT NOT NULL DEFAULT 0,
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`atividade_catalogo_id`),
    UNIQUE KEY `atividade_catalogo_programa_codigo_unique` (`programa_id`, `codigo`),
    KEY `atividade_catalogo_parent_id_idx` (`parent_id`),
    CONSTRAINT `atividade_catalogo_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `atividade_catalogo_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `atividade_catalogo` (`atividade_catalogo_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Permanent activities of a program, a tree of any depth. Experience is counted here, from one event to the next.';

CREATE TABLE IF NOT EXISTS `voluntario_campanha` (
    `campanha_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(120) NOT NULL,
    `estado` VARCHAR(12) NOT NULL DEFAULT 'rascunho' COMMENT 'rascunho, aberta or encerrada',
    `abre_em` DATETIME NULL,
    `fecha_em` DATETIME NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`campanha_id`),
    UNIQUE KEY `voluntario_campanha_codigo_unique` (`codigo`),
    KEY `voluntario_campanha_programa_id_idx` (`programa_id`),
    KEY `voluntario_campanha_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_campanha_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_campanha_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One call for volunteers, for example "Nacional 2027".';

CREATE TABLE IF NOT EXISTS `voluntario_rodada` (
    `rodada_id` INT NOT NULL AUTO_INCREMENT,
    `campanha_id` INT NOT NULL,
    `evento_id` CHAR(4) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL COMMENT 'empty until the event exists: only selection needs it',
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(120) NOT NULL,
    `ordem` INT NOT NULL DEFAULT 0,
    `conclusao` VARCHAR(10) NOT NULL COMMENT 'how taking part ends: presenca or entrega',
    `inicio` DATE NOT NULL,
    `fim` DATE NOT NULL,
    `limite_pessoas` INT NULL COMMENT 'empty: no limit',
    `aprovacoes_necessarias` TINYINT NOT NULL DEFAULT 1 COMMENT 'how many people must approve a selection',
    `estado` VARCHAR(12) NOT NULL DEFAULT 'rascunho' COMMENT 'rascunho, aberta or encerrada',
    PRIMARY KEY (`rodada_id`),
    UNIQUE KEY `voluntario_rodada_campanha_codigo_unique` (`campanha_id`, `codigo`),
    UNIQUE KEY `voluntario_rodada_rodada_evento_unique` (`rodada_id`, `evento_id`),
    KEY `voluntario_rodada_evento_id_idx` (`evento_id`),
    CONSTRAINT `voluntario_rodada_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_rodada_evento_id` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_rodada_check_1` CHECK (`fim` >= `inicio`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A round of a campaign: a report round or the in-person event.';

CREATE TABLE IF NOT EXISTS `voluntario_atividade` (
    `atividade_id` INT NOT NULL AUTO_INCREMENT,
    `rodada_id` INT NOT NULL,
    `evento_id` CHAR(4) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL COMMENT 'same as the round',
    `parent_id` INT NULL,
    `atividade_catalogo_id` INT NOT NULL,
    `nome` VARCHAR(120) NULL COMMENT 'empty: the name in the catalogue',
    `ordem` INT NOT NULL DEFAULT 0,
    `mostrar_ao_voluntario` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0: the volunteer is shown the activity above',
    `avalia_equipes` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'a declared tie to a team matters here',
    `prova_id` CHAR(3) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL,
    `fila_id` INT NULL,
    PRIMARY KEY (`atividade_id`),
    UNIQUE KEY `voluntario_atividade_rodada_atividade_catalogo_unique` (`rodada_id`, `atividade_catalogo_id`),
    KEY `voluntario_atividade_evento_prova_idx` (`evento_id`, `prova_id`),
    KEY `voluntario_atividade_evento_fila_idx` (`evento_id`, `fila_id`),
    KEY `voluntario_atividade_parent_id_idx` (`parent_id`),
    KEY `voluntario_atividade_atividade_catalogo_id_idx` (`atividade_catalogo_id`),
    KEY `voluntario_atividade_evento_idx` (`rodada_id`, `evento_id`),
    CONSTRAINT `voluntario_atividade_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `voluntario_atividade` (`atividade_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_atividade_atividade_catalogo_id` FOREIGN KEY (`atividade_catalogo_id`) REFERENCES `atividade_catalogo` (`atividade_catalogo_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_atividade_rodada` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_atividade_evento` FOREIGN KEY (`rodada_id`, `evento_id`) REFERENCES `voluntario_rodada` (`rodada_id`, `evento_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_atividade_prova` FOREIGN KEY (`evento_id`, `prova_id`) REFERENCES `prova` (`evento_id`, `prova_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_atividade_fila` FOREIGN KEY (`evento_id`, `fila_id`) REFERENCES `fila` (`evento_id`, `fila_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_atividade_check_1` CHECK (`prova_id` IS NULL OR `fila_id` IS NULL),
    CONSTRAINT `voluntario_atividade_check_2` CHECK (`evento_id` IS NOT NULL OR (`prova_id` IS NULL AND `fila_id` IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The activities of a round, a tree of any depth. evento_id repeats the rounds, so that prova and queue are always of the same event.';

CREATE TABLE IF NOT EXISTS `voluntario_atividade_lider` (
    `atividade_id` INT NOT NULL,
    `pessoa_id` INT NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`atividade_id`, `pessoa_id`),
    KEY `voluntario_atividade_lider_pessoa_id_idx` (`pessoa_id`),
    CONSTRAINT `voluntario_atividade_lider_atividade_id` FOREIGN KEY (`atividade_id`) REFERENCES `voluntario_atividade` (`atividade_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_atividade_lider_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who leads an activity of a round.';

CREATE TABLE IF NOT EXISTS `voluntario_inscricao` (
    `inscricao_id` INT NOT NULL AUTO_INCREMENT,
    `campanha_id` INT NOT NULL,
    `pessoa_id` INT NOT NULL,
    `estado` VARCHAR(12) NOT NULL COMMENT 'rascunho, enviada or cancelada',
    `origem` VARCHAR(12) NOT NULL COMMENT 'inscricao, importacao or manual',
    `enviada_em` DATETIME NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`inscricao_id`),
    UNIQUE KEY `voluntario_inscricao_campanha_pessoa_unique` (`campanha_id`, `pessoa_id`),
    KEY `voluntario_inscricao_pessoa_id_idx` (`pessoa_id`),
    CONSTRAINT `voluntario_inscricao_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_inscricao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A person in a campaign.';

CREATE TABLE IF NOT EXISTS `voluntario_candidatura` (
    `candidatura_id` INT NOT NULL AUTO_INCREMENT,
    `inscricao_id` INT NOT NULL,
    `rodada_id` INT NOT NULL,
    `estado` VARCHAR(20) NOT NULL COMMENT 'see Baja\Voluntario\EstadoCandidatura',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`candidatura_id`),
    UNIQUE KEY `voluntario_candidatura_inscricao_rodada_unique` (`inscricao_id`, `rodada_id`),
    KEY `voluntario_candidatura_rodada_estado_idx` (`rodada_id`, `estado`),
    CONSTRAINT `voluntario_candidatura_inscricao_id` FOREIGN KEY (`inscricao_id`) REFERENCES `voluntario_inscricao` (`inscricao_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_candidatura_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A person in one round of the campaign.';

CREATE TABLE IF NOT EXISTS `voluntario_candidatura_mudanca` (
    `mudanca_id` BIGINT NOT NULL AUTO_INCREMENT,
    `candidatura_id` INT NOT NULL,
    `de` VARCHAR(20) NULL COMMENT 'empty for the first state',
    `para` VARCHAR(20) NOT NULL,
    `origem` VARCHAR(12) NOT NULL COMMENT 'pessoa, rh, selecao or importacao',
    `motivo` VARCHAR(500) NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`mudanca_id`),
    KEY `voluntario_candidatura_mudanca_candidatura_id_idx` (`candidatura_id`),
    KEY `voluntario_candidatura_mudanca_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_candidatura_mudanca_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_candidatura_mudanca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every change of state of a candidate: from, to, who, when, why.';

CREATE TABLE IF NOT EXISTS `voluntario_disponibilidade` (
    `disponibilidade_id` INT NOT NULL AUTO_INCREMENT,
    `candidatura_id` INT NOT NULL,
    `inicio` DATETIME NOT NULL,
    `fim` DATETIME NOT NULL,
    `nota` VARCHAR(200) NULL,
    PRIMARY KEY (`disponibilidade_id`),
    KEY `voluntario_disponibilidade_candidatura_id_idx` (`candidatura_id`),
    CONSTRAINT `voluntario_disponibilidade_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_disponibilidade_check_1` CHECK (`fim` > `inicio`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='When a candidate can work: periods in local event time, the end not included.';

CREATE TABLE IF NOT EXISTS `voluntario_preferencia` (
    `candidatura_id` INT NOT NULL,
    `atividade_id` INT NOT NULL,
    `ordem` SMALLINT NOT NULL COMMENT '1 is the favourite',
    PRIMARY KEY (`candidatura_id`, `atividade_id`),
    KEY `voluntario_preferencia_atividade_id_idx` (`atividade_id`),
    CONSTRAINT `voluntario_preferencia_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_preferencia_atividade_id` FOREIGN KEY (`atividade_id`) REFERENCES `voluntario_atividade` (`atividade_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Order of preference among activities of the round. Gaps are allowed.';

CREATE TABLE IF NOT EXISTS `voluntario_historico` (
    `historico_id` BIGINT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `atividade_catalogo_id` INT NOT NULL,
    `tipo` VARCHAR(10) NOT NULL DEFAULT 'fato' COMMENT 'fato, or anulacao: the row it replaces was wrong and nothing takes its place',
    `certeza` VARCHAR(10) NOT NULL COMMENT 'declarado, alocado or confirmado',
    `evento_id` CHAR(4) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL COMMENT 'empty when the event is not in the system',
    `evento_texto` VARCHAR(100) NULL COMMENT 'name of the event when evento_id is empty',
    `ano` SMALLINT NOT NULL,
    `dia` DATE NULL COMMENT 'empty when only the year is known',
    `rodada_id` INT NULL,
    `resultado` VARCHAR(20) NULL COMMENT 'entregue, entregue_atrasado, nao_entregue, presente or ausente',
    `substitui_id` BIGINT NULL COMMENT 'the row this one corrects',
    `motivo` VARCHAR(500) NULL COMMENT 'why it was corrected',
    `chave_importacao` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'fingerprint of the fact, so that importing twice adds nothing',
    `importacao_id` INT NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`historico_id`),
    UNIQUE KEY `voluntario_historico_substitui_unique` (`substitui_id`),
    UNIQUE KEY `voluntario_historico_chave_importacao_unique` (`chave_importacao`),
    KEY `voluntario_historico_pessoa_id_idx` (`pessoa_id`),
    KEY `voluntario_historico_atividade_catalogo_id_idx` (`atividade_catalogo_id`),
    KEY `voluntario_historico_evento_id_idx` (`evento_id`),
    KEY `voluntario_historico_rodada_id_idx` (`rodada_id`),
    KEY `voluntario_historico_importacao_id_idx` (`importacao_id`),
    KEY `voluntario_historico_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_historico_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_historico_atividade_catalogo_id` FOREIGN KEY (`atividade_catalogo_id`) REFERENCES `atividade_catalogo` (`atividade_catalogo_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_historico_evento_id` FOREIGN KEY (`evento_id`) REFERENCES `evento` (`evento_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_historico_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_historico_substitui_id` FOREIGN KEY (`substitui_id`) REFERENCES `voluntario_historico` (`historico_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_historico_importacao_id` FOREIGN KEY (`importacao_id`) REFERENCES `voluntario_importacao` (`importacao_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_historico_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What a person did, one row per activity and day. Never edited: a correction is a new row. MySQL refuses UPDATE and DELETE (triggers in the next migration), erasing the person still works.';

CREATE TRIGGER IF NOT EXISTS `voluntario_historico_no_update` BEFORE UPDATE ON `voluntario_historico`
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voluntario_historico is append-only: correct a row by adding another (BAJAAPP-119)';

CREATE TRIGGER IF NOT EXISTS `voluntario_historico_no_delete` BEFORE DELETE ON `voluntario_historico`
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voluntario_historico is append-only: correct a row by adding another (BAJAAPP-119)';

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_manager', 'Gestor de voluntários', 'Cadastro, inscrições e histórico de voluntários do programa ou evento.', 0, 'programa,evento'),
  ('volunteer_cpf_reader', 'Leitura de CPF de voluntários', 'Ver o CPF completo de voluntários. Cada leitura fica registrada.', 1, 'programa,evento'),
  ('volunteer_sensitive_reader', 'Leitura de dados sensíveis de voluntários', 'Ver respostas sensíveis e motivos de situação de voluntários. Cada leitura fica registrada.', 1, 'programa,evento');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'volunteer_manager';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_cpf' FROM `role` WHERE `code` = 'volunteer_cpf_reader';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_sensitive' FROM `role` WHERE `code` = 'volunteer_sensitive_reader';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'platform_admin';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_cpf' FROM `role` WHERE `code` = 'platform_admin';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_sensitive' FROM `role` WHERE `code` = 'platform_admin';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.manage', 'voluntario.read_cpf', 'voluntario.read_sensitive'), 'source', 'PropelMigration_1798400200')
FROM `role` WHERE `code` = 'platform_admin';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'program_manager';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.manage'), 'source', 'PropelMigration_1798400200')
FROM `role` WHERE `code` = 'program_manager';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798400200')
FROM `role` WHERE `code` IN ('volunteer_manager', 'volunteer_cpf_reader', 'volunteer_sensitive_reader');

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798400000),
  (NULL, 1798400100),
  (NULL, 1798400200);
