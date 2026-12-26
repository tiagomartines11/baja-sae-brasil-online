-- contagem.count and contagem.pit_log for head_judge (BAJAAPP-116), for the
-- dev database.
--
-- Runs once, on the first boot of the mysql container, after 13. The same
-- SQL as PropelMigration_1798300000 (which explains the change), and
-- records that migration as applied so `propel migration:migrate` on a
-- fresh dev database does not run it again.

USE baja_resultados;

-- The file is UTF-8 and the role description below contains accented text.
SET NAMES utf8mb4;

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'contagem.count' FROM `role` WHERE `code` = 'head_judge'
UNION ALL SELECT `role_id`, 'contagem.pit_log' FROM `role` WHERE `code` = 'head_judge';

UPDATE `role` SET `description` = 'Lança notas e controla a contagem numa prova, e pode dar nela os papéis de juiz, contador de voltas e registro de box.'
WHERE `code` = 'head_judge';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('contagem.count', 'contagem.pit_log'), 'source', 'PropelMigration_1798300000')
FROM `role` WHERE `code` = 'head_judge';

INSERT INTO `propel_migration` (`execution_datetime`, `version`) VALUES
  (NULL, 1798300000);
