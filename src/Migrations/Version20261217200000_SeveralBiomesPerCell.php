<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Service\Map\BiomeCellService;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A cell belongs to every biome covering it, and each setting comes from
 * the topmost biome that defines it. So "none" and "not set" differ:
 * - biomes.nothing_grows: no growth, whatever the biomes below set;
 * - biome_types.enter_effect '' now means "none"; the form used to write it
 *   for a type nobody had given an effect, which is NULL, "not set".
 */
final class Version20261217200000_SeveralBiomesPerCell extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'biomes : plusieurs biomes par case, réglage "rien ne pousse"';
    }

    /** The ALTER commits by itself, and the cells are rebuilt in their own transactions. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biomes ADD COLUMN IF NOT EXISTS nothing_grows TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql("UPDATE biome_types SET enter_effect = NULL WHERE enter_effect = ''");
    }

    /** The cells under several biomes get their missing rows. */
    public function postUp(Schema $schema): void
    {
        $cells = new BiomeCellService($this->connection);
        foreach ($this->connection->fetchFirstColumn('SELECT DISTINCT plan_id FROM biomes') as $planId) {
            $cells->rebuild((int) $planId);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE biomes DROP COLUMN IF EXISTS nothing_grows');
    }
}
