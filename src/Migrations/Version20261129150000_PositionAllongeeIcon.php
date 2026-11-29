<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Updates the catalog icon for Position allongée. */
final class Version20261129150000_PositionAllongeeIcon extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Utilise l’icône ra-targeted pour Position allongée';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE effects SET icon = 'ra-targeted' WHERE name = 'position_allongee'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE effects SET icon = 'ra-player' WHERE name = 'position_allongee'");
    }
}
