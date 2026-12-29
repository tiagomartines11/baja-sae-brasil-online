<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * An activity of a round may have the link of its WhatsApp group and a short
 * note, for the people who work there. Voluntario\OrientacoesAtividade says who
 * reads them, and docs/voluntarios.md explains it (BAJAAPP-119).
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/19-voluntarios-alocacao.sql
 * for fresh dev databases. Going down deletes the links and the notes.
 */
class PropelMigration_1798750100
{
    public $comment = 'WhatsApp group and note of an activity (BAJAAPP-119)';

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
ALTER TABLE `voluntario_atividade`
    ADD COLUMN `grupo_whatsapp` VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT 'invitation link of its group. Whoever has it can enter: only for who works there. Empty: the one of the activity above',
    ADD COLUMN `orientacao` VARCHAR(300) NULL COMMENT 'a short note for who works there. Empty: the one of the activity above',
    ADD CONSTRAINT `voluntario_atividade_check_3` CHECK (`grupo_whatsapp` LIKE 'https://chat.whatsapp.com/_%');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_atividade`
    DROP CHECK `voluntario_atividade_check_3`,
    DROP COLUMN `orientacao`,
    DROP COLUMN `grupo_whatsapp`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
