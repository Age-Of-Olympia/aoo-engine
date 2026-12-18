<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Columns and settings the code stopped reading in 4.3.62 (weather list) and
 * 4.3.65 (tutorial): the plan's old mask, the tutorial step knobs that did
 * nothing, and the reward settings the steps' points replaced.
 */
final class Version20261219150000_DropLeftoverColumns extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'supprime les colonnes et réglages que le code ne lit plus';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plans DROP COLUMN IF EXISTS mask, DROP COLUMN IF EXISTS scrolling_mask, DROP COLUMN IF EXISTS vertical_scrolling');
        $this->addSql('ALTER TABLE tutorial_step_prerequisites DROP COLUMN IF EXISTS unlimited_mvt, DROP COLUMN IF EXISTS unlimited_pa, DROP COLUMN IF EXISTS spawn_enemy');
        $this->addSql("DELETE FROM tutorial_settings WHERE setting_key IN ('completion_reward_xp', 'completion_reward_pi', 'skip_reward_pi')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plans ADD COLUMN IF NOT EXISTS mask VARCHAR(255) NULL, ADD COLUMN IF NOT EXISTS scrolling_mask DOUBLE NULL, ADD COLUMN IF NOT EXISTS vertical_scrolling TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE tutorial_step_prerequisites ADD COLUMN IF NOT EXISTS unlimited_mvt TINYINT(1) NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS unlimited_pa TINYINT(1) NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS spawn_enemy VARCHAR(50) NULL');
    }
}
