<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Monsters: empty tables, and the settings the engine cannot start without.
 * The beasts, their loot and their tempers are content: they come as bundles
 * from the game data repository, or from the admin pages.
 */
final class Version20261224100000_Monsters extends AbstractMigration
{
    /** distance => percent of chance to notice a player, awake and asleep; between two lines the chance slides */
    private const NOTICE_CHANCES = [1 => [100, 100], 2 => [100, 50], 5 => [40, 20], 10 => [10, 5]];

    /** {@see \App\Monster\MonsterRules} */
    private const SETTINGS = [
        'monster_attack_delay_hours' => 3,
        'monster_max_attackers' => 3,
        'monster_max_attacks' => 4,
        'monster_limit_window_hours' => 18,
        'monster_hunt_hours' => 36,
        'monster_respite_hours' => 48,
        'monster_late_hours' => 6,
        'monster_spawn_distance' => 10,
        'monster_sight_max' => 14,
        'monster_scent_range' => 10,
        'monster_sign_one_in' => 4,
        'monster_misjudgement_percent' => 20,
        'monster_allies_range' => 6,
        'monster_companions_range' => 2,
        'monster_recovery_weight_percent' => 50,
        'monster_daunting_percent' => 160,
        'monster_safe_distance' => 6,
        'monster_runs_one_in' => 2,
        'monster_limps_under_percent' => 60,
        'monster_limp_divisor' => 3,
        'monster_stroll' => 3,
        'monster_pack_spread' => 2,
        'monster_prowl_distance' => 3,
    ];

