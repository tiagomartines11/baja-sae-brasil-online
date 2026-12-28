<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * People write the same food restriction in many ways. HR gives each text one
 * or more names, and the caterer's list counts by these. Voluntario\Cozinha
 * writes them, and docs/voluntarios.md explains it (BAJAAPP-119).
 *
 * voluntario.read_kitchen goes to platform_admin and to a role of its own. It
 * is a system role, like the two other readers: a list that says "camarão: 1"
 * may be enough to know who it is.
 *
 * It only adds. The same SQL is in baja-infra/mysql/init/19-voluntarios-alocacao.sql
 * for fresh dev databases. Going down deletes the names and the grants of the
 * role. The answers stay.
 */
class PropelMigration_1798770600
{
    public $comment = 'The names of food restrictions for the kitchen (BAJAAPP-119)';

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
CREATE TABLE IF NOT EXISTS `voluntario_cozinha_nome` (
    `envio_id` INT NOT NULL,
    `pergunta_id` INT NOT NULL,
    `nomes_cifrados` TEXT NOT NULL COMMENT 'JSON: one or more names',
    `autor_id` INT NULL COMMENT 'who gave them',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`envio_id`, `pergunta_id`),
    KEY `voluntario_cozinha_nome_autor_id_idx` (`autor_id`),
    CONSTRAINT `voluntario_cozinha_nome_resposta` FOREIGN KEY (`envio_id`, `pergunta_id`) REFERENCES `voluntario_resposta_sigilosa` (`envio_id`, `pergunta_id`) ON DELETE CASCADE,
    CONSTRAINT `voluntario_cozinha_nome_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='What the kitchen calls something a person wrote about food, encrypted. It goes away with the answer. Left out of the nightly backup, like the answers.';

INSERT IGNORE INTO `role` (`code`, `name`, `description`, `is_system`, `allowed_scope_types`) VALUES
  ('volunteer_kitchen_reader', 'Lista da cozinha', 'Ver as restrições alimentares de um evento, com o número de cada uma por dia e sem o nome das pessoas. Cada leitura fica registrada.', 1, 'programa,evento');

INSERT IGNORE INTO `role_permission` (`role_id`, `permission`)
SELECT `role_id`, 'voluntario.read_kitchen' FROM `role` WHERE `code` IN ('volunteer_kitchen_reader', 'platform_admin');

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_create', `role_id`,
       JSON_OBJECT('code', `code`, 'source', 'PropelMigration_1798770600')
FROM `role` WHERE `code` = 'volunteer_kitchen_reader';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'added', JSON_ARRAY('voluntario.read_kitchen'), 'source', 'PropelMigration_1798770600')
FROM `role` WHERE `code` = 'platform_admin';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DELETE `user_role` FROM `user_role` JOIN `role` ON `role`.`role_id` = `user_role`.`role_id`
WHERE `role`.`code` = 'volunteer_kitchen_reader';

DELETE FROM `role` WHERE `code` = 'volunteer_kitchen_reader';

DELETE FROM `role_permission` WHERE `permission` = 'voluntario.read_kitchen';

INSERT INTO `role_audit` (`occurred_at`, `actor_user_id`, `action`, `role_id`, `details`)
SELECT NOW(), NULL, 'role_update', `role_id`,
       JSON_OBJECT('code', `code`, 'removed', JSON_ARRAY('voluntario.read_kitchen'), 'source', 'PropelMigration_1798770600 (down)')
FROM `role` WHERE `code` = 'platform_admin';

DROP TABLE IF EXISTS `voluntario_cozinha_nome`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
