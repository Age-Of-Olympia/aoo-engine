<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229130000_WornBags extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'items.holds : ce que garde un sac porté (vide : rien) ; items.off_limit : porté en plus de la limite d\'équipement';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE items ADD COLUMN IF NOT EXISTS holds VARCHAR(32) NOT NULL DEFAULT ''
            COMMENT 'what a worn item keeps its capacity lines for, see WornBagService; empty: nothing',
            ADD COLUMN IF NOT EXISTS off_limit TINYINT(1) NOT NULL DEFAULT 0
            COMMENT 'worn on top of ITEM_LIMIT'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE items DROP COLUMN IF EXISTS holds, DROP COLUMN IF EXISTS off_limit');
    }
}
