<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What grows in a type found by default on a level (biome_levels): set once
 * on the cavern, it grows under every forest.
 */
final class Version20261218100000_BiomeTypePopulations extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biomes : pousse des types de sous-sol';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('
            CREATE TABLE IF NOT EXISTS biome_type_populations (
                biome_type_id INT NOT NULL,
                race_id INT NOT NULL,
                chance INT NOT NULL,
                density DECIMAL(5,2) NOT NULL,
                PRIMARY KEY (biome_type_id, race_id),
                KEY idx_biome_type_populations_race (race_id),
                CONSTRAINT fk_biome_type_populations_type FOREIGN KEY (biome_type_id) REFERENCES biome_types (id) ON DELETE CASCADE,
                CONSTRAINT fk_biome_type_populations_race FOREIGN KEY (race_id) REFERENCES races (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS biome_type_populations');
    }
}
