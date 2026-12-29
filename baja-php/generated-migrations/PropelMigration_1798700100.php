<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The permission voluntario.demand and the role activity_leader, "Líder de
 * atividade" (BAJAAPP-119), only rows.
 *
 * The role is given on one activity of a round, a new kind of place
 * (ScopeType::ATIVIDADE), and reaches the activities below it. Whoever has the
 * permission edits the demand there and sees who is allocated.
 *
 * volunteer_hr gets role.grant, to appoint the leaders. Nobody can give more
 * than they have, so it reaches the volunteer roles and no other.
 *
 * Going down also removes the grants of the role.
 */
class PropelMigration_1798700100
{
    public $comment = 'Volunteer demand: permission and role of who leads an activity (BAJAAPP-119)';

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
  ('activity_leader', 'Líder de atividade', 'Demanda de voluntários de uma atividade e das que ficam abaixo dela, e quem foi alocado nelas.', 0, 'atividade');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.demand' FROM `role` WHERE `code` IN ('platform_admin', 'program_manager', 'volunteer_manager', 'volunteer_hr', 'activity_leader');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'role.grant' FROM `role` WHERE `code` IN ('volunteer_hr');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.demand'), 'source', 'PropelMigration_1798700100')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager', 'volunteer_manager');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.demand', 'role.grant'), 'source', 'PropelMigration_1798700100')
FROM `role` WHERE `code` IN ('volunteer_hr');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798700100')
FROM `role` WHERE `code` IN ('activity_leader');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE `user_role` FROM `user_role` JOIN `role` ON `role`.`role_id` = `user_role`.`role_id`
WHERE `role`.`code` = 'activity_leader';

DELETE FROM `role` WHERE `code` = 'activity_leader';

DELETE FROM `role_permission` WHERE `permission` = 'voluntario.demand';

DELETE `role_permission` FROM `role_permission` JOIN `role` ON `role`.`role_id` = `role_permission`.`role_id`
WHERE `role`.`code` = 'volunteer_hr' AND `role_permission`.`permission` = 'role.grant';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('voluntario.demand'), 'source', 'PropelMigration_1798700100 (down)')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager', 'volunteer_manager');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('voluntario.demand', 'role.grant'), 'source', 'PropelMigration_1798700100 (down)')
FROM `role` WHERE `code` IN ('volunteer_hr');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
