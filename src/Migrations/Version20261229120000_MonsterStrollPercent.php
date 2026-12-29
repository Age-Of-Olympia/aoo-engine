<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000_MonsterStrollPercent extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'réglages de départ : mouvements utilisés en promenade, et coups jugés très forts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT IGNORE INTO admin_settings (name, value) VALUES ('monster_stroll_percent', '50'), ('monster_hard_hit_percent', '25')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM admin_settings WHERE name IN ('monster_stroll_percent', 'monster_hard_hit_percent')");
    }
}
