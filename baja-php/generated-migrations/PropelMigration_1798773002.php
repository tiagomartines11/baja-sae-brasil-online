<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Volunteer e-mails and the limit of a day (BAJAAPP-158): the service writes
 * down that it was reached, since when, and when it tries again, for HR and
 * for its own next process. The index is for counting what left in the last
 * 24 hours before each message. docs/voluntarios.md explains it.
 *
 * It only adds. The same is in baja-infra/mysql/init/23-voluntarios-emails.sql
 * for fresh dev databases. Going down loses no e-mail.
 */
class PropelMigration_1798773002
{
    public $comment = 'Volunteer e-mails: the limit of a day (BAJAAPP-158)';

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
ALTER TABLE `voluntario_email`
    ADD KEY `voluntario_email_enviado_em_idx` (`enviado_em`);

ALTER TABLE `voluntario_email_servico`
    ADD COLUMN `limite` VARCHAR(10) NULL COMMENT 'the limit of the day: servidor, cota or reserva, see EstadoServico',
    ADD COLUMN `limite_desde` DATETIME NULL,
    ADD COLUMN `tentar_em` DATETIME NULL COMMENT 'after the mail server said that it was reached';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_email_servico`
    DROP COLUMN `tentar_em`,
    DROP COLUMN `limite_desde`,
    DROP COLUMN `limite`;

ALTER TABLE `voluntario_email`
    DROP KEY `voluntario_email_enviado_em_idx`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
