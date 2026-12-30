<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** What the map editor's « Biome auto » reads a ground, an element, a tree or a background image as. */
final class Version20261230110000_BiomeAutoRules extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biome_auto_rules : le type de biome que donne chaque sol, élément, arbre ou image de fond ; biome_types.smallest_patch';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS biome_auto_rules (
            plan VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Vide : tous les plans ; sinon une exception pour ce plan',
            kind ENUM('ground', 'element', 'tree', 'background') NOT NULL,
            name VARCHAR(255) NOT NULL,
            biome_type_id INT DEFAULT NULL COMMENT 'NULL : à ignorer',
            follows_trees TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Sous assez d''arbres, le type est celui des arbres',
            PRIMARY KEY (plan, kind, name),
            CONSTRAINT fk_biome_auto_rules_type FOREIGN KEY (biome_type_id) REFERENCES biome_types (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
        $this->addSql("ALTER TABLE biome_types ADD COLUMN IF NOT EXISTS smallest_patch INT DEFAULT NULL
            COMMENT 'Biome auto : plus petite zone de ce type, en cases ; NULL : celle demandée dans l''éditeur'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS biome_auto_rules');
        $this->addSql('ALTER TABLE biome_types DROP COLUMN IF EXISTS smallest_patch');
    }
}