    public function getDescription(): string
    {
        return 'monstres : tables (types, tempéraments, butin, monstres en jeu, attaques reçues) et réglages de départ';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS monster_types (
            race_id INT NOT NULL PRIMARY KEY,
            temper VARCHAR(16) NOT NULL DEFAULT 'prudent' COMMENT 'monster_tempers.code',
            pack_size INT NOT NULL DEFAULT 1 COMMENT 'born together; more than 1: they share their target',
            starts_asleep TINYINT(1) NOT NULL DEFAULT 0,
            level INT NOT NULL DEFAULT 1 COMMENT 'rank: sets the XP of the kill',
            xp INT NULL COMMENT 'XP shared at death; NULL = by rank',
            chase_range INT NOT NULL DEFAULT 4 COMMENT 'cells it follows a player beyond its territory',
            territory_radius INT NOT NULL DEFAULT 6 COMMENT 'cells around its first cell, outside any biome or for one that keeps to its lair',
            keeps_to_lair TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'its territory is that radius, even in a biome',
            fears_fire TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'spares a player protected by one of monster_fires, unless provoked',
            attack_action VARCHAR(255) NOT NULL DEFAULT 'melee' COMMENT 'actions.name',
            attack_range INT NOT NULL DEFAULT 1 COMMENT 'cells; more than 1: it shoots, and keeps its distance',
            attack_text VARCHAR(30) NOT NULL DEFAULT 'attaque' COMMENT 'the verb of its attacks',
            sign_text VARCHAR(120) NULL COMMENT 'what tells a walker one is near, before it is in sight',
            CONSTRAINT fk_monster_types_race FOREIGN KEY (race_id) REFERENCES races (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->addSql("CREATE TABLE IF NOT EXISTS monster_tempers (
            code VARCHAR(16) NOT NULL PRIMARY KEY,
            label VARCHAR(64) NOT NULL,
            hint VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'for the admin',
            attacks_from INT NOT NULL COMMENT 'percent: 100 is an even fight',
            flees_under INT NOT NULL COMMENT 'percent; 0: never for that',
            hesitation INT NOT NULL DEFAULT 100 COMMENT 'percent applied to flees_under once it flees',
            dying_under INT NOT NULL COMMENT 'percent of its PV under which it always flees; 0: never',
            frightening TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'other beasts keep away from it'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql("CREATE TABLE IF NOT EXISTS monster_notice_chances (
            distance INT NOT NULL PRIMARY KEY,
            awake INT NOT NULL COMMENT 'percent',
            asleep INT NOT NULL COMMENT 'percent'
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach (self::NOTICE_CHANCES as $distance => [$awake, $asleep]) {
            $this->addSql('INSERT IGNORE INTO monster_notice_chances (distance, awake, asleep) VALUES (?, ?, ?)', [$distance, $awake, $asleep]);
        }
        foreach (self::SETTINGS as $name => $value) {
            $this->addSql('INSERT IGNORE INTO admin_settings (name, value) VALUES (?, ?)', [$name, (string) $value]);
        }

        $this->addSql("CREATE TABLE IF NOT EXISTS monster_fires (
            race_id INT NULL COMMENT 'a building that burns on the board',
            item_id INT NULL COMMENT 'or an item, worn',
            reach INT NOT NULL DEFAULT 1 COMMENT 'cells around the building; an item protects its wearer only',
            UNIQUE KEY uq_monster_fires_race (race_id),
            UNIQUE KEY uq_monster_fires_item (item_id),
            CONSTRAINT fk_monster_fires_race FOREIGN KEY (race_id) REFERENCES races (id) ON DELETE CASCADE,
            CONSTRAINT fk_monster_fires_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->addSql('CREATE TABLE IF NOT EXISTS monster_loot (
            race_id INT NOT NULL,
            item_id INT NOT NULL,
            n_min INT NOT NULL DEFAULT 1,
            n_max INT NOT NULL DEFAULT 1,
            chance INT NOT NULL DEFAULT 100 COMMENT \'percent\',
            PRIMARY KEY (race_id, item_id),
            CONSTRAINT fk_monster_loot_type FOREIGN KEY (race_id) REFERENCES monster_types (race_id) ON DELETE CASCADE,
            CONSTRAINT fk_monster_loot_item FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

        $this->addSql("CREATE TABLE IF NOT EXISTS monsters (
            player_id INT NOT NULL PRIMARY KEY,
            state VARCHAR(16) NOT NULL DEFAULT 'balade' COMMENT 'endormi, balade, chasse, fuite, retour',
            target_id INT NULL,
            last_x INT NULL,
            last_y INT NULL,
            spotted_at INT NULL,
            provoked TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'the target attacked it: no waiting time',
            misjudgement INT NOT NULL DEFAULT 100 COMMENT 'percent applied to its own strength, drawn once per chase',
            biome_id INT NULL,
            home_x INT NOT NULL,
            home_y INT NOT NULL,
            KEY idx_monsters_state (state),
            CONSTRAINT fk_monsters_player FOREIGN KEY (player_id) REFERENCES players (id) ON DELETE CASCADE,
            CONSTRAINT fk_monsters_target FOREIGN KEY (target_id) REFERENCES players (id) ON DELETE SET NULL,
            CONSTRAINT fk_monsters_biome FOREIGN KEY (biome_id) REFERENCES biomes (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->addSql('CREATE TABLE IF NOT EXISTS monster_attacks (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            player_id INT NOT NULL,
            monster_id INT NOT NULL,
            attacked_at INT NOT NULL,
            KEY idx_monster_attacks_player (player_id, attacked_at),
            CONSTRAINT fk_monster_attacks_player FOREIGN KEY (player_id) REFERENCES players (id) ON DELETE CASCADE,
            CONSTRAINT fk_monster_attacks_monster FOREIGN KEY (monster_id) REFERENCES players (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    public function down(Schema $schema): void
    {
        foreach (['monster_attacks', 'monsters', 'monster_loot', 'monster_types', 'monster_tempers', 'monster_notice_chances', 'monster_fires'] as $table) {
            $this->addSql('DROP TABLE IF EXISTS ' . $table);
        }
        $this->addSql("DELETE FROM admin_settings WHERE name IN ('" . implode("', '", array_keys(self::SETTINGS)) . "')");
    }
}
