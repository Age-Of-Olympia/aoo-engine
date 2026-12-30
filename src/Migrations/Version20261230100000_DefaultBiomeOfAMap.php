<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The biome a map falls back on wherever no other one is drawn. */
final class Version20261230100000_DefaultBiomeOfAMap extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biomes.is_default : le biome du plan partout où aucune zone n\'est dessinée';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE biomes ADD COLUMN IF NOT EXISTS is_default TINYINT(1) NOT NULL DEFAULT 0
            COMMENT 'Biome par défaut du plan : sans contour, sur les cases qu''aucun autre biome ne couvre'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biomes DROP COLUMN IF EXISTS is_default');
    }
}
