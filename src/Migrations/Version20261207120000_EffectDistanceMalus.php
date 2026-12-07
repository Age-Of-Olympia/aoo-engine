<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207120000_EffectDistanceMalus extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Configure distance penalty exemptions in the effect catalog';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE effects ADD COLUMN IF NOT EXISTS remove_malus_distance VARCHAR(100) NOT NULL DEFAULT '{}'");
        $this->addSql(
            'UPDATE effects SET remove_malus_distance = ? WHERE name = ?',
            ['{"tir":["touche"]}', 'position_allongee']
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE effects DROP COLUMN IF EXISTS remove_malus_distance');
    }
}
