<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Adds the rank-scaled effect granted by the death setting. */
final class Version20261201120000_ReincarneEffect extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute l’effet Réincarné, proportionnel au rang';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            "INSERT INTO effects (
                name, label, description, icon, roll_attack_mod, roll_defense_mod,
                damage_dealt_mod, damage_taken_mod, block_recovery
            ) VALUES (
                'reincarne', 'Réincarné',
                'Réduit les dégâts infligés de X, augmente les dégâts reçus de X, réduit les jets d’attaque et de défense de 2X, réduit A de X/4 (minimum 2) et P de X (minimum 4). Bloque la récupération des PV et des PM tant que l’effet est actif.',
                'ra-skull', -2, -2, -1, 1, 'all'
            ) ON DUPLICATE KEY UPDATE
                label = VALUES(label), description = VALUES(description),
                roll_attack_mod = VALUES(roll_attack_mod),
                roll_defense_mod = VALUES(roll_defense_mod),
                damage_dealt_mod = VALUES(damage_dealt_mod),
                damage_taken_mod = VALUES(damage_taken_mod),
                block_recovery = VALUES(block_recovery)"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            "DELETE FROM effects
              WHERE name = 'reincarne'
                AND NOT EXISTS (SELECT 1 FROM players_effects WHERE name = 'reincarne')
                AND NOT EXISTS (SELECT 1 FROM admin_settings WHERE name = 'death_effect' AND value = 'reincarne')"
        );
    }
}
