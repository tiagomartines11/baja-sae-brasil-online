-- ============================================================
-- Volunteer e-mails that leave within seconds (BAJAAPP-158): which goes
-- first, and whether the service that sends them is running. The same as
-- baja-php/generated-migrations/PropelMigration_1798773001.php; this file is
-- for fresh dev databases. Explained in docs/voluntarios.md.
-- ============================================================
USE baja_resultados;

ALTER TABLE `voluntario_email`
    ADD COLUMN `prioridade` TINYINT NOT NULL DEFAULT 3 COMMENT '1 goes first: see Fila' AFTER `estado`,
    ADD KEY `voluntario_email_vez_idx` (`estado`, `prioridade`, `enviar_apos`);

CREATE TABLE IF NOT EXISTS `voluntario_email_servico` (
    `servico_id` TINYINT NOT NULL COMMENT 'always 1: there is one service',
    `visto_em` DATETIME NOT NULL COMMENT 'it says every few seconds that it is there',
    `recusando_desde` DATETIME NULL COMMENT 'the mail server refuses everything since then',
    PRIMARY KEY (`servico_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Whether the volunteer e-mails are leaving.';

-- Written down as applied, or `propel migration:migrate` would add the column again and stop.
INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798773001);
