<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The registration form of volunteers goes away (BAJAAPP-135): the profile
 * asks for the same, once. docs/voluntarios.md explains it.
 *
 * THIS ONE DELETES: the registration forms people filled in, sent or not. What
 * they had said in them is already on their record. Their answer about the CPF
 * is in pessoa.cpf_situacao, where PropelMigration_1798650000 copied it.
 *
 * Needs PropelMigration_1798650000. The same SQL is in
 * baja-infra/mysql/init/17-z-perfil.sql for fresh dev databases.
 *
 * Going down brings the columns back, but not those forms.
 */
class PropelMigration_1798650100
{
    public $comment = 'The registration form of volunteers goes away: the profile takes its place (BAJAAPP-135)';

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
DELETE FROM `voluntario_envio` WHERE `cadastro_id` IS NOT NULL;

ALTER TABLE `voluntario_envio`
    DROP CHECK `voluntario_envio_check_1`,
    DROP FOREIGN KEY `voluntario_envio_cadastro_id`,
    DROP KEY `voluntario_envio_cadastro_id_idx`,
    DROP COLUMN `cadastro_id`,
    MODIFY `inscricao_id` INT NOT NULL,
    COMMENT='One filled in form: the sign-up, or the questions of an item.';

ALTER TABLE `voluntario_programa`
    DROP FOREIGN KEY `voluntario_programa_formulario_id`,
    DROP KEY `voluntario_programa_formulario_id_idx`,
    DROP COLUMN `formulario_id`,
    MODIFY `privacidade_texto_id` INT NULL COMMENT 'the privacy notice shown with the profile and the sign-up';

ALTER TABLE `voluntario_cadastro`
    DROP COLUMN `cpf_situacao`,
    MODIFY `enviado_em` DATETIME NULL COMMENT 'when the person last asked. Empty: only an import put them here';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_cadastro`
    ADD COLUMN `cpf_situacao` VARCHAR(12) NULL COMMENT 'what they said about the CPF: informado, nao_tem, em_conflito (it is on another record) or nao_guardado (the key was missing)' AFTER `enviado_em`,
    MODIFY `enviado_em` DATETIME NULL COMMENT 'when the person last sent the form. Empty: only an import put them here';

UPDATE `voluntario_cadastro` c JOIN `pessoa` p USING (`pessoa_id`) SET c.`cpf_situacao` = p.`cpf_situacao`;

ALTER TABLE `voluntario_programa`
    ADD COLUMN `formulario_id` INT NULL COMMENT 'the registration form' AFTER `programa_id`,
    ADD KEY `voluntario_programa_formulario_id_idx` (`formulario_id`),
    ADD CONSTRAINT `voluntario_programa_formulario_id` FOREIGN KEY (`formulario_id`) REFERENCES `voluntario_formulario` (`formulario_id`) ON DELETE RESTRICT,
    MODIFY `privacidade_texto_id` INT NULL COMMENT 'the privacy notice shown with it';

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
}
