<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231100000_CookingBases extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'le plat dépend aussi de sa base : viande, œuf, miel, fruit...';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS cooking_bases (
            code VARCHAR(32) NOT NULL PRIMARY KEY,
            label VARCHAR(64) NOT NULL,
            position INT NOT NULL DEFAULT 0 COMMENT 'of the bases in the pot, the first one names the dish'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql("ALTER TABLE cooking_ingredients ADD COLUMN IF NOT EXISTS base VARCHAR(32) NULL COMMENT 'cooking_bases.code'");
        $this->addSql("ALTER TABLE cooking_dishes ADD COLUMN IF NOT EXISTS base VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'cooking_bases.code; empty: when no dish is made for the base of the pot'");
        $this->addSql('ALTER TABLE cooking_dishes DROP INDEX IF EXISTS uq_cooking_dishes');
        $this->addSql('ALTER TABLE cooking_dishes ADD UNIQUE KEY uq_cooking_dishes (kind, flavour, base, strength)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM cooking_dishes WHERE base <> ''");
        $this->addSql('ALTER TABLE cooking_dishes DROP INDEX IF EXISTS uq_cooking_dishes');
        $this->addSql('ALTER TABLE cooking_dishes DROP COLUMN IF EXISTS base');
        $this->addSql('ALTER TABLE cooking_dishes ADD UNIQUE KEY uq_cooking_dishes (kind, flavour, strength)');
        $this->addSql('ALTER TABLE cooking_ingredients DROP COLUMN IF EXISTS base');
        $this->addSql('DROP TABLE IF EXISTS cooking_bases');
    }
}
