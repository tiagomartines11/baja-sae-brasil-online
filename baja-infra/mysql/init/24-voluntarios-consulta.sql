-- ============================================================
-- A role that only reads HR's pages about volunteers (BAJAAPP-155). The same
-- as PropelMigration_1798772100.php in baja-php/generated-migrations; this
-- file is for fresh dev databases. docs/voluntarios.md, "Who only reads".
-- ============================================================
SET NAMES utf8mb4;
USE baja_resultados;

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_reader', 'Consulta de voluntários', 'Ver as páginas do RH sobre os voluntários, sem mudar nada. Não vê CPF, respostas sobre comida, os motivos e anotações do RH, nem os pedidos de chefes.', 0, 'programa');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read' FROM `role` WHERE `code` IN ('volunteer_reader', 'platform_admin', 'program_manager');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798772100')
FROM `role` WHERE `code` = 'volunteer_reader';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.read'), 'source', 'PropelMigration_1798772100')
FROM `role` WHERE `code` IN ('platform_admin', 'program_manager');
