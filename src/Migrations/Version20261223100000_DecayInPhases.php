<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Constructions decay in phases (DecayCurve) instead of a flat 1 PV a turn,
 * which killed a 10 PV statue in ten days. Each type gets a lifespan in
 * percent, seeded by the main material of its recipe: wood 100 (default),
 * stone 150, iron 200.
 *
 * Constructions still intact get a full perfect period from the deploy.
 *
 * races.decay_rate and races.decay_grace are no longer read; they stay one
 * release for the code still running during the deploy.
 */
final class Version20261223100000_DecayInPhases extends AbstractMigration
{
    private const STONE_LIFESPAN = 150;
    private const IRON_LIFESPAN = 200;

    private const STONE_TYPES = [
        'altar', 'lanternesurpied_geant', 'monolithe_flamboyant', 'mur_blanc', 'mur_bois_petrifie', 'mur_crepusculaire',
        'mur_noir', 'mur_pierre', 'mur_pierre_bleue', 'muret', 'piedestal', 'piedestal_pierre',
        'pilier', 'pilier_nain', 'porte_pierre', 'sarcophage', 'tombe', 'tombe2', 'tombe_detruite',
        'torche_sol', 'triton_statue', 'trone',
    ];

    /** Durations in turns of 18 h. */
    private const SETTINGS = [
        'decay_perfect_turns' => 40,
        'decay_slow_turns' => 100,
        'decay_steady_turns' => 40,
        'decay_blocked_turns' => 40,
    ];

    /**
     * Intact constructions start a full perfect period; roads keep their rule.
     * A turn lasts 24 h at speed 10, one hour less per point above.
     */
    private const FRESH_PERFECT_PERIOD = "UPDATE entity_decay d
          JOIN players e ON e.id = d.player_id
          JOIN races r   ON CONVERT(r.name USING utf8mb4) = CONVERT(e.race USING utf8mb4)
          LEFT JOIN players_bonus b ON b.player_id = e.id AND b.name = 'pv'
           SET d.decay_from = GREATEST(d.decay_from,
               ROUND(UNIX_TIMESTAMP() + :perfect * (86400 - (r.spd - 10) * 3600) * r.decay_lifespan / 100))
         WHERE r.type_kind <> 'route' AND COALESCE(b.n, 0) >= 0";

    public function getDescription(): string
    {
        return 'décrépitude par paliers : durées des phases et longévité par type (races.decay_lifespan)';
    }

    public function up(Schema $schema): void
    {
        $hasColumn = (bool) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'races' AND COLUMN_NAME = 'decay_lifespan'"
        );

        // Seeded only with the column: a replay must not undo the admins' figures.
        if (!$hasColumn) {
            $this->addSql('ALTER TABLE races ADD decay_lifespan INT NOT NULL DEFAULT 100');
            $stoneNames = implode(', ', array_fill(0, count(self::STONE_TYPES), '?'));
            $this->addSql(
                "UPDATE races SET decay_lifespan = ?
                  WHERE kind = 'structure'
                    AND (name LIKE 'statue%' AND name <> 'statue_forestiere' OR name IN ({$stoneNames}))",
                [self::STONE_LIFESPAN, ...self::STONE_TYPES]
            );
            $this->addSql("UPDATE races SET decay_lifespan = ? WHERE name = 'mur_fer'", [self::IRON_LIFESPAN]);
            // A type stopped by hand (rate 0) stays stopped.
            $this->addSql('UPDATE races SET decay_lifespan = 0 WHERE decay_rate = 0');
            $this->addSql(self::FRESH_PERFECT_PERIOD, ['perfect' => self::SETTINGS['decay_perfect_turns']]);
        }

        foreach (self::SETTINGS as $name => $turns) {
            $this->addSql(
                'INSERT INTO admin_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = value',
                [$name, (string) $turns]
            );
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE races DROP COLUMN IF EXISTS decay_lifespan');
        $this->addSql(
            "DELETE FROM admin_settings
              WHERE name IN ('decay_perfect_turns', 'decay_slow_turns', 'decay_steady_turns', 'decay_blocked_turns')"
        );
    }
}
