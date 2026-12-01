<?php

declare(strict_types=1);

namespace Frootbox\Ext\Core\FrootboxDe\Migrations;

class Version000200 extends \Frootbox\AbstractMigration
{
    protected $description = 'Merkt sich, welche Benutzer sich über frootbox.de anmelden.';

    public function up(): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS `frootboxde_identities` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `date` DATETIME NOT NULL,
            `updated` DATETIME NOT NULL,
            `userId` INT NOT NULL,
            `issuer` VARCHAR(255) NOT NULL,
            `subject` VARCHAR(255) NOT NULL,
            `managed` TINYINT(1) NOT NULL DEFAULT 0,
            `blocked` TINYINT(1) NOT NULL DEFAULT 0,
            `lastUsed` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `issuer_subject` (`issuer`, `subject`),
            UNIQUE KEY `user` (`userId`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;');
    }
}
