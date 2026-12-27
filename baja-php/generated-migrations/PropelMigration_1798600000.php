<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Volunteers, stage 2b (BAJAAPP-119): the registration of a person as a
 * volunteer of a program, which HR approves, the sensitive answers people ask
 * to keep, and the moment the result of a round is published.
 * docs/voluntarios.md explains the model, schema.xml every column.
 *
 * Needs the tables of PropelMigration_1798500000. The same SQL is in
 * baja-infra/mysql/init/17-voluntarios-cadastro.sql for fresh dev databases,
 * and tests/Voluntario/Db/EsquemaTest.php fails if they disagree.
 *
 * A filled in form (voluntario_envio) may now belong to a registration instead
 * of a sign-up, so its inscricao_id may be empty.
 *
 * Going down deletes the registrations with their answers.
 */
class PropelMigration_1798600000
{
    public $comment = 'Volunteers, stage 2b: registration and approval (BAJAAPP-119)';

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
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE FROM `voluntario_envio` WHERE `inscricao_id` IS NULL;

ALTER TABLE `voluntario_envio`
    DROP CHECK `voluntario_envio_check_1`,
    MODIFY `inscricao_id` INT NOT NULL,
    COMMENT='One filled in form: the sign-up, or the questions of an item.';

ALTER TABLE `voluntario_rodada`
    DROP COLUMN `resultado_publicado_em`,
    DROP FOREIGN KEY `voluntario_rodada_resultado_publicado_por`,
    DROP KEY `voluntario_rodada_resultado_publicado_por_idx`,
    DROP COLUMN `resultado_publicado_por`;

ALTER TABLE `voluntario_envio`
    DROP FOREIGN KEY `voluntario_envio_cadastro_id`,
    DROP KEY `voluntario_envio_cadastro_id_idx`,
    DROP COLUMN `cadastro_id`;

DROP TABLE IF EXISTS `voluntario_sigilosa_guardada`;

DROP TABLE IF EXISTS `voluntario_cadastro_mudanca`;

DROP TABLE IF EXISTS `voluntario_cadastro`;

DROP TABLE IF EXISTS `voluntario_programa`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
