<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * HR sets up an event of volunteers on screen, from a previous one
 * (BAJAAPP-134). docs/voluntarios.md, "Setting up an event on screen".
 *
 * An event may have more than one campaign: one for graduates, one for
 * students. Until each is linked to an event of the system, nothing says that
 * they belong together, so evento_nome does.
 *
 * An activity cannot point at a prova before its round has an event (MySQL
 * refuses it), so a copy forgets which one it was. copiada_de_id remembers
 * where to look when HR links the event: Voluntario\Rodadas::vincularEvento().
 *
 * It only adds, and both start empty. The same SQL is at the end of
 * baja-infra/mysql/init/20-voluntarios-ajustes.sql, for fresh dev databases.
 */
class PropelMigration_1798771000
{
    public $comment = 'The name of an event of volunteers, and which round a round was copied from (BAJAAPP-134)';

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
ALTER TABLE `voluntario_campanha`
    ADD COLUMN `evento_nome` VARCHAR(120) NULL COMMENT 'the event it is part of, as HR calls it: "Nacional 2028". Campaigns of one program with the same name are shown together. Empty: the ones of the same linked event are';

ALTER TABLE `voluntario_rodada`
    ADD COLUMN `copiada_de_id` INT NULL COMMENT 'the round this one was copied from: it says which prova or queue each activity had last time',
    ADD KEY `voluntario_rodada_copiada_de_id_idx` (`copiada_de_id`),
    ADD CONSTRAINT `voluntario_rodada_copiada_de_id` FOREIGN KEY (`copiada_de_id`) REFERENCES `voluntario_rodada` (`rodada_id`) ON DELETE SET NULL;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
ALTER TABLE `voluntario_rodada`
    DROP FOREIGN KEY `voluntario_rodada_copiada_de_id`,
    DROP KEY `voluntario_rodada_copiada_de_id_idx`,
    DROP COLUMN `copiada_de_id`;

ALTER TABLE `voluntario_campanha`
    DROP COLUMN `evento_nome`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
