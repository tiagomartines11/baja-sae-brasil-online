<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The record of every change (BAJAAPP-141): who, when and what, for whatever
 * has no history of its own. docs/voluntarios.md explains it, in "The record
 * of every change".
 *
 * IT HAS A TRIGGER, so the application's account can only create it with
 * log_bin_trust_function_creators=1. Without it MySQL refuses with error
 * 1419, after the table and before the trigger: turn it on and migrate again.
 * The steps are in docs/voluntarios.md, "Deploying".
 *
 * Going back loses the record.
 *
 * The same SQL is in baja-infra/mysql/init/20-voluntarios-ajustes.sql for
 * fresh dev databases.
 */
class PropelMigration_1798770200
{
    public $comment = 'The record of every change (BAJAAPP-141)';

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
CREATE TABLE IF NOT EXISTS `voluntario_registro` (
    `registro_id` BIGINT NOT NULL AUTO_INCREMENT,
    `criado_em` DATETIME NOT NULL,
    `dentro_de_id` BIGINT NULL COMMENT 'the load of a file that made this change: the row that has the file',
    `quem` VARCHAR(12) NOT NULL COMMENT 'usuario: somebody of the staff, in autor_id; pessoa: the person in pessoa_id, on their own page; sistema: nobody, a command that runs by itself or was run without --autor; desconhecido: a page or a service forgot to say who, which is a mistake in the code',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `comando` VARCHAR(40) NULL COMMENT 'the command it was done with. Empty: a page',
    `acao` VARCHAR(40) NOT NULL COMMENT 'what about, and what happened: rodada.mudar',
    `alvo` VARCHAR(200) NULL COMMENT 'which one, by its codes, which never change',
    `programa_id` VARCHAR(16) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL,
    `pessoa_id` INT NULL COMMENT 'the person it is about, if any',
    `campos` JSON NOT NULL COMMENT 'each field that changed: entrou (it was empty), mudou or saiu',
    `antes` JSON NULL COMMENT 'the values before, only of settings: never what a person told us, nor a secret',
    `depois` JSON NULL,
    PRIMARY KEY (`registro_id`),
    KEY `voluntario_registro_criado_em_idx` (`criado_em`),
    KEY `voluntario_registro_dentro_de_id_idx` (`dentro_de_id`),
    KEY `voluntario_registro_autor_id_idx` (`autor_id`),
    KEY `voluntario_registro_programa_id_idx` (`programa_id`),
    KEY `voluntario_registro_pessoa_id_idx` (`pessoa_id`),
    CONSTRAINT `voluntario_registro_dentro_de_id` FOREIGN KEY (`dentro_de_id`) REFERENCES `voluntario_registro` (`registro_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_registro_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_registro_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programa` (`programa_id`) ON DELETE SET NULL,
    CONSTRAINT `voluntario_registro_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Every change that has no history of its own. Rows are only added: MySQL refuses UPDATE (trigger). They go with the person, or after a period (Retencao).';

CREATE TRIGGER IF NOT EXISTS `voluntario_registro_no_update` BEFORE UPDATE ON `voluntario_registro`
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voluntario_registro is append-only: a row says what happened, and never changes (BAJAAPP-141)';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `voluntario_registro`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
