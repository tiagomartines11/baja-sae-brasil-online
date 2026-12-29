<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * Volunteer e-mails that leave within seconds: which goes first (prioridade),
 * and whether the service that sends them is running
 * (voluntario_email_servico). docs/voluntarios.md explains it (BAJAAPP-158).
 *
 * What is waiting gets the place it would have now, so 300 invitations put in
 * the queue before this do not stand in front of anybody. The old code does
 * not know the column and goes on as before.
 *
 * The same tables are in baja-infra/mysql/init/23-voluntarios-emails.sql for
 * fresh dev databases. Going down loses no e-mail.
 */
class PropelMigration_1798773001
{
    public $comment = 'Volunteer e-mails: urgent ones first (BAJAAPP-158)';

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
ALTER TABLE `voluntario_email`
    ADD COLUMN `prioridade` TINYINT NOT NULL DEFAULT 3 COMMENT '1 goes first: see Fila' AFTER `estado`,
    ADD KEY `voluntario_email_vez_idx` (`estado`, `prioridade`, `enviar_apos`);

UPDATE `voluntario_email` e JOIN `voluntario_email_modelo` m USING (`modelo_id`)
SET e.`prioridade` = CASE
    WHEN m.`codigo` IN ('link_conta', 'confirmar_email') THEN 1
    WHEN m.`codigo` IN ('alocacao', 'inclusao') OR e.`chave` LIKE 'chamada:%' THEN 2
    WHEN m.`codigo` IN ('convite', 'lembrete') THEN 4
    ELSE 3 END
WHERE e.`estado` = 'pendente';

CREATE TABLE IF NOT EXISTS `voluntario_email_servico` (
    `servico_id` TINYINT NOT NULL COMMENT 'always 1: there is one service',
    `visto_em` DATETIME NOT NULL COMMENT 'it says every few seconds that it is there',
    `recusando_desde` DATETIME NULL COMMENT 'the mail server refuses everything since then',
    PRIMARY KEY (`servico_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Whether the volunteer e-mails are leaving.';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `voluntario_email_servico`;

ALTER TABLE `voluntario_email`
    DROP KEY `voluntario_email_vez_idx`,
    DROP COLUMN `prioridade`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
