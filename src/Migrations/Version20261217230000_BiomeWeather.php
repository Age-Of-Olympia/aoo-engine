<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The weather of a biome type, and of one biome in its place: a weathers.code,
 * '' for none, NULL when not set. Its module starts as the biomes module
 * stands on this server.
 */
final class Version20261217230000_BiomeWeather extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biomes : météo d\'un type et d\'un biome';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biome_types ADD COLUMN IF NOT EXISTS weather VARCHAR(50) NULL');
        $this->addSql('ALTER TABLE biomes ADD COLUMN IF NOT EXISTS weather VARCHAR(50) NULL');
        $this->addSql("INSERT IGNORE INTO modules (name, enabled, players)
            SELECT 'biomes_weather', enabled, '[]' FROM modules WHERE name = 'biomes'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM modules WHERE name = 'biomes_weather'");
        $this->addSql('ALTER TABLE biomes DROP COLUMN IF EXISTS weather');
        $this->addSql('ALTER TABLE biome_types DROP COLUMN IF EXISTS weather');
    }
}
