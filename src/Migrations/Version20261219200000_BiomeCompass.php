<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A biome type may show the way up: in it, the cell sheet tells how far and
 * which way the nearest passage to the level above lies. Null: the biome
 * below decides, otherwise no compass.
 */
final class Version20261219200000_BiomeCompass extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biome_types.compass : la boussole vers le passage le plus proche qui monte';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE biome_types ADD COLUMN IF NOT EXISTS compass TINYINT(1) NULL DEFAULT NULL
            COMMENT 'Boussole : la fiche de la case indique le passage vers le haut le plus proche ; NULL = le biome en dessous décide'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biome_types DROP COLUMN IF EXISTS compass');
    }
}
