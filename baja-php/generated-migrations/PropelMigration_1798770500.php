<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The day before the event, somebody who never signed up has to work. HR puts
 * them in the round, and it stays written who did it and why.
 * Voluntario\Inclusoes writes it, and docs/voluntarios.md explains it
 * (BAJAAPP-119).
 *
 * voluntario.include_late goes to platform_admin and to a role of its own, and
 * to no other: a platform admin gives it first. It is not a system role, so
 * after that the usual rules of delegation count.
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/19-voluntarios-alocacao.sql
 * for fresh dev databases. Going down deletes who was included and why (they
 * stay in the round, with no mark), and the grants of the role.
 */
class PropelMigration_1798770500
{
    public $comment = 'Somebody HR puts in a round without a sign-up (BAJAAPP-119)';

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
CREATE TABLE IF NOT EXISTS `voluntario_inclusao` (
    `inclusao_id` INT NOT NULL AUTO_INCREMENT,
    `candidatura_id` INT NOT NULL,
    `autor_id` INT NULL COMMENT 'who did it',
    `motivo` VARCHAR(500) NOT NULL COMMENT 'why, and what they confirmed. Only HR reads it',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`inclusao_id`),
    KEY `voluntario_inclusao_candidatura_id_idx` (`candidatura_id`),
    KEY `voluntario_inclusao_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_inclusao_candidatura_id` FOREIGN KEY (`candidatura_id`) REFERENCES `voluntario_candidatura` (`candidatura_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_inclusao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Who HR put in a round, after its result, without a sign-up of their own. The lists mark them. Rows are only added.';

ALTER TABLE `pessoa_link`
    MODIFY `finalidade` VARCHAR(12) NOT NULL COMMENT 'convite, conta or inclusao (complete the registration)';

ALTER TABLE `pessoa_duplicata`
    MODIFY `sinais` VARCHAR(100) NOT NULL COMMENT 'codes only: nome, email, telefone, cpf, usuario_forum';

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_late_includer', 'Inclusão de última hora', 'Dar lugar em um evento a quem não se inscreveu, depois do resultado. Só vale junto com um papel de gestão de voluntários.', 0, 'programa');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.include_late' FROM `role` WHERE `code` IN ('volunteer_late_includer', 'platform_admin');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798770500')
FROM `role` WHERE `code` = 'volunteer_late_includer';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.include_late'), 'source', 'PropelMigration_1798770500')
FROM `role` WHERE `code` = 'platform_admin';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE `user_role` FROM `user_role` JOIN `role` ON `role`.`role_id` = `user_role`.`role_id`
WHERE `role`.`code` = 'volunteer_late_includer';

DELETE FROM `role` WHERE `code` = 'volunteer_late_includer';

DELETE FROM `role_permission` WHERE `permission` = 'voluntario.include_late';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('voluntario.include_late'), 'source', 'PropelMigration_1798770500 (down)')
FROM `role` WHERE `code` = 'platform_admin';

DROP TABLE IF EXISTS `voluntario_inclusao`;

ALTER TABLE `pessoa_link`
    MODIFY `finalidade` VARCHAR(12) NOT NULL COMMENT 'convite or conta';

ALTER TABLE `pessoa_duplicata`
    MODIFY `sinais` VARCHAR(100) NOT NULL COMMENT 'codes only: nome, email, cpf, usuario_forum';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
