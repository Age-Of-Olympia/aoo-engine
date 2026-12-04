<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204120000_DegressiveItemEffects extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow item and element effects to lose one intensity point per turn';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE item_effects ADD COLUMN IF NOT EXISTS degressive TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE element_types ADD COLUMN IF NOT EXISTS effect_degressive TINYINT(1) NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE item_effects DROP COLUMN IF EXISTS degressive');
        $this->addSql('ALTER TABLE element_types DROP COLUMN IF EXISTS effect_degressive');
    }
}
