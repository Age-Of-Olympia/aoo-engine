<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Stores whether a carried effect loses one intensity at each turn boundary. */
final class Version20261201130000_DegressivePlayerEffects extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute le marqueur booléen de dégressivité aux effets portés';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE players_effects
             ADD COLUMN IF NOT EXISTS degressive TINYINT(1) NOT NULL DEFAULT 0'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE players_effects DROP COLUMN IF EXISTS degressive');
    }
}
