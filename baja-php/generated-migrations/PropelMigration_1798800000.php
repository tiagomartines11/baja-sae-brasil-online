<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Volunteers, stage 4 (BAJAAPP-119): what each selected person was told about
 * their activities, what they answered, and the roles of the judge area that
 * were given because of it. docs/voluntarios.md explains the model, schema.xml
 * every column.
 *
 * Needs the tables of PropelMigration_1798700000. The same SQL is in
 * baja-infra/mysql/init/19-voluntarios-alocacao.sql for fresh dev databases,
 * and tests/Voluntario/Db/EsquemaTest.php fails if they disagree.
 *
 * Three new tables, and new columns in voluntario_alocacao,
 * voluntario_demanda_mudanca and voluntario_atividade. No permission is new.
 *
 * Going down deletes what was sent and answered, and switches off the items
 * about it. Roles that were given stay.
 */
class PropelMigration_1798800000
{
    public $comment = 'Volunteers, stage 4: allocation (BAJAAPP-119)';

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
CREATE TABLE IF NOT EXISTS `voluntario_alocacao_envio` (
    `envio_id` INT NOT NULL AUTO_INCREMENT,
    `candidatura_id` INT NOT NULL,
    `numero` SMALLINT NOT NULL COMMENT '1 is the first one sent to this person',
    `conteudo` TEXT NOT NULL COMMENT 'JSON: days, hours and activities. An empty list: they were told that they have none for now',
    `impressao` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'fingerprint of conteudo without the names, to see whether anything changed since',
    `autor_id` INT NULL COMMENT 'who sent it',
    `criado_em` DATETIME NOT NULL,
    `encerrado_em` DATETIME NULL COMMENT 'they lost their place: this version and its answers no longer count',
    PRIMARY KEY (`envio_id`),
    UNIQUE KEY `voluntario_alocacao_envio_candidatura_numero_unique` (`candidatura_id`, `numero`),
    KEY `voluntario_alocacao_envio_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_alocacao_envio_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_alocacao_envio_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What a person was told about their activities: one row for each version sent, exactly as shown. Never edited. The person reads the newest one, whatever HR changes meanwhile.';

CREATE TABLE IF NOT EXISTS `voluntario_alocacao_resposta` (
    `resposta_id` INT NOT NULL AUTO_INCREMENT,
    `envio_id` INT NOT NULL,
    `resposta` VARCHAR(12) NOT NULL COMMENT 'confirmada or nao_posso (they keep the place until HR decides)',
    `dias` VARCHAR(1000) NULL COMMENT 'JSON: the days they cannot, for nao_posso',
    `comentario` VARCHAR(500) NULL COMMENT 'in the words of the person',
    `origem` VARCHAR(10) NOT NULL COMMENT 'pessoa, or rh: they told HR, who wrote it down',
    `autor_id` INT NULL COMMENT 'for rh, who wrote it down',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`resposta_id`),
    KEY `voluntario_alocacao_resposta_envio_id_idx` (`envio_id`),
    KEY `voluntario_alocacao_resposta_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_alocacao_resposta_envio_id` FOREIGN KEY (`envio_id`) REFERENCES `voluntario_alocacao_envio` (`envio_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_alocacao_resposta_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What the person answered to a version. They may change their mind, so rows are added and the newest one counts.';

CREATE TABLE IF NOT EXISTS `voluntario_papel_dado` (
    `grant_id` BIGINT NOT NULL,
    `candidatura_id` INT NOT NULL,
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`grant_id`),
    KEY `voluntario_papel_dado_candidatura_id_idx` (`candidatura_id`),
    CONSTRAINT `voluntario_papel_dado_grant_id` FOREIGN KEY (`grant_id`) REFERENCES `user_role` (`grant_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_papel_dado_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which roles of the judge area were given because of an allocation. Only these are ever offered to be taken away because of one.';

ALTER TABLE `voluntario_alocacao`
    ADD COLUMN `motivo` VARCHAR(500) NULL COMMENT 'why they were put here all the same, when something was in the way. Only HR reads it',
    ADD COLUMN `encerrada_por` INT NULL COMMENT 'who ended it',
    ADD KEY `voluntario_alocacao_encerrada_por_idx` (`encerrada_por`),
    ADD CONSTRAINT `voluntario_alocacao_encerrada_por` FOREIGN KEY (`encerrada_por`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    ADD COLUMN `encerrada_motivo` VARCHAR(500) NULL COMMENT 'why it ended. Only HR reads it';

ALTER TABLE `voluntario_demanda_mudanca`
    ADD COLUMN `motivo` VARCHAR(500) NULL COMMENT 'why it was changed although it no longer suits somebody on it. Only HR reads it';

ALTER TABLE `voluntario_atividade`
    ADD COLUMN `papel_id` INT NULL COMMENT 'the role people need for this activity, on its prova or queue, or else on the event. It gives nothing by itself: a person does',
    ADD KEY `voluntario_atividade_papel_id_idx` (`papel_id`),
    ADD CONSTRAINT `voluntario_atividade_papel_id` FOREIGN KEY (`papel_id`) REFERENCES `role` (`role_id`) ON DELETE SET NULL;

ALTER TABLE `voluntario_alocacao`
    MODIFY `origem` VARCHAR(12) NOT NULL COMMENT 'selecao, chamada (from the waitlist) or rh (put there by HR)';

ALTER TABLE `voluntario_item`
    MODIFY `tipo` VARCHAR(12) NOT NULL COMMENT 'perguntas, confirmacao or alocacao (the person answers), documento, equipe (staff tick it)';

ALTER TABLE `voluntario_item`
    MODIFY `dias_para_chamados` SMALLINT NULL COMMENT 'somebody called from the waitlist, or sent another allocation, has at least this many days, even after the deadline';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
UPDATE `voluntario_item` SET `ativo` = 0 WHERE `tipo` = 'alocacao';

ALTER TABLE `voluntario_alocacao`
    MODIFY `origem` VARCHAR(12) NOT NULL COMMENT 'selecao, or chamada (from the waitlist)';

ALTER TABLE `voluntario_item`
    MODIFY `tipo` VARCHAR(12) NOT NULL COMMENT 'perguntas or confirmacao (the person answers), documento, equipe (staff tick it)';

ALTER TABLE `voluntario_item`
    MODIFY `dias_para_chamados` SMALLINT NULL COMMENT 'somebody called from the waitlist has at least this many days, even after the deadline';

ALTER TABLE `voluntario_alocacao`
    DROP COLUMN `motivo`,
    DROP FOREIGN KEY `voluntario_alocacao_encerrada_por`,
    DROP KEY `voluntario_alocacao_encerrada_por_idx`,
    DROP COLUMN `encerrada_por`,
    DROP COLUMN `encerrada_motivo`;

ALTER TABLE `voluntario_demanda_mudanca`
    DROP COLUMN `motivo`;

ALTER TABLE `voluntario_atividade`
    DROP FOREIGN KEY `voluntario_atividade_papel_id`,
    DROP KEY `voluntario_atividade_papel_id_idx`,
    DROP COLUMN `papel_id`;

DROP TABLE IF EXISTS `voluntario_papel_dado`;

DROP TABLE IF EXISTS `voluntario_alocacao_resposta`;

DROP TABLE IF EXISTS `voluntario_alocacao_envio`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
