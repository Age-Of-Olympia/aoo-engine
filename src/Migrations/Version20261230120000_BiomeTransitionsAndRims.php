<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The patches of a biome painted into its neighbour, and the type found on the sides of another. */
final class Version20261230120000_BiomeTransitionsAndRims extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biomes.is_transition : plaques d\'un biome dans son voisin ; biome_types.rim_type_id et rim_cells : bordure d\'un type (montagne avant haute montagne)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE biomes ADD COLUMN IF NOT EXISTS is_transition TINYINT(1) NOT NULL DEFAULT 0
            COMMENT 'Plaques de transition : sans message, effet ni météo, posées sur les biomes qu''elles mêlent'");
        $this->addSql("ALTER TABLE biome_types
            ADD COLUMN IF NOT EXISTS rim_type_id INT DEFAULT NULL COMMENT 'Biome auto : type des bords de ce biome, pris sur sa propre zone',
            ADD COLUMN IF NOT EXISTS rim_cells INT NOT NULL DEFAULT 0 COMMENT 'Biome auto : largeur de cette bordure, en cases'");
        $this->addSql('ALTER TABLE biome_types ADD CONSTRAINT fk_biome_types_rim FOREIGN KEY IF NOT EXISTS (rim_type_id) REFERENCES biome_types (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biome_types DROP FOREIGN KEY IF EXISTS fk_biome_types_rim');
        $this->addSql('ALTER TABLE biome_types DROP COLUMN IF EXISTS rim_type_id, DROP COLUMN IF EXISTS rim_cells');
        $this->addSql('ALTER TABLE biomes DROP COLUMN IF EXISTS is_transition');
    }
}
