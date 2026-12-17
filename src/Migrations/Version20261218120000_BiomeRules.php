<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Materials: what fills a cell underground. A catalog (materials), a layer
 * painted in Tiled (map_materials), and the one a biome type has by default
 * (biome_types.material, NULL: not set). A type can also forbid building.
 *
 * The materials module has no row: off. The building one starts as the
 * biomes module stands on this server.
 */
final class Version20261218120000_BiomeRules extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'matières du sous-sol : catalogue, couche Tiled, matière par défaut d\'un biome ; construction interdite';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('
            CREATE TABLE IF NOT EXISTS materials (
                code VARCHAR(50) NOT NULL PRIMARY KEY,
                label VARCHAR(100) NOT NULL,
                can_dig TINYINT(1) NOT NULL DEFAULT 1,
                dig_refusal VARCHAR(255) NULL,
                dig_item VARCHAR(255) NULL,
                dug_tile VARCHAR(100) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
        $this->addSql("INSERT IGNORE INTO materials (code, label, dig_item) VALUES
            ('roche', 'La roche', 'pierre'),
            ('terre', 'La terre', '')");
        $this->addSql('
            CREATE TABLE IF NOT EXISTS map_materials (
                id INT AUTO_INCREMENT NOT NULL,
                name VARCHAR(255) NOT NULL,
                coords_id INT NOT NULL,
                PRIMARY KEY (name, coords_id),
                UNIQUE KEY id (id),
                KEY coords_id (coords_id),
                CONSTRAINT fk_map_materials_coords FOREIGN KEY (coords_id) REFERENCES coords (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
        ');
        $this->addSql('ALTER TABLE biome_types
            ADD COLUMN IF NOT EXISTS material VARCHAR(50) NULL,
            ADD COLUMN IF NOT EXISTS can_build TINYINT(1) NULL,
            ADD COLUMN IF NOT EXISTS build_refusal VARCHAR(255) NULL');
        $this->addSql("INSERT IGNORE INTO modules (name, enabled, players)
            SELECT 'biomes_building', enabled, '[]' FROM modules WHERE name = 'biomes'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM modules WHERE name IN ('materials', 'biomes_building')");
        $this->addSql('ALTER TABLE biome_types
            DROP COLUMN IF EXISTS material,
            DROP COLUMN IF EXISTS can_build,
            DROP COLUMN IF EXISTS build_refusal');
        $this->addSql('DROP TABLE IF EXISTS map_materials');
        $this->addSql('DROP TABLE IF EXISTS materials');
    }
}
