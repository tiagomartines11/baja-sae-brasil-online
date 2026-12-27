<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The registration form asks everybody, in one free text, about their relations
 * with teams. HR reads every answer and decides: no impediment, restricted (away
 * from some teams or activities), or not eligible. docs/voluntarios.md explains
 * it, schema.xml every column.
 *
 * Three new tables. tipo_vinculo.conflita goes: it decided nothing, and now a
 * person of HR does.
 *
 * Needs the tables of PropelMigration_1798600000. The same SQL is in
 * baja-infra/mysql/init/17-voluntarios-cadastro.sql for fresh dev databases.
 *
 * Going down deletes the answers and the evaluations.
 */
class PropelMigration_1798600200
{
    public $comment = 'Volunteers: HR evaluates what people say about teams (BAJAAPP-119)';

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
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `pessoa_relacao_restricao`;

DROP TABLE IF EXISTS `pessoa_relacao_avaliacao`;

DROP TABLE IF EXISTS `pessoa_relacao_equipe`;

ALTER TABLE `pessoa_acesso_restrito`
    MODIFY `tipo` VARCHAR(20) NOT NULL COMMENT 'cpf, motivo_situacao or resposta_sigilosa';

ALTER TABLE `tipo_vinculo`
    ADD COLUMN `conflita` TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'does this tie matter when the person evaluates that team?' AFTER `nome`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
