<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The bramble plant gives what the bramble element gave: « Entaillé » for
 * 3 turns at intensity 1 (Agility −1; −1 movement and −5 PV when it lands).
 * The effect comes back with its catalogue values where it is missing.
 */
final class Version20261219250000_BrambleKeepsItsEffect extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'la plante « ronce » donne « Entaillé » pendant 3 tours, comme l\'élément';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO effects (name, label, description, icon, carac_mods, apply_text, loss_mods)
             SELECT 'entaille', 'Entaillé', '', 'ra-scythe', '{\"agi\":-1}', '{cible} s''entaille.', '{\"mvt\":-1,\"pv\":-5}'
              WHERE NOT EXISTS (SELECT 1 FROM effects WHERE name = 'entaille')"
        );
        $this->addSql("UPDATE races SET step_effect = 'entaille', step_effect_duration = 3, step_effect_value = 1 WHERE name = 'ronce'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE races SET step_effect = 'ronce', step_effect_duration = 1, step_effect_value = 1 WHERE name = 'ronce'");
    }
}
