<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The permission voluntario.approve and the role volunteer_hr, "RH de
 * voluntários" (BAJAAPP-119), only rows.
 *
 * Approving registrations, deciding about candidates, approving a selection and
 * publishing it. Of the roles that existed, only platform_admin gets it:
 * program_manager and volunteer_manager see and prepare, and do not decide.
 * Not a system role: nobody can give a role that has more than they have, so
 * none of those two can give this one.
 *
 * Going down also removes the grants of the role.
 */
class PropelMigration_1798600100
{
    public $comment = 'Volunteer approval: permission and role (BAJAAPP-119)';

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
  ('volunteer_hr', 'RH de voluntários', 'Cadastro e inscrições de voluntários do programa, com a decisão: aprovar cadastros, decidir sobre candidatos, aprovar e publicar a seleção.', 0, 'programa');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.manage' FROM `role` WHERE `code` = 'volunteer_hr';

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.approve' FROM `role` WHERE `code` IN ('volunteer_hr', 'platform_admin');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.approve'), 'source', 'PropelMigration_1798600100')
FROM `role` WHERE `code` = 'platform_admin';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798600100')
FROM `role` WHERE `code` = 'volunteer_hr';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE `user_role` FROM `user_role` JOIN `role` ON `role`.`role_id` = `user_role`.`role_id`
WHERE `role`.`code` = 'volunteer_hr';

DELETE FROM `role` WHERE `code` = 'volunteer_hr';

DELETE FROM `role_permission` WHERE `permission` = 'voluntario.approve';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('voluntario.approve'), 'source', 'PropelMigration_1798600100 (down)')
FROM `role` WHERE `code` = 'platform_admin';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
