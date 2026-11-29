<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Adds the catalog effect that removes ammo-shot distance penalties. */
final class Version20261129140000_PositionAllongeeEffect extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute l’effet Position allongée au catalogue';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO effects (name, label, description, icon)
             VALUES ('position_allongee', 'Position allongée', 'Annule le malus de distance des tirs effectués avec une arme à munitions. Les malus d’obstacle et les autres effets restent appliqués.', 'ra-targeted')
             ON DUPLICATE KEY UPDATE name = name"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "DELETE FROM effects
              WHERE name = 'position_allongee'
                AND NOT EXISTS (
                    SELECT 1 FROM element_types WHERE effect_name = 'position_allongee'
                )"
        );
    }
}
