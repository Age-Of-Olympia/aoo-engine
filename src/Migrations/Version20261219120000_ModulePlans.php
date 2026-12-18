<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A module can be on for everyone on some plans (App\Module\Modules::on):
 * the plans' slugs, next to its testers. NULL reads as none, so the code
 * still running during the deploy, which does not know the column, keeps
 * working.
 */
final class Version20261219120000_ModulePlans extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'modules.plans : un module activé sur certains plans seulement';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE modules ADD COLUMN IF NOT EXISTS plans JSON NULL AFTER players');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE modules DROP COLUMN IF EXISTS plans');
    }
}
