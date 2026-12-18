<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Couverture works with any item of subtype bouclier. The reinforced targe is
 * a shield worn in the off hand; its subtype said melee, which only counts in
 * the main hand.
 */
final class Version20261218230000_ReinforcedTargeIsAShield extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE items SET subtype = 'bouclier' WHERE name = 'targe_renforcee'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE items SET subtype = 'melee' WHERE name = 'targe_renforcee'");
    }
}
