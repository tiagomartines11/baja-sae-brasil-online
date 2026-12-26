<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The head judge may add lap counters and pit loggers on their prova
 * (BAJAAPP-116, found on staging).
 *
 * Written by hand: no table changes, only rows.
 *
 * head_judge gets contagem.count and contagem.pit_log. Without them, a head
 * judge of a lap-counted prova could not give "Contador de voltas" or
 * "Registro de box" on the role page: nobody may hand out a permission they
 * do not hold themselves (RoleGranting, rule 4). The event and program
 * managers above them already hold both. A head judge may now also open
 * the counting and pit log pages of their prova, as an event manager can.
 *
 * The role's description says so, and one role_audit row (role_update)
 * records the change, as PropelMigration_1793120000 did.
 *
 * The same SQL is in baja-infra/mysql/init/14-head-judge-counting.sql for
 * fresh dev databases, and that file records this version as applied.
 *
 * Tests: tests/Rbac/Db/MigrationDataTest.php (the roles as planned, and
 * which roles each one can hand out).
 */
class PropelMigration_1798300000
{
    public $comment = 'head_judge gets contagem.count and contagem.pit_log, to add lap counters and pit loggers (BAJAAPP-116)';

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
SELECT `role_id`, 'contagem.count' FROM `role` WHERE `code` = 'head_judge'
UNION ALL SELECT `role_id`, 'contagem.pit_log' FROM `role` WHERE `code` = 'head_judge';

UPDATE `role` SET `description` = 'Lança notas e controla a contagem numa prova, e pode dar nela os papéis de juiz, contador de voltas e registro de box.'
WHERE `code` = 'head_judge';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('contagem.count', 'contagem.pit_log'), 'source', 'PropelMigration_1798300000')
FROM `role` WHERE `code` = 'head_judge';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /**
     * Takes the two permissions away again and puts the old description
     * back. The role_audit row stays (the triggers keep it); a second one
     * records the removal.
     */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE rp FROM `role_permission` rp JOIN `role` r ON r.`role_id` = rp.`role_id`
WHERE r.`code` = 'head_judge' AND rp.`permission` IN ('contagem.count', 'contagem.pit_log');

UPDATE `role` SET `description` = 'Lança notas e controla a contagem numa prova, e pode dar o papel de juiz nela.'
WHERE `code` = 'head_judge';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('contagem.count', 'contagem.pit_log'), 'source', 'PropelMigration_1798300000 (down)')
FROM `role` WHERE `code` = 'head_judge';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
