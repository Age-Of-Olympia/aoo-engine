<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A footstep knows its walker (map_marks.player_id, NULL for the flag and
 * older marks), so a plan with free moves keeps only the last ones behind
 * each walker (plans.footsteps_kept, NULL = 10).
 */
final class Version20261218230000_FootstepsKept extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'traces de pas : auteur de la trace, nombre de traces gardées par plan';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE map_marks ADD COLUMN IF NOT EXISTS player_id INT NULL, ADD INDEX IF NOT EXISTS k_player (player_id)');
        $this->addSql('ALTER TABLE plans ADD COLUMN IF NOT EXISTS footsteps_kept INT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plans DROP COLUMN IF EXISTS footsteps_kept');
        $this->addSql('ALTER TABLE map_marks DROP INDEX IF EXISTS k_player, DROP COLUMN IF EXISTS player_id');
    }
}
