-- user.forum_user_id: whose row it is (docs/rbac.md), for the dev database.
--
-- Runs once, on the first boot of the mysql container. The same SQL as
-- PropelMigration_1799650000, which it records as applied. It also ties the
-- users of the dev seed (05-seed-baja-resultados.sql) to their forum accounts
-- (03-seed-phpbb-baja.sql), which on a server scripts/vincular-contas.php does.
-- By hand, because CI loads this file without the forum's database.

USE baja_resultados;

ALTER TABLE `user`
  ADD `forum_user_id` INT UNSIGNED NULL,
  ADD UNIQUE KEY `user_forum_user_unique` (`forum_user_id`);

UPDATE `user` SET `forum_user_id` = CASE `username`
    WHEN 'superadmin' THEN 2
    WHEN 'juiz1' THEN 58
    WHEN 'juiz2' THEN 59
    WHEN 'capitao1' THEN 60
    WHEN 'capitao2' THEN 61
    WHEN 'equipe1' THEN 62
    WHEN 'equipe2' THEN 63
END;

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES (NULL, 1799650000);
