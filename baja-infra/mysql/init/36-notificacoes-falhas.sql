-- Failures of a phone, and the index of the last call of a queue
-- (BAJAAPP-167), for the dev database.
--
-- Runs once, on the first boot of the mysql container, after 35. Leaves the
-- database as PropelMigration_1799660000 leaves an existing one, and records
-- that migration as applied so `propel migration:migrate` does not run it again.

USE baja_resultados;

-- >>> DDL
ALTER TABLE `push_aparelho`
  ADD `falhas` SMALLINT UNSIGNED DEFAULT 0 NOT NULL,
  ADD `falha_desde` BIGINT NULL,
  ADD `recebeu_em` BIGINT NULL;

ALTER TABLE `senha`
  ADD KEY `senha_chamada` (`evento_id`, `fila_id`, `chamada_em`);
-- <<< DDL

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1799660000);
