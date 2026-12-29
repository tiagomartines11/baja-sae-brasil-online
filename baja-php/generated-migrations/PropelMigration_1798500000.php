<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Volunteers, stage 2 (BAJAAPP-119): forms and their versions, answers,
 * personal links, what selected people still have to do, and the e-mail queue.
 * docs/voluntarios.md explains the model, schema.xml every column.
 *
 * Needs the tables of PropelMigration_1798400000. The same SQL is in
 * baja-infra/mysql/init/16-voluntarios-inscricao.sql for fresh dev databases,
 * and tests/Voluntario/Db/EsquemaTest.php fails if they disagree.
 *
 * New tables, one new column in pessoa and two in voluntario_campanha.
 *
 * Going down deletes every sign-up answer.
 */
class PropelMigration_1798500000
{
    public $comment = 'Volunteers, stage 2: forms, sign-up, items after selection, e-mail (BAJAAPP-119)';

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
CREATE TABLE IF NOT EXISTS `pessoa_link` (
    `link_id` INT NOT NULL AUTO_INCREMENT,
    `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'SHA-256 of the random token: the token itself is only in the e-mail',
    `finalidade` VARCHAR(12) NOT NULL COMMENT 'convite or conta',
    `pessoa_id` INT NOT NULL,
    `email_id` INT NOT NULL COMMENT 'the address it was sent to: using the link proves that address',
    `campanha_id` INT NULL,
    `expira_em` DATETIME NOT NULL,
    `usado_em` DATETIME NULL,
    `usado_por_conta` INT NULL COMMENT 'forum user id of the account that used it',
    `cancelado_em` DATETIME NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`link_id`),
    UNIQUE KEY `pessoa_link_token_hash_unique` (`token_hash`),
    KEY `pessoa_link_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_link_email_id_idx` (`email_id`),
    KEY `pessoa_link_campanha_id_idx` (`campanha_id`),
    CONSTRAINT `pessoa_link_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_link_email_id` FOREIGN KEY (`email_id`) REFERENCES `pessoa_email` (`email_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_link_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One-time personal links, sent by e-mail, that connect a forum account to a person who is already here. Alone they show nothing about the person.';

CREATE TABLE IF NOT EXISTS `pessoa_conta_mudanca` (
    `mudanca_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `acao` VARCHAR(12) NOT NULL COMMENT 'conectada or desconectada',
    `meio` VARCHAR(12) NOT NULL COMMENT 'inscricao (the person is new), email (same confirmed address), link or rh',
    `forum_user_id` INT NOT NULL,
    `motivo` VARCHAR(500) NULL COMMENT 'required when HR did it',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`mudanca_id`),
    KEY `pessoa_conta_mudanca_forum_user_idx` (`forum_user_id`),
    KEY `pessoa_conta_mudanca_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_conta_mudanca_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_conta_mudanca_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_conta_mudanca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every time a forum account was connected to a person or taken away.';

CREATE TABLE IF NOT EXISTS `voluntario_texto` (
    `texto_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `versao` VARCHAR(20) NOT NULL COMMENT 'for the privacy notice, its date',
    `titulo` VARCHAR(200) NOT NULL,
    `endereco` VARCHAR(500) NULL COMMENT 'where the text is published, when it is not kept here',
    `corpo` TEXT NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`texto_id`),
    UNIQUE KEY `voluntario_texto_programa_codigo_versao_unique` (`programa_id`, `codigo`, `versao`),
    KEY `voluntario_texto_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_texto_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_texto_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_texto_check_1` CHECK ((`endereco` IS NULL) <> (`corpo` IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A text people are shown, accept or sign. A version never changes: another version is another row.';

CREATE TABLE IF NOT EXISTS `voluntario_formulario` (
    `formulario_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(120) NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`formulario_id`),
    UNIQUE KEY `voluntario_formulario_programa_codigo_unique` (`programa_id`, `codigo`),
    CONSTRAINT `voluntario_formulario_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A form: the sign-up, or questions for people who were selected.';

CREATE TABLE IF NOT EXISTS `voluntario_formulario_versao` (
    `versao_id` INT NOT NULL AUTO_INCREMENT,
    `formulario_id` INT NOT NULL,
    `numero` INT NOT NULL,
    `conteudo_sha256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'fingerprint of the questions, to know that nothing changed',
    `publicada_em` DATETIME NULL COMMENT 'empty: a draft, which can still change',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`versao_id`),
    UNIQUE KEY `voluntario_formulario_versao_formulario_numero_unique` (`formulario_id`, `numero`),
    KEY `voluntario_formulario_versao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_formulario_versao_formulario_id` FOREIGN KEY (`formulario_id`) REFERENCES `voluntario_formulario` (`formulario_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_formulario_versao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A version of a form. A published version never changes, so an answer can always be read with the questions it was given to.';

CREATE TABLE IF NOT EXISTS `voluntario_secao` (
    `secao_id` INT NOT NULL AUTO_INCREMENT,
    `versao_id` INT NOT NULL,
    `ordem` INT NOT NULL,
    `titulo` VARCHAR(200) NOT NULL,
    `ajuda` TEXT NULL,
    `so_se` JSON NULL COMMENT 'condition on earlier answers, empty: always shown',
    PRIMARY KEY (`secao_id`),
    KEY `voluntario_secao_versao_id_idx` (`versao_id`),
    CONSTRAINT `voluntario_secao_versao_id` FOREIGN KEY (`versao_id`) REFERENCES `voluntario_formulario_versao` (`versao_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A section of a form.';

CREATE TABLE IF NOT EXISTS `voluntario_pergunta` (
    `pergunta_id` INT NOT NULL AUTO_INCREMENT,
    `versao_id` INT NOT NULL,
    `secao_id` INT NOT NULL,
    `ordem` INT NOT NULL,
    `codigo` VARCHAR(60) NOT NULL COMMENT 'the same from one version to the next',
    `tipo` VARCHAR(20) NOT NULL COMMENT 'see Baja\Voluntario\Formulario\Definicao',
    `enunciado` VARCHAR(500) NOT NULL,
    `ajuda` TEXT NULL,
    `obrigatoria` TINYINT(1) NOT NULL,
    `so_se` JSON NULL COMMENT 'condition on earlier answers, empty: always shown',
    `limites` JSON NULL,
    `opcoes_de` VARCHAR(12) NULL COMMENT 'atividades or rodadas: the options come from there and not from voluntario_pergunta_opcao',
    `fato` VARCHAR(40) NULL COMMENT 'the known fact this answer fills in. Only these answers can be used by rules',
    `rodada_codigo` VARCHAR(40) NULL COMMENT 'which round of the campaign it is about',
    `sensivel` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'the answer goes to voluntario_resposta_sigilosa',
    `texto_id` INT NULL COMMENT 'the text to accept, or the consent a sensitive question needs',
    PRIMARY KEY (`pergunta_id`),
    UNIQUE KEY `voluntario_pergunta_versao_codigo_unique` (`versao_id`, `codigo`),
    KEY `voluntario_pergunta_secao_id_idx` (`secao_id`),
    KEY `voluntario_pergunta_texto_id_idx` (`texto_id`),
    CONSTRAINT `voluntario_pergunta_versao_id` FOREIGN KEY (`versao_id`) REFERENCES `voluntario_formulario_versao` (`versao_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_pergunta_secao_id` FOREIGN KEY (`secao_id`) REFERENCES `voluntario_secao` (`secao_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_pergunta_texto_id` FOREIGN KEY (`texto_id`) REFERENCES `voluntario_texto` (`texto_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='A question of a form.';

CREATE TABLE IF NOT EXISTS `voluntario_pergunta_opcao` (
    `opcao_id` INT NOT NULL AUTO_INCREMENT,
    `pergunta_id` INT NOT NULL,
    `ordem` INT NOT NULL,
    `codigo` VARCHAR(60) NOT NULL,
    `rotulo` VARCHAR(200) NOT NULL,
    PRIMARY KEY (`opcao_id`),
    UNIQUE KEY `voluntario_pergunta_opcao_pergunta_codigo_unique` (`pergunta_id`, `codigo`),
    CONSTRAINT `voluntario_pergunta_opcao_pergunta_id` FOREIGN KEY (`pergunta_id`) REFERENCES `voluntario_pergunta` (`pergunta_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The options of a question.';

CREATE TABLE IF NOT EXISTS `voluntario_item` (
    `item_id` INT NOT NULL AUTO_INCREMENT,
    `rodada_id` INT NOT NULL,
    `codigo` VARCHAR(40) NOT NULL,
    `nome` VARCHAR(120) NOT NULL,
    `ajuda` TEXT NULL,
    `tipo` VARCHAR(12) NOT NULL COMMENT 'perguntas or confirmacao (the person answers), documento, equipe (staff tick it)',
    `ordem` INT NOT NULL DEFAULT 0,
    `formulario_id` INT NULL COMMENT 'for perguntas',
    `texto_id` INT NULL COMMENT 'for documento',
    `prazo` DATETIME NULL COMMENT 'empty: no deadline, no reminders',
    `lembretes` VARCHAR(40) NULL COMMENT 'days before the deadline, for example 7,3,1',
    `ativo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`item_id`),
    UNIQUE KEY `voluntario_item_rodada_codigo_unique` (`rodada_id`, `codigo`),
    KEY `voluntario_item_formulario_id_idx` (`formulario_id`),
    KEY `voluntario_item_texto_id_idx` (`texto_id`),
    CONSTRAINT `voluntario_item_rodada_id` FOREIGN KEY (`rodada_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_item_formulario_id` FOREIGN KEY (`formulario_id`) REFERENCES `voluntario_formulario` (`formulario_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_item_texto_id` FOREIGN KEY (`texto_id`) REFERENCES `voluntario_texto` (`texto_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Something each selected person of a round has to do, or to be given: answer questions, confirm the place, sign a document, get a shirt.';

CREATE TABLE IF NOT EXISTS `voluntario_item_pessoa` (
    `item_id` INT NOT NULL,
    `candidatura_id` INT NOT NULL,
    `estado` VARCHAR(12) NOT NULL COMMENT 'pendente, feito, enviado, assinado or recusado',
    `prazo` DATETIME NULL COMMENT 'a deadline for this person only',
    `endereco` VARCHAR(500) NULL COMMENT 'link to the persons own document',
    `recebido_em` DATE NULL COMMENT 'when the signed document came back',
    `autor_id` INT NULL,
    `atualizado_em` DATETIME NOT NULL,
    PRIMARY KEY (`item_id`, `candidatura_id`),
    KEY `voluntario_item_pessoa_candidatura_id_idx` (`candidatura_id`),
    KEY `voluntario_item_pessoa_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_item_pessoa_item_id` FOREIGN KEY (`item_id`) REFERENCES `voluntario_item` (`item_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_item_pessoa_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_item_pessoa_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What staff wrote down about an item of one person. No row: nothing yet. Answers and confirmations are not here: they are read from where they live.';

CREATE TABLE IF NOT EXISTS `voluntario_envio` (
    `envio_id` INT NOT NULL AUTO_INCREMENT,
    `versao_id` INT NOT NULL,
    `inscricao_id` INT NOT NULL,
    `item_id` INT NULL COMMENT 'empty for the sign-up form',
    `candidatura_id` INT NULL COMMENT 'for an item',
    `estado` VARCHAR(12) NOT NULL COMMENT 'rascunho or enviado',
    `enviado_em` DATETIME NULL,
    `sensiveis_apagadas_em` DATETIME NULL COMMENT 'when the retention rule deleted the sensitive answers',
    `criado_em` DATETIME NOT NULL,
    `atualizado_em` DATETIME NOT NULL,
    PRIMARY KEY (`envio_id`),
    KEY `voluntario_envio_versao_id_idx` (`versao_id`),
    KEY `voluntario_envio_inscricao_id_idx` (`inscricao_id`),
    KEY `voluntario_envio_item_id_idx` (`item_id`),
    KEY `voluntario_envio_candidatura_id_idx` (`candidatura_id`),
    CONSTRAINT `voluntario_envio_versao_id` FOREIGN KEY (`versao_id`) REFERENCES `voluntario_formulario_versao` (`versao_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_envio_inscricao_id` FOREIGN KEY (`inscricao_id`) REFERENCES `voluntario_inscricao` (`inscricao_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_envio_item_id` FOREIGN KEY (`item_id`) REFERENCES `voluntario_item` (`item_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_envio_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='One filled in form: the sign-up, or the questions of an item.';

CREATE TABLE IF NOT EXISTS `voluntario_resposta` (
    `resposta_id` BIGINT NOT NULL AUTO_INCREMENT,
    `envio_id` INT NOT NULL,
    `pergunta_id` INT NOT NULL,
    `texto` TEXT NULL,
    `numero` DECIMAL(12,3) NULL,
    `data` DATE NULL,
    `sim_nao` TINYINT(1) NULL,
    PRIMARY KEY (`resposta_id`),
    UNIQUE KEY `voluntario_resposta_envio_pergunta_unique` (`envio_id`, `pergunta_id`),
    KEY `voluntario_resposta_pergunta_id_idx` (`pergunta_id`),
    CONSTRAINT `voluntario_resposta_envio_id` FOREIGN KEY (`envio_id`) REFERENCES `voluntario_envio` (`envio_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_resposta_pergunta_id` FOREIGN KEY (`pergunta_id`) REFERENCES `voluntario_pergunta` (`pergunta_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='An answer. A sensitive one is never here, nor is a CPF.';

CREATE TABLE IF NOT EXISTS `voluntario_resposta_item` (
    `resposta_id` BIGINT NOT NULL,
    `ordem` SMALLINT NOT NULL,
    `codigo` VARCHAR(60) NULL COMMENT 'of the option',
    `rotulo` VARCHAR(200) NULL COMMENT 'the text the person saw that day',
    `inicio` DATETIME NULL,
    `fim` DATETIME NULL,
    `nota` VARCHAR(200) NULL,
    PRIMARY KEY (`resposta_id`, `ordem`),
    CONSTRAINT `voluntario_resposta_item_resposta_id` FOREIGN KEY (`resposta_id`) REFERENCES `voluntario_resposta` (`resposta_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The parts of an answer that has several: options chosen, in order, or periods of time.';

CREATE TABLE IF NOT EXISTS `voluntario_resposta_sigilosa` (
    `envio_id` INT NOT NULL,
    `pergunta_id` INT NOT NULL,
    `valor_cifrado` TEXT NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`envio_id`, `pergunta_id`),
    KEY `voluntario_resposta_sigilosa_pergunta_id_idx` (`pergunta_id`),
    CONSTRAINT `voluntario_resposta_sigilosa_envio_id` FOREIGN KEY (`envio_id`) REFERENCES `voluntario_envio` (`envio_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_resposta_sigilosa_pergunta_id` FOREIGN KEY (`pergunta_id`) REFERENCES `voluntario_pergunta` (`pergunta_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Sensitive answers (diet), encrypted. Left out of the nightly backup: after a restore the person is asked again. Only Baja\Voluntario\Formulario\Envios reads it.';

CREATE TABLE IF NOT EXISTS `voluntario_aceite` (
    `aceite_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `texto_id` INT NOT NULL,
    `inscricao_id` INT NULL,
    `tipo` VARCHAR(15) NOT NULL COMMENT 'ciencia (saw it), aceite or consentimento',
    `criado_em` DATETIME NOT NULL,
    `retirado_em` DATETIME NULL COMMENT 'the person took the consent back',
    PRIMARY KEY (`aceite_id`),
    KEY `voluntario_aceite_pessoa_id_idx` (`pessoa_id`),
    KEY `voluntario_aceite_texto_id_idx` (`texto_id`),
    KEY `voluntario_aceite_inscricao_id_idx` (`inscricao_id`),
    CONSTRAINT `voluntario_aceite_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_aceite_texto_id` FOREIGN KEY (`texto_id`) REFERENCES `voluntario_texto` (`texto_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_aceite_inscricao_id` FOREIGN KEY (`inscricao_id`) REFERENCES `voluntario_inscricao` (`inscricao_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which version of which text a person saw or accepted, and when.';

CREATE TABLE IF NOT EXISTS `voluntario_email_modelo` (
    `modelo_id` INT NOT NULL AUTO_INCREMENT,
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `codigo` VARCHAR(40) NOT NULL COMMENT 'see Baja\Voluntario\Email\Modelos',
    `assunto` VARCHAR(200) NOT NULL,
    `corpo` TEXT NOT NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `atualizado_em` DATETIME NOT NULL,
    PRIMARY KEY (`modelo_id`),
    UNIQUE KEY `voluntario_email_modelo_programa_codigo_unique` (`programa_id`, `codigo`),
    KEY `voluntario_email_modelo_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_email_modelo_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_email_modelo_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='The e-mails, as data.';

CREATE TABLE IF NOT EXISTS `voluntario_email` (
    `email_fila_id` BIGINT NOT NULL AUTO_INCREMENT,
    `chave` VARCHAR(120) NOT NULL COMMENT 'what makes it the same message: the second one with this key is not added',
    `modelo_id` INT NOT NULL,
    `pessoa_id` INT NOT NULL,
    `email_id` INT NULL COMMENT 'empty: the persons main address',
    `campanha_id` INT NULL,
    `candidatura_id` INT NULL,
    `estado` VARCHAR(12) NOT NULL COMMENT 'pendente, enviando, enviado, incerto, falhou, bloqueado or cancelado',
    `tentativas` TINYINT NOT NULL DEFAULT 0,
    `enviar_apos` DATETIME NOT NULL,
    `enviado_em` DATETIME NULL,
    `erro` VARCHAR(40) NULL COMMENT 'a code, never the servers answer',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`email_fila_id`),
    UNIQUE KEY `voluntario_email_chave_unique` (`chave`),
    KEY `voluntario_email_estado_enviar_apos_idx` (`estado`, `enviar_apos`),
    KEY `voluntario_email_modelo_id_idx` (`modelo_id`),
    KEY `voluntario_email_pessoa_id_idx` (`pessoa_id`),
    KEY `voluntario_email_email_id_idx` (`email_id`),
    KEY `voluntario_email_campanha_id_idx` (`campanha_id`),
    KEY `voluntario_email_candidatura_id_idx` (`candidatura_id`),
    CONSTRAINT `voluntario_email_modelo_id` FOREIGN KEY (`modelo_id`) REFERENCES `voluntario_email_modelo` (`modelo_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_email_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_email_email_id` FOREIGN KEY (`email_id`) REFERENCES `pessoa_email` (`email_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_email_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_email_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='E-mails to send and sent. No address and no text: both are worked out when it is sent.';

CREATE TABLE IF NOT EXISTS `voluntario_lembrete` (
    `item_id` INT NOT NULL,
    `candidatura_id` INT NOT NULL,
    `prazo` DATE NOT NULL COMMENT 'a new deadline has its own reminders',
    `dias` SMALLINT NOT NULL COMMENT 'how many days before',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`item_id`, `candidatura_id`, `prazo`, `dias`),
    KEY `voluntario_lembrete_candidatura_id_idx` (`candidatura_id`),
    CONSTRAINT `voluntario_lembrete_item_id` FOREIGN KEY (`item_id`) REFERENCES `voluntario_item` (`item_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_lembrete_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which reminder of which item was already put in the queue, so that none goes twice.';

CREATE TABLE IF NOT EXISTS `voluntario_remetente` (
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    `nome` VARCHAR(120) NOT NULL COMMENT 'sender name',
    `responder_a` VARCHAR(254) NOT NULL COMMENT 'where the answers go',
    PRIMARY KEY (`programa_id`),
    CONSTRAINT `voluntario_remetente_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who the e-mails of a program come from.';

CREATE TABLE IF NOT EXISTS `voluntario_retencao` (
    `tipo` VARCHAR(20) NOT NULL,
    `dias` INT NOT NULL,
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `atualizado_em` DATETIME NOT NULL,
    PRIMARY KEY (`tipo`),
    KEY `voluntario_retencao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_retencao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='For how long each kind of data is kept. A kind that is not here is kept.';

ALTER TABLE `pessoa`
    ADD COLUMN `sem_convites_em` DATETIME NULL COMMENT 'when the person asked for no more invitations';

ALTER TABLE `voluntario_campanha`
    ADD COLUMN `formulario_id` INT NULL COMMENT 'the sign-up form',
    ADD KEY `voluntario_campanha_formulario_id_idx` (`formulario_id`),
    ADD CONSTRAINT `voluntario_campanha_formulario_id` FOREIGN KEY (`formulario_id`) REFERENCES `voluntario_formulario` (`formulario_id`) ON DELETE RESTRICT,
    ADD COLUMN `privacidade_texto_id` INT NULL COMMENT 'the privacy notice people are shown when they sign up',
    ADD KEY `voluntario_campanha_privacidade_texto_id_idx` (`privacidade_texto_id`),
    ADD CONSTRAINT `voluntario_campanha_privacidade_texto_id` FOREIGN KEY (`privacidade_texto_id`) REFERENCES `voluntario_texto` (`texto_id`) ON DELETE RESTRICT;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `pessoa`
    DROP COLUMN `sem_convites_em`;

ALTER TABLE `voluntario_campanha`
    DROP FOREIGN KEY `voluntario_campanha_formulario_id`,
    DROP KEY `voluntario_campanha_formulario_id_idx`,
    DROP COLUMN `formulario_id`,
    DROP FOREIGN KEY `voluntario_campanha_privacidade_texto_id`,
    DROP KEY `voluntario_campanha_privacidade_texto_id_idx`,
    DROP COLUMN `privacidade_texto_id`;

DROP TABLE IF EXISTS `voluntario_retencao`;

DROP TABLE IF EXISTS `voluntario_remetente`;

DROP TABLE IF EXISTS `voluntario_lembrete`;

DROP TABLE IF EXISTS `voluntario_email`;

DROP TABLE IF EXISTS `voluntario_email_modelo`;

DROP TABLE IF EXISTS `voluntario_aceite`;

DROP TABLE IF EXISTS `voluntario_resposta_sigilosa`;

DROP TABLE IF EXISTS `voluntario_resposta_item`;

DROP TABLE IF EXISTS `voluntario_resposta`;

DROP TABLE IF EXISTS `voluntario_envio`;

DROP TABLE IF EXISTS `voluntario_item_pessoa`;

DROP TABLE IF EXISTS `voluntario_item`;

DROP TABLE IF EXISTS `voluntario_pergunta_opcao`;

DROP TABLE IF EXISTS `voluntario_pergunta`;

DROP TABLE IF EXISTS `voluntario_secao`;

DROP TABLE IF EXISTS `voluntario_formulario_versao`;

DROP TABLE IF EXISTS `voluntario_formulario`;

DROP TABLE IF EXISTS `voluntario_texto`;

DROP TABLE IF EXISTS `pessoa_conta_mudanca`;

DROP TABLE IF EXISTS `pessoa_link`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
