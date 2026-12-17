<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Undergrounds. A drawn biome can hold on some levels only (biomes.z_min,
 * z_max; NULL: no limit), and a type names the type found on a range of
 * levels of its biomes: a cavern under every forest (biome_levels).
 */
final class Version20261217220000_BiomeLevels extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biomes : niveaux d\'un biome, type de biome par défaut sous un autre';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biomes
            ADD COLUMN IF NOT EXISTS z_min INT NULL,
            ADD COLUMN IF NOT EXISTS z_max INT NULL');
        $this->addSql('
            CREATE TABLE IF NOT EXISTS biome_levels (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                biome_type_id INT NOT NULL,
                z_min INT NULL,
                z_max INT NULL,
                level_type_id INT NOT NULL,
                KEY idx_biome_levels_type (biome_type_id),
                KEY idx_biome_levels_level_type (level_type_id),
                CONSTRAINT fk_biome_levels_type FOREIGN KEY (biome_type_id) REFERENCES biome_types (id) ON DELETE CASCADE,
                CONSTRAINT fk_biome_levels_level_type FOREIGN KEY (level_type_id) REFERENCES biome_types (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS biome_levels');
        $this->addSql('ALTER TABLE biomes DROP COLUMN IF EXISTS z_min, DROP COLUMN IF EXISTS z_max');
    }
}
