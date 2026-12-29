<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The kind of a demand line. "pedida" is the demand, as before. "padrao" is the
 * default activity of a day, for whoever has nothing specific, and may have no
 * maximum. "mao" is one extra place that HR makes by hand for one person.
 * docs/voluntarios.md explains them (BAJAAPP-119).
 *
 * Every line there is today is "pedida". The same SQL is in
 * baja-infra/mysql/init/18-voluntarios-selecao.sql for fresh dev databases.
 *
 * Going back deletes the default activities and the extra places, with who was
 * on them: without the column they would look like demand.
 */
class PropelMigration_1798770300
{
    public $comment = 'The kind of a demand line: default activity of a day, and places by hand (BAJAAPP-119)';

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
ALTER TABLE `voluntario_demanda`
    ADD COLUMN `tipo` VARCHAR(8) NOT NULL DEFAULT 'pedida' COMMENT 'pedida: the demand. padrao: the default activity of the day. mao: one extra place HR made for one person' AFTER `fim`,
    MODIFY COLUMN `quantidade` SMALLINT NULL COMMENT 'empty only for a default activity without a maximum',
    ADD CONSTRAINT `voluntario_demanda_check_3` CHECK (`quantidade` IS NOT NULL OR `tipo` = 'padrao');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE a FROM `voluntario_alocacao` a JOIN `voluntario_demanda` d USING (`demanda_id`) WHERE d.`tipo` <> 'pedida';
DELETE FROM `voluntario_demanda` WHERE `tipo` <> 'pedida';
ALTER TABLE `voluntario_demanda`
    DROP CHECK `voluntario_demanda_check_3`,
    MODIFY COLUMN `quantidade` SMALLINT NOT NULL,
    DROP COLUMN `tipo`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
