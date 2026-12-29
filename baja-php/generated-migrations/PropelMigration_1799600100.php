<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * equipe_permanente.manage, for the registry of permanent teams (BAJAAPP-13).
 *
 * Written by hand: no table changes, only rows.
 *
 * Given to platform_admin and program_manager. It is asked at a program
 * (Baja\Rbac\Permission\Permission): the teams of BAJA are changed by who
 * manages BAJA, not by who manages one of its events or a region.
 *
 * One role_audit row per role records the change, as PropelMigration_1793120000
 * did for programa.manage. Code that does not know a permission ignores it, so
 * this may run before the new code, and the old code may come back after it.
 *
 * The same SQL is in baja-infra/mysql/init/33-equipes.sql for fresh dev
 * databases.
 *
 * Tests: tests/Rbac/Db/MigrationDataTest.php (the roles as planned),
 * tests/Equipes/Db/EquipesMigrationTest.php (there and back).
 */
class PropelMigration_1799600100
{
    public $comment = 'equipe_permanente.manage for platform_admin and program_manager (BAJAAPP-13)';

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
INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'equipe_permanente.manage' FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('equipe_permanente.manage'), 'source', 'PropelMigration_1799600100')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /**
     * Takes the permission away again. The role_audit rows stay (the triggers
     * keep them); new ones record the removal.
     */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE FROM `role_permission` WHERE `permission` = 'equipe_permanente.manage';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('equipe_permanente.manage'), 'source', 'PropelMigration_1799600100 (down)')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
