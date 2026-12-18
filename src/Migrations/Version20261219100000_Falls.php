<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Falls: an effect may soften or worsen them (effects.fall_damage_pct, NULL
 * = no change). The damage table lives in admin_settings with defaults in
 * the code (FallRulesService). The level_falls module has no row: off.
 */
final class Version20261219100000_Falls extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'chutes : dégâts de chute modifiés par les effets';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE effects ADD COLUMN IF NOT EXISTS fall_damage_pct SMALLINT UNSIGNED NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM modules WHERE name = 'level_falls'");
        $this->addSql('ALTER TABLE effects DROP COLUMN IF EXISTS fall_damage_pct');
    }
}
