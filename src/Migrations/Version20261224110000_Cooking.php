<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cooking: empty tables, and the settings the pot cannot do without. The
 * ingredients, dishes, rules and fires are content: they come as bundles from
 * the game data repository, or from the admin page.
 */
final class Version20261224110000_Cooking extends AbstractMigration
{
    private const SETTINGS = ['cooking_max_ingredients' => '5', 'cooking_mixes_kept' => '5', 'cooking_intro' => ''];

    public function getDescription(): string
    {
        return 'cuisine : tables (ingrédients, plats, règles, feux, livre de cuisine), recettes qui se cuisinent et réglages de départ';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS cooking_ingredients (
            item_id INT NOT NULL PRIMARY KEY,
            kind VARCHAR(32) NOT NULL COMMENT 'cooking_ingredient_kinds.code',
            food INT NOT NULL DEFAULT 0 COMMENT 'food points, for the plain dishes',
            flavour VARCHAR(32) NULL COMMENT 'cooking_flavours.code',
            strength INT NOT NULL DEFAULT 0,
            CONSTRAINT fk_cooking_ingredients_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql("CREATE TABLE IF NOT EXISTS cooking_ingredient_kinds (
            code VARCHAR(32) NOT NULL PRIMARY KEY,
            label VARCHAR(64) NOT NULL,
            hint VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'read on an ingredient without flavour',
            strong_hint VARCHAR(60) NOT NULL DEFAULT '' COMMENT 'added when its strength is above 1',
            position INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql('CREATE TABLE IF NOT EXISTS cooking_flavours (
            code VARCHAR(32) NOT NULL PRIMARY KEY,
            hint VARCHAR(120) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->addSql('CREATE TABLE IF NOT EXISTS cooking_dish_kinds (
            code VARCHAR(32) NOT NULL PRIMARY KEY,
            label VARCHAR(64) NOT NULL,
            position INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->addSql("CREATE TABLE IF NOT EXISTS cooking_rules (
            name VARCHAR(80) NOT NULL PRIMARY KEY,
            position INT NOT NULL COMMENT 'the first rule that fits decides',
            needs VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'ingredient kinds that must be there, comma separated',
            refuses VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'ingredient kinds that must not',
            flavours VARCHAR(16) NULL COMMENT 'aucun, un, plusieurs; NULL: any',
            at_least INT NOT NULL DEFAULT 1 COMMENT 'ingredients of the first needed kind',
            dish_kind VARCHAR(32) NULL COMMENT 'NULL: the mix is refused, and the note says why',
            strength_from VARCHAR(16) NOT NULL DEFAULT 'fixe' COMMENT 'force, nourriture, fixe',
            strength INT NOT NULL DEFAULT 0 COMMENT 'when fixe',
            perfect_chance INT NOT NULL DEFAULT 0 COMMENT 'percent of dishes one tier above',
            note VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'what the cook reads'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql("CREATE TABLE IF NOT EXISTS cooking_places (
            race_id INT NOT NULL PRIMARY KEY,
            reach INT NOT NULL DEFAULT 1 COMMENT 'cells from which one cooks, and is safe',
            any_biome TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'built even where the biome forbids building',
            repels_beasts TINYINT(1) NOT NULL DEFAULT 0,
            CONSTRAINT fk_cooking_places_race FOREIGN KEY (race_id) REFERENCES races (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql("CREATE TABLE IF NOT EXISTS cooking_dishes (
            item_id INT NOT NULL PRIMARY KEY,
            kind VARCHAR(32) NOT NULL COMMENT 'cooking_dish_kinds.code',
            flavour VARCHAR(32) NOT NULL DEFAULT '' COMMENT 'empty: a plain dish',
            strength INT NOT NULL DEFAULT 0 COMMENT 'needed for this dish',
            UNIQUE KEY uq_cooking_dishes (kind, flavour, strength),
            CONSTRAINT fk_cooking_dishes_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql("CREATE TABLE IF NOT EXISTS players_discoveries (
            player_id INT NOT NULL,
            book VARCHAR(16) NOT NULL COMMENT 'App\\\\Discovery\\\\Book',
            subject VARCHAR(170) NOT NULL COMMENT 'what was found, by its natural key',
            notes LONGTEXT NOT NULL COMMENT 'JSON, what the book keeps on it',
            found_at INT NOT NULL,
            PRIMARY KEY (player_id, book, subject),
            CONSTRAINT fk_players_discoveries_player FOREIGN KEY (player_id) REFERENCES players (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        foreach (self::SETTINGS as $name => $value) {
            $this->addSql('INSERT IGNORE INTO admin_settings (name, value) VALUES (?, ?)', [$name, $value]);
        }
        $this->addSql("ALTER TABLE craft_recipes ADD COLUMN IF NOT EXISTS cooked TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'made in the pot when the Cooking module is on'");
    }

    public function down(Schema $schema): void
    {
        foreach (['players_discoveries', 'cooking_places', 'cooking_rules', 'cooking_dishes', 'cooking_dish_kinds', 'cooking_flavours', 'cooking_ingredients', 'cooking_ingredient_kinds'] as $table) {
            $this->addSql('DROP TABLE IF EXISTS ' . $table);
        }
        $this->addSql('ALTER TABLE craft_recipes DROP COLUMN IF EXISTS cooked');
        $this->addSql("DELETE FROM admin_settings WHERE name IN ('" . implode("', '", array_keys(self::SETTINGS)) . "')");
    }
}
