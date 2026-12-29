<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229100000_MonsterCarcass extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'monster_types.carcass : le bâtiment qui garde le butin d\'un monstre mort (vide : le butin tombe au sol)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE monster_types ADD COLUMN IF NOT EXISTS carcass VARCHAR(255) NULL
            COMMENT 'races.name of the structure that keeps its loot; NULL: it falls on the ground'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE monster_types DROP COLUMN IF EXISTS carcass');
    }
}
