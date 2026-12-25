<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * voluntario_historico is append-only in MySQL itself (BAJAAPP-119), like
 * role_audit (PropelMigration_1793100000, which says what this does not stop).
 *
 * Erasing a person still works: ON DELETE CASCADE does not fire triggers.
 *
 * A migration of its own because creating a trigger while binary logging is
 * on needs SUPER, or log_bin_trust_function_creators=1. Without it MySQL
 * answers error 1419 and stops here: the tables are already in place, and
 * this can simply be run again once the setting is on.
 */
class PropelMigration_1798400100
{
    public $comment = 'voluntario_historico append-only: triggers refusing UPDATE and DELETE (BAJAAPP-119)';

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
CREATE TRIGGER IF NOT EXISTS `voluntario_historico_no_update` BEFORE UPDATE ON `voluntario_historico`
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voluntario_historico is append-only: correct a row by adding another (BAJAAPP-119)';

CREATE TRIGGER IF NOT EXISTS `voluntario_historico_no_delete` BEFORE DELETE ON `voluntario_historico`
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'voluntario_historico is append-only: correct a row by adding another (BAJAAPP-119)';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TRIGGER IF EXISTS `voluntario_historico_no_update`;

DROP TRIGGER IF EXISTS `voluntario_historico_no_delete`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
