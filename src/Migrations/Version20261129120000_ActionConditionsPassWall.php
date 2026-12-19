<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Let configured action rolls cross projectile-blocking obstacles at a penalty. */
final class Version20261129120000_ActionConditionsPassWall extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute le réglage Passe-muraille aux conditions de jet';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE action_conditions ADD COLUMN IF NOT EXISTS pass_wall TINYINT(1) NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE action_conditions DROP COLUMN IF EXISTS pass_wall');
    }
}
