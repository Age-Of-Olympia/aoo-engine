<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Every step reads the altars of the plan (AltarControlService). Without this
 * index the read goes through all the entities of the plan: 13 ms on Olympia,
 * under 1 ms from the hundred or so altars.
 */
final class Version20261216120000_PlayersRaceIndex extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index (race) sur players, pour lire les autels d\'un plan';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE players ADD INDEX IF NOT EXISTS idx_players_race (race)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE players DROP INDEX IF EXISTS idx_players_race');
    }
}
