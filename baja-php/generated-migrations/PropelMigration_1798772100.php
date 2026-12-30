<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * SAE's staff see HR's pages about volunteers and change nothing (BAJAAPP-155).
 * docs/voluntarios.md, "Who only reads", says what they see.
 *
 * voluntario.read goes to a role of its own. voluntario.manage includes it in
 * the code (Permission::includedIn), so the roles that prepare a selection need
 * no row. platform_admin and program_manager get one because their lists are
 * "everything", which is how the roles page shows them.
 *
 * The role is not a system role: whoever gives roles in a program and may see
 * its volunteers, such as HR, may give it.
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/24-voluntarios-consulta.sql
 * for fresh dev databases. Going down takes the role away from who has it.
 */
class PropelMigration_1798772100
{
    public $comment = 'A role that only reads HR\'s pages about volunteers (BAJAAPP-155)';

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
  ('volunteer_reader', 'Consulta de voluntários', 'Ver as páginas do RH sobre os voluntários, sem mudar nada. Não vê CPF, respostas sobre comida, os motivos e anotações do RH, nem os pedidos de chefes.', 0, 'programa');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read' FROM `role` WHERE `code` IN ('volunteer_reader', 'platform_admin', 'program_manager');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798772100')
FROM `role` WHERE `code` = 'volunteer_reader';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.read'), 'source', 'PropelMigration_1798772100')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE `user_role` FROM `user_role` JOIN `role` ON `role`.`role_id` = `user_role`.`role_id`
WHERE `role`.`code` = 'volunteer_reader';

DELETE FROM `role` WHERE `code` = 'volunteer_reader';

DELETE FROM `role_permission` WHERE `permission` = 'voluntario.read';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('voluntario.read'), 'source', 'PropelMigration_1798772100 (down)')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
