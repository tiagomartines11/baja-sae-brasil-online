<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Permissions and roles for volunteers (BAJAAPP-119), only rows.
 *
 * voluntario.manage goes to platform_admin, program_manager and the new role
 * volunteer_manager. voluntario.read_cpf and voluntario.read_sensitive go to
 * platform_admin and to one new role each. Those two are system roles, so only
 * a platform admin can give access to CPFs or to sensitive answers: a program
 * manager who was given one of them cannot pass it on. Two roles, because
 * whoever orders the meals has no reason to read CPFs.
 *
 * Going down also removes the grants of these three roles.
 */
class PropelMigration_1798400200
{
    public $comment = 'Volunteer permissions and roles (BAJAAPP-119)';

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
INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_manager', 'Gestor de voluntários', 'Cadastro, inscrições e histórico de voluntários do programa ou evento.', 0, 'programa,evento'),
  ('volunteer_cpf_reader', 'Leitura de CPF de voluntários', 'Ver o CPF completo de voluntários. Cada leitura fica registrada.', 1, 'programa,evento'),
  ('volunteer_sensitive_reader', 'Leitura de dados sensíveis de voluntários', 'Ver respostas sensíveis e motivos de situação de voluntários. Cada leitura fica registrada.', 1, 'programa,evento');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'volunteer_manager';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_cpf' FROM `role` WHERE `code` = 'volunteer_cpf_reader';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_sensitive' FROM `role` WHERE `code` = 'volunteer_sensitive_reader';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'platform_admin';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_cpf' FROM `role` WHERE `code` = 'platform_admin';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_sensitive' FROM `role` WHERE `code` = 'platform_admin';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.manage', 'voluntario.read_cpf', 'voluntario.read_sensitive'), 'source', 'PropelMigration_1798400200')
FROM `role` WHERE `code` = 'platform_admin';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'program_manager';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.manage'), 'source', 'PropelMigration_1798400200')
FROM `role` WHERE `code` = 'program_manager';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798400200')
FROM `role` WHERE `code` IN ('volunteer_manager', 'volunteer_cpf_reader', 'volunteer_sensitive_reader');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE `user_role` FROM `user_role` JOIN `role` ON `role`.`role_id` = `user_role`.`role_id`
WHERE `role`.`code` IN ('volunteer_manager', 'volunteer_cpf_reader', 'volunteer_sensitive_reader');

DELETE FROM `role` WHERE `code` IN ('volunteer_manager', 'volunteer_cpf_reader', 'volunteer_sensitive_reader');

DELETE FROM `role_permission` WHERE `permission` LIKE 'voluntario.%';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('voluntario.*'), 'source', 'PropelMigration_1798400200 (down)')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
