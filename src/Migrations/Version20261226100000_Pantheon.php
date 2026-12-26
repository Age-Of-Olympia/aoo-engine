<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226100000_Pantheon extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Panthéon, cultes, Temenos, Chœurs, révélations, chants divins, instruments et expérience linéaire';
    }

    public function up(Schema $schema): void
    {
        // Doctrine queues addSql(). Validate the legacy source before creating the destination.
        $this->abortIf((bool) $this->connection->fetchOne("SELECT 1 FROM players_options o
            LEFT JOIN players p ON p.id=o.player_id WHERE o.name='prayable' AND p.id IS NULL LIMIT 1"),
            'Corriger les références aux divinités manquantes avant la reprise.');

        $this->createPantheon();
        $this->upgradeEarlierSchema($schema);
        $this->importCults();
        $this->addRevelations();
        $this->addChants();
        $this->addInstruments($schema);
        $this->addExperience();
    }

    private function createPantheon(): void
    {
        foreach ([
            'cults' => "god_id INT PRIMARY KEY, temenos_id INT UNIQUE, color CHAR(7) NOT NULL DEFAULT '#000000',
                chant_nature ENUM('beneficial','harmful') NOT NULL DEFAULT 'beneficial',
                chant_duration INT UNSIGNED NOT NULL DEFAULT 0,
                FOREIGN KEY(god_id) REFERENCES players(id), FOREIGN KEY(temenos_id) REFERENCES players(id)",
            'player_gods' => 'player_id INT, god_id INT, affinity INT NOT NULL,
                max_affinity INT NOT NULL DEFAULT (affinity), discovered_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
                PRIMARY KEY(player_id,god_id), INDEX(god_id,affinity,player_id),
                FOREIGN KEY(player_id) REFERENCES players(id) ON DELETE CASCADE,
                FOREIGN KEY(god_id) REFERENCES cults(god_id) ON DELETE CASCADE',
            'pantheon_favorites' => 'player_id INT PRIMARY KEY, god_id INT NOT NULL,
                FOREIGN KEY(player_id,god_id) REFERENCES player_gods(player_id,god_id) ON DELETE CASCADE',
            'pending_god_penalties' => 'player_id INT, god_id INT, penalty INT NOT NULL, PRIMARY KEY(player_id,god_id),
                FOREIGN KEY(player_id) REFERENCES players(id) ON DELETE CASCADE,
                FOREIGN KEY(god_id) REFERENCES cults(god_id) ON DELETE CASCADE',
            // Keep the sequence across withdrawal and later reinstatement.
            'choir_sequences' => 'god_id INT PRIMARY KEY, seq BIGINT NOT NULL DEFAULT 0',
            'choir_access_periods' => 'player_id INT, god_id INT, starts BIGINT, ends BIGINT NULL,
                open_slot INT GENERATED ALWAYS AS (IF(ends IS NULL,1,NULL)) STORED,
                PRIMARY KEY(player_id,god_id,starts), UNIQUE(player_id,god_id,open_slot),
                FOREIGN KEY(player_id) REFERENCES players(id) ON DELETE CASCADE',
            'choir_messages' => 'god_id INT, player_id INT NULL, seq BIGINT, sent DATETIME(6) NOT NULL, voice VARCHAR(255) NOT NULL,
                color CHAR(7), body TEXT NOT NULL,
                PRIMARY KEY(god_id,seq), INDEX(sent)',
            'choir_throttle' => 'player_id INT PRIMARY KEY, last_send DATETIME(6) NOT NULL',
        ] as $table => $columns) {
            $this->addSql("CREATE TABLE IF NOT EXISTS $table ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        $this->addSql('CREATE TABLE IF NOT EXISTS choir_messages_archive LIKE choir_messages');
    }

    // Only databases that ran part of the development migrations need these changes.
    private function upgradeEarlierSchema(Schema $schema): void
    {
        if ($schema->hasTable('player_gods') && !$schema->getTable('player_gods')->hasColumn('max_affinity')) {
            $this->addSql('ALTER TABLE player_gods ADD max_affinity INT NOT NULL DEFAULT (affinity) AFTER affinity');
        }
        if ($schema->hasTable('cults') && !$schema->getTable('cults')->hasColumn('chant_nature')) {
            $this->addSql("ALTER TABLE cults
                ADD chant_nature ENUM('beneficial','harmful') NOT NULL DEFAULT 'beneficial',
                ADD chant_duration INT UNSIGNED NOT NULL DEFAULT 0");
        }
        foreach (['choir_messages', 'choir_messages_archive'] as $table) {
            if ($schema->hasTable($table) && !$schema->getTable($table)->hasColumn('player_id')) {
                $this->addSql("ALTER TABLE $table ADD player_id INT NULL AFTER god_id, DROP COLUMN IF EXISTS reported");
                $this->addSql("UPDATE $table SET player_id=god_id WHERE color IS NOT NULL");
            }
        }
    }

    private function importCults(): void
    {
        $this->addSql("INSERT INTO cults(god_id) SELECT DISTINCT p.id FROM players p
            JOIN players_options o ON o.player_id=p.id AND o.name='prayable'
            LEFT JOIN cults c ON c.god_id=p.id WHERE c.god_id IS NULL");
        // Legacy followers start at 50, including their initial record via DEFAULT (affinity).
        // A replay must preserve subsequent gains, losses and changes of favourite.
        $this->addSql("INSERT IGNORE INTO player_gods(player_id,god_id,affinity)
            SELECT p.id,c.god_id,IF(p.id=c.god_id,1000,50) FROM players p
            LEFT JOIN cults own ON own.god_id=p.id
            JOIN cults c ON c.god_id=COALESCE(own.god_id,p.godId)
            WHERE p.player_type IN ('real','npc','tutorial')");
        $this->addSql('INSERT IGNORE INTO pantheon_favorites(player_id,god_id)
            SELECT g.player_id,g.god_id FROM player_gods g JOIN players p ON p.id=g.player_id
            ORDER BY (g.god_id=p.id) DESC, (g.god_id=p.godId) DESC, g.discovered_at, g.god_id');
        $this->addSql("UPDATE players p JOIN cults c ON c.god_id=p.godId SET p.godId=0 WHERE p.player_type IN ('real','npc','tutorial')");
        $this->addSql('INSERT IGNORE INTO choir_sequences(god_id) SELECT god_id FROM cults');
        $this->addSql('INSERT IGNORE INTO choir_access_periods(player_id,god_id,starts)
            SELECT g.player_id,g.god_id,s.seq+1 FROM player_gods g JOIN choir_sequences s USING(god_id)
            WHERE g.affinity>=250');
        $this->addSql("INSERT INTO races(code,name,label,description,playable,hidden,kind,type_kind,structure_nature,pv,e,spd,bgColor)
            SELECT 'TEMENOS','temenos','Temenos','Sanctuaire indestructible dédié à une divinité.',0,1,'structure','building','obstacle',25,16,1,'#88673c'
            WHERE NOT EXISTS (SELECT 1 FROM races WHERE name='temenos')");
        $this->addSql("UPDATE action_conditions c JOIN actions a ON a.id=c.action_id
            SET c.parameters=JSON_OBJECT('allowed',JSON_ARRAY('temenos')) WHERE a.name='venerer' AND c.conditionType='TargetRace'");
        $this->addSql("UPDATE actions SET text='Découvrez une divinité au contact de son Temenos.' WHERE name='venerer'");

        // Some installations only seeded player actions, leaving new characters unable to worship.
        foreach (['prier','venerer','consacrer'] as $name) {
            $this->addSql("INSERT INTO race_starter_actions(race_id,name,position)
                SELECT r.id,?,COALESCE(MAX(s.position),0)+1 FROM races r LEFT JOIN race_starter_actions s ON s.race_id=r.id
                WHERE (r.playable=1 OR EXISTS(SELECT 1 FROM race_starter_actions t WHERE t.race_id=r.id AND t.name='prier'))
                AND NOT EXISTS(SELECT 1 FROM race_starter_actions t WHERE t.race_id=r.id AND t.name=?)
                GROUP BY r.id",[$name,$name]);
            $this->addSql("INSERT INTO players_actions(player_id,name,type)
                SELECT p.id,?,'' FROM players p WHERE (p.player_type='real' OR EXISTS(
                    SELECT 1 FROM players_actions a WHERE a.player_id=p.id AND a.name='prier'))
                AND NOT EXISTS(SELECT 1 FROM players_actions a WHERE a.player_id=p.id AND a.name=?)",[$name,$name]);
        }
        $this->addSql("DELETE o FROM players_options o JOIN cults c ON c.god_id=o.player_id WHERE o.name='prayable'");
    }

    private function addRevelations(): void
    {
        // Keep the catalogue and acquisitions if the cult is temporarily withdrawn.
        $this->addSql("CREATE TABLE IF NOT EXISTS cult_revelations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            god_id INT NOT NULL,
            title VARCHAR(160) NOT NULL,
            body TEXT NOT NULL,
            threshold INT NOT NULL,
            display_order INT NOT NULL DEFAULT 0,
            published TINYINT(1) NOT NULL DEFAULT 0,
            illustration MEDIUMBLOB NULL,
            image_mime VARCHAR(32) NULL,
            image_alt VARCHAR(255) NULL,
            INDEX (god_id, display_order, id),
            FOREIGN KEY (god_id) REFERENCES players(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql("CREATE TABLE IF NOT EXISTS player_revelations (
            player_id INT NOT NULL,
            revelation_id INT NOT NULL,
            unlocked_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            PRIMARY KEY (player_id, revelation_id),
            FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE,
            FOREIGN KEY (revelation_id) REFERENCES cult_revelations(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->addSql('INSERT INTO player_revelations (player_id, revelation_id)
            SELECT pg.player_id, r.id FROM player_gods pg
            JOIN cult_revelations r ON r.god_id=pg.god_id AND r.published=1 AND r.threshold<=pg.max_affinity
            LEFT JOIN player_revelations pr ON pr.player_id=pg.player_id AND pr.revelation_id=r.id
            WHERE pr.player_id IS NULL');
    }

    private function addChants(): void
    {
        $this->addSql('ALTER TABLE effects
            MODIFY roll_attack_mod DECIMAL(9,6) NOT NULL DEFAULT 0,
            MODIFY roll_defense_mod DECIMAL(9,6) NOT NULL DEFAULT 0,
            MODIFY damage_dealt_mod DECIMAL(9,6) NOT NULL DEFAULT 0,
            MODIFY damage_taken_mod DECIMAL(9,6) NOT NULL DEFAULT 0,
            MODIFY push_attack_mod DECIMAL(9,6) NOT NULL DEFAULT 0,
            MODIFY push_defense_mod DECIMAL(9,6) NOT NULL DEFAULT 0');
        $this->addSql("INSERT INTO effects (name, label, icon)
            SELECT CONCAT('chant_divin_', c.god_id), CONCAT('Chant (', LEFT(p.name, 92), ')'), 'fai-s-music'
            FROM cults c JOIN players p ON p.id = c.god_id
            LEFT JOIN effects e ON e.name = CONCAT('chant_divin_', c.god_id)
            WHERE e.id IS NULL");
    }

    private function addInstruments(Schema $schema): void
    {
        $items = $schema->getTable('items');
        if ($items->hasColumn('instrument_bonus')) {
            if ($items->getColumn('instrument_bonus')->getLength() < 255) {
                $this->addSql("ALTER TABLE items MODIFY instrument_bonus VARCHAR(255) NOT NULL DEFAULT ''");
            }
            return;
        }
        $this->addSql("ALTER TABLE items ADD instrument_bonus VARCHAR(255) NOT NULL DEFAULT ''");
        foreach ([
            'phorminx' => ['free_movement', 'Ses cordes en boyau de bélier vibrent au rythme des pas des pèlerins. Même au repos, on y entend la longue marche vers le temple.'],
            'aulos' => ['intensity', 'Deux roseaux taillés sur la même rive. Le premier chante avec le musicien, le second lui répond avec la voix de son dieu.'],
            'cornemuse' => ['radius', 'Les bergers disent que son bourdon traverse les cols avant que le vent ait tourné.'],
            'cymbale' => ['duration', 'Le bronze porte encore la marque du marteau sacré. Bien après le dernier coup, les fidèles en sentent le frémissement au creux des mains.'],
            'carnyx' => ['half_faith', 'À chaque souffle, la langue de bronze claque dans la gueule du sanglier. Les anciens prêtres y reconnaissaient le grognement du premier gardien des autels.'],
        ] as $name => [$bonus, $text]) {
            $this->addSql('INSERT INTO items (name) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM items WHERE name=?)',
                [$name, $name]);
            $this->addSql("UPDATE items SET stats_in_db=1, type='instrument', emplacement='instrument',
                label=COALESCE(NULLIF(label,''), ?), instrument_bonus=?, text=? WHERE name=?",
                [ucfirst($name), $bonus, $text, $name]);
        }
    }

    private function addExperience(): void
    {
        // The chant has a dedicated endpoint. Expose its type without offering a second action in the builder.
        $this->addSql("INSERT INTO action_types (type_key, label, is_abstract)
            SELECT 'divine_chant', 'Chant divin', 1 WHERE NOT EXISTS (SELECT 1 FROM action_types WHERE type_key='divine_chant')");
        $this->addSql("INSERT INTO action_type_logs (type_key, actor_template)
            SELECT 'divine_chant', '{actor} a chanté le {action}.' WHERE NOT EXISTS (SELECT 1 FROM action_type_logs WHERE type_key='divine_chant')");
        $this->addSql("INSERT INTO action_type_xp (type_key, mode, params)
            SELECT 'divine_chant', 'linear', ? WHERE NOT EXISTS (SELECT 1 FROM action_type_xp WHERE type_key='divine_chant')",
            [json_encode(['baseNonZero'=>1, 'perAction'=>1, 'baseZero'=>0], JSON_THROW_ON_ERROR)]);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les affiliations, révélations, messages et objets doivent être préservés.');
    }
}
