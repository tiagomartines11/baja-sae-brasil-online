-- ============================================================
-- Volunteer e-mails that leave within seconds (BAJAAPP-158): which goes
-- first, whether the service that sends them is running, and the limit of a
-- day. The same as PropelMigration_1798773001.php and 1798773002 in
-- baja-php/generated-migrations; this file is for fresh dev databases. Explained in docs/voluntarios.md.
-- ============================================================
USE baja_resultados;

ALTER TABLE `voluntario_email`
    ADD COLUMN `prioridade` TINYINT NOT NULL DEFAULT 3 COMMENT '1 goes first: see Fila' AFTER `estado`,
    ADD KEY `voluntario_email_vez_idx` (`estado`, `prioridade`, `enviar_apos`),
    ADD KEY `voluntario_email_enviado_em_idx` (`enviado_em`);

CREATE TABLE IF NOT EXISTS `voluntario_email_servico` (
    `servico_id` TINYINT NOT NULL COMMENT 'always 1: there is one service',
    `visto_em` DATETIME NOT NULL COMMENT 'it says every few seconds that it is there',
    `recusando_desde` DATETIME NULL COMMENT 'the mail server refuses everything since then',
    `limite` VARCHAR(10) NULL COMMENT 'the limit of the day: servidor, cota or reserva, see EstadoServico',
    `limite_desde` DATETIME NULL,
    `tentar_em` DATETIME NULL COMMENT 'after the mail server said that it was reached',
    PRIMARY KEY (`servico_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Whether the volunteer e-mails are leaving.';

-- Written down as applied, or `propel migration:migrate` would add the columns again and stop.
INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798773001),
  (NULL, 1798773002);
