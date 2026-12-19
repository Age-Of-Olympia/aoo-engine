<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The keeping counter: `keeping_rules` says which building types keep
 * objects, how, how many and at what price; `kept_items` holds what each
 * player registered (kept on them, it survives their death) or deposited
 * (held by the building).
 */
final class Version20261219160000_ItemKeeping extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'garde-objets : les règles par type de bâtiment et les objets confiés';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS keeping_rules (
            building_type VARCHAR(255) NOT NULL PRIMARY KEY COMMENT 'races.name du bâtiment qui garde les objets',
            mode VARCHAR(10) NOT NULL DEFAULT 'register' COMMENT 'register : le joueur garde l''objet, protégé à sa mort ; deposit : le bâtiment le garde',
            label VARCHAR(100) NOT NULL COMMENT 'Titre du volet des objets confiés',
            slots INT NOT NULL DEFAULT 1 COMMENT 'Nombre d''objets confiés au plus, par joueur',
            price_item VARCHAR(255) NOT NULL COMMENT 'items.name de la monnaie',
            price_step INT NOT NULL DEFAULT 0 COMMENT 'Prix du premier objet ; le n-ième coûte n fois plus',
            release_price INT NOT NULL DEFAULT 0 COMMENT 'Prix pour reprendre un objet ; 0 = gratuit'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->addSql("CREATE TABLE IF NOT EXISTS kept_items (
            player_id INT NOT NULL,
            exemplar_id INT NOT NULL,
            kept_at DATETIME NOT NULL,
            building_id INT NULL COMMENT 'Le bâtiment qui garde l''objet déposé ; NULL = objet enregistré, gardé par le joueur',
            PRIMARY KEY (player_id, exemplar_id),
            KEY idx_kept_items_exemplar (exemplar_id),
            CONSTRAINT fk_kept_items_player FOREIGN KEY (player_id) REFERENCES players (id) ON DELETE CASCADE,
            CONSTRAINT fk_kept_items_exemplar FOREIGN KEY (exemplar_id) REFERENCES players (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS kept_items');
        $this->addSql('DROP TABLE IF EXISTS keeping_rules');
    }
}
