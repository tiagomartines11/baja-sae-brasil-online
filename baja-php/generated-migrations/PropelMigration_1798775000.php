<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * People and their forum accounts (BAJAAPP-162):
 *
 *   - each appointment of a leader remembers the role it gave;
 *   - each address remembers the account that brought it;
 *   - an account can be taken off a record for good;
 *   - each correction HR makes to an address is written down.
 *
 * It only adds, and fills in what can be known about what is already there:
 * the roles the leaders have now, and the addresses that came with or after
 * the account that is connected now. The same is in
 * baja-infra/mysql/init/25-voluntarios-contas.sql for fresh dev databases.
 * docs/voluntarios.md explains it.
 */
class PropelMigration_1798775000
{
    public $comment = 'People and their forum accounts (BAJAAPP-162)';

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
ALTER TABLE `voluntario_atividade_lider`
    ADD COLUMN `grant_id` BIGINT NULL COMMENT 'the role this appointment gave, in user_role: taking the lead away ends this one, whoever has an account today. Empty: they had no account',
    ADD KEY `voluntario_atividade_lider_grant_id_idx` (`grant_id`),
    ADD CONSTRAINT `voluntario_atividade_lider_grant_id` FOREIGN KEY (`grant_id`) REFERENCES `user_role` (`grant_id`) ON DELETE SET NULL;

ALTER TABLE `pessoa_email`
    ADD COLUMN `trazido_por_conta` INT NULL COMMENT 'forum user id of the account that brought this address. Empty: it was on file in another way';

ALTER TABLE `pessoa_conta_mudanca`
    MODIFY COLUMN `acao` VARCHAR(12) NOT NULL COMMENT 'conectada, desconectada, or separada: this account never connects to this record again',
    ADD COLUMN `email_antes_id` INT NULL COMMENT 'which address was the main one before this account, in pessoa_email. It may not exist any more';

CREATE TABLE IF NOT EXISTS `pessoa_email_correcao` (
    `correcao_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `email_antigo` VARCHAR(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL COMMENT 'the address there was, which is told that it was changed. Empty: the record had none',
    `motivo` VARCHAR(500) NOT NULL COMMENT 'only HR reads it',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    PRIMARY KEY (`correcao_id`),
    KEY `pessoa_email_correcao_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_email_correcao_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_email_correcao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_email_correcao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Each time HR corrected the address of a record that has no forum account.';

UPDATE `voluntario_atividade_lider` l
JOIN `pessoa` p ON p.`pessoa_id` = l.`pessoa_id`
JOIN (
    SELECT g.`user_id`, CAST(g.`scope_id` AS UNSIGNED) AS `atividade_id`, MAX(g.`grant_id`) AS `grant_id`
    FROM `user_role` g JOIN `role` r ON r.`role_id` = g.`role_id`
    WHERE r.`code` = 'activity_leader' AND g.`scope_type` = 'atividade' AND g.`revoked_at` IS NULL
    GROUP BY g.`user_id`, CAST(g.`scope_id` AS UNSIGNED)
) dado ON dado.`user_id` = p.`user_id` AND dado.`atividade_id` = l.`atividade_id`
SET l.`grant_id` = dado.`grant_id`;

UPDATE `pessoa_email` e
JOIN `pessoa` p ON p.`pessoa_id` = e.`pessoa_id`
JOIN (
    SELECT `pessoa_id`, `forum_user_id`, MAX(`criado_em`) AS `desde`
    FROM `pessoa_conta_mudanca` WHERE `acao` = 'conectada' GROUP BY `pessoa_id`, `forum_user_id`
) ligada ON ligada.`pessoa_id` = p.`pessoa_id` AND ligada.`forum_user_id` = p.`forum_user_id`
SET e.`trazido_por_conta` = p.`forum_user_id`
WHERE e.`criado_em` >= ligada.`desde`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `pessoa_email_correcao`;

ALTER TABLE `pessoa_conta_mudanca`
    MODIFY COLUMN `acao` VARCHAR(12) NOT NULL COMMENT 'conectada or desconectada',
    DROP COLUMN `email_antes_id`;

ALTER TABLE `pessoa_email`
    DROP COLUMN `trazido_por_conta`;

ALTER TABLE `voluntario_atividade_lider`
    DROP FOREIGN KEY `voluntario_atividade_lider_grant_id`,
    DROP KEY `voluntario_atividade_lider_grant_id_idx`,
    DROP COLUMN `grant_id`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
