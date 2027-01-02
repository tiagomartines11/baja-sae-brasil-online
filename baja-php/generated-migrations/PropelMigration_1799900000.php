<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * voluntario_aviso_desligado: who does not want the e-mail about changes of
 * the allocation (BAJAAPP-174, docs/voluntarios.md, "The list of changes").
 * It goes to HR and to who leads an activity, and each of them may turn it off
 * for one campaign.
 *
 * It also corrects what the column mostrar_ao_voluntario says about itself. Only
 * the comment: the column and its values stay.
 *
 * The code from before it goes on working: it adds a table that nobody reads yet.
 *
 * Written by hand in Propel's format, like the ones before it. The same DDL
 * is in baja-infra/mysql/init/39-aviso-mudancas.sql for fresh dev databases.
 */
class PropelMigration_1799900000
{
    public $comment = 'voluntario_aviso_desligado: who turned off the e-mail about changes of the allocation (BAJAAPP-174)';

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
        return ['resultados' => <<<'EOT'
CREATE TABLE IF NOT EXISTS `voluntario_aviso_desligado` (
    `campanha_id` INT NOT NULL,
    `pessoa_id` INT NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`campanha_id`, `pessoa_id`),
    KEY `voluntario_aviso_desligado_pessoa_id_idx` (`pessoa_id`),
    CONSTRAINT `voluntario_aviso_desligado_campanha_id` FOREIGN KEY (`campanha_id`) REFERENCES `voluntario_campanha` (`campanha_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_aviso_desligado_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who turned off the e-mail about changes of the allocation, in this campaign. No row: it is on.';
ALTER TABLE `voluntario_atividade`
    MODIFY COLUMN `mostrar_ao_voluntario` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0: the sign-up form does not offer it. Whoever works there reads its name all the same';
EOT];
    }

    public function getDownSQL(): array
    {
        return ['resultados' => <<<'EOT'
ALTER TABLE `voluntario_atividade`
    MODIFY COLUMN `mostrar_ao_voluntario` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0: the volunteer is shown the activity above';
DROP TABLE IF EXISTS `voluntario_aviso_desligado`;
EOT];
    }
}
