<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Who came to work at an event: whoever leads an activity, or HR, marks each
 * person on each day. Voluntario\Presencas writes it, and docs/voluntarios.md
 * explains it (BAJAAPP-154).
 *
 * It only adds a table. The same SQL is in
 * baja-infra/mysql/init/22-voluntarios-presenca.sql for fresh dev databases.
 *
 * Going down DELETES every mark. What was already written in people's history
 * stays there.
 */
class PropelMigration_1798772000
{
    public $comment = 'Who came to work, by person, activity and day (BAJAAPP-154)';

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
CREATE TABLE IF NOT EXISTS `voluntario_presenca` (
    `candidatura_id` INT NOT NULL,
    `atividade_id` INT NOT NULL,
    `dia` DATE NOT NULL COMMENT 'the day of the work, also when it went on after midnight',
    `marca` VARCHAR(8) NOT NULL COMMENT 'veio, parte (only part of the day) or faltou. No row: nobody checked, which is not faltou',
    `autor_id` INT NULL COMMENT 'who marked it, or changed it last',
    `marcado_em` DATETIME NOT NULL,
    PRIMARY KEY (`candidatura_id`, `atividade_id`, `dia`),
    KEY `voluntario_presenca_atividade_id_idx` (`atividade_id`, `dia`),
    KEY `voluntario_presenca_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_presenca_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_presenca_atividade_id` FOREIGN KEY (`atividade_id`) REFERENCES `voluntario_atividade` (`atividade_id`) ON DELETE RESTRICT,
    CONSTRAINT `voluntario_presenca_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_presenca_check_1` CHECK (`marca` IN ('veio', 'parte', 'faltou'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who came, by person, activity and day, as whoever leads the activity or HR marked it. A mark stays when the allocation changes. Each change is in voluntario_registro.';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `voluntario_presenca`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
