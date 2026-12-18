<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Free moves become a plan setting: go.php read the plan name (tutorial,
 * tut_*) to spend no movement. The tutorial plan and its running instances
 * get the setting, so the tutorial behaves as before.
 */
final class Version20261218220000_PlanFreeMoves extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'plans : déplacements gratuits, cochés sur le tutoriel et ses instances';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plans ADD COLUMN IF NOT EXISTS free_moves TINYINT(1) NOT NULL DEFAULT 0');
        $this->addSql("UPDATE plans SET free_moves = 1 WHERE slug = 'tutorial' OR slug LIKE 'tut\\\\_%'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plans DROP COLUMN IF EXISTS free_moves');
    }
}
