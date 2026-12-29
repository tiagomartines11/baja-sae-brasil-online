<?php
use Propel\Generator\Manager\MigrationManager;

/**
 * The photo of a volunteer (BAJAAPP-141): which store its files are in, the
 * ones HR removed, and whether a program asks for it. docs/voluntarios.md
 * explains it, in "Photos".
 *
 * It only adds. Going back forgets where the photos are: their files stay in
 * the folder until the daily clean-up.
 *
 * The same SQL is in baja-infra/mysql/init/20-voluntarios-ajustes.sql for
 * fresh dev databases.
 */
class PropelMigration_1798770100
{
    public $comment = 'The photo of a volunteer (BAJAAPP-141)';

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
ALTER TABLE `voluntario_programa`
    ADD COLUMN `foto` VARCHAR(20) NULL COMMENT 'obrigatoria: needed to send the registration; opcional. Empty: not asked for' AFTER `regras_texto_id`;

CREATE TABLE IF NOT EXISTS `pessoa_foto` (
    `foto_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `armazem` VARCHAR(40) NOT NULL COMMENT 'the store the files are in, by its name in the server configuration (ARMAZENS)',
    `codigo` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'random, another one for each photo. The files are called after it',
    `bytes` INT NOT NULL COMMENT 'of the large and the small one together',
    `enviada_em` DATETIME NOT NULL,
    PRIMARY KEY (`foto_id`),
    UNIQUE KEY `pessoa_foto_pessoa_id_unique` (`pessoa_id`),
    UNIQUE KEY `pessoa_foto_codigo_unique` (`codigo`),
    CONSTRAINT `pessoa_foto_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Where the photo of a person is. The pictures are files, and never in the database.';

CREATE TABLE IF NOT EXISTS `pessoa_foto_remocao` (
    `remocao_id` INT NOT NULL AUTO_INCREMENT,
    `pessoa_id` INT NOT NULL,
    `motivo` VARCHAR(500) NOT NULL COMMENT 'written for the person, who reads it',
    `autor_id` INT NULL COMMENT 'who did it, empty when that login is deleted',
    `criado_em` DATETIME NOT NULL,
    `trocada_em` DATETIME NULL COMMENT 'when the person sent another photo. Empty: they are still asked for one',
    PRIMARY KEY (`remocao_id`),
    KEY `pessoa_foto_remocao_pessoa_id_idx` (`pessoa_id`),
    KEY `pessoa_foto_remocao_autor_id_idx` (`autor_id`),
    CONSTRAINT `pessoa_foto_remocao_pessoa_id` FOREIGN KEY (`pessoa_id`) REFERENCES `pessoa` (`pessoa_id`) ON DELETE CASCADE,
    CONSTRAINT `pessoa_foto_remocao_autor_id` FOREIGN KEY (`autor_id`) REFERENCES `user` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Each photo that HR removed, and why.';
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }

    public function getDownSQL(): array
    {
        $connection_resultados = <<< 'EOT'
DROP TABLE IF EXISTS `pessoa_foto_remocao`;

DROP TABLE IF EXISTS `pessoa_foto`;

ALTER TABLE `voluntario_programa`
    DROP COLUMN `foto`;
EOT;

        return [
            'resultados' => $connection_resultados,
        ];
    }
}
