<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * user.forum_user_id: the number of the forum account a row belongs to.
 *
 * Written by hand. It only adds an empty column, so the code before it may go
 * on running, and may come back after it. Empty means that the row is nobody's
 * yet and gives no access: scripts/vincular-contas.php fills it in, and has to
 * run before the code that needs it (docs/rbac.md, "Whose row is it").
 *
 * The same SQL is in baja-infra/mysql/init/34-user-conta-forum.sql for fresh
 * dev databases.
 *
 * Tests: tests/Rbac/Db/ForumNumberMigrationTest.php (there and back).
 */
class PropelMigration_1799650000
{
    public $comment = 'user.forum_user_id, the forum account of each user (BAJAAPP-161)';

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
ALTER TABLE `user`
  ADD `forum_user_id` INT UNSIGNED NULL,
  ADD UNIQUE KEY `user_forum_user_unique` (`forum_user_id`);
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    /** Forgets every number: only to undo the whole change, never to go back to the code before it. */
    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `user`
  DROP KEY `user_forum_user_unique`,
  DROP `forum_user_id`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
