<?php

namespace App\Monster;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/** The types of monster and their loot, as admin › Monstres reads and saves them. Caracs stay on the race. */
final class MonsterCatalog
{
    /** The kinds of fire: a building on the board, an item worn */
    public const BUILDING = 'batiment';
    public const WORN = 'porte';

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * @return list<array{race_id: int, name: string, label: string, temper: string, starts_asleep: bool, level: int, xp: ?int,
     *     chase_range: int, territory_radius: int, pack_size: int, keeps_to_lair: bool, fears_fire: bool, attack_action: string, attack_range: int, strike_backs: int, attack_text: string, sign_text: ?string, carcass: ?string, alive: int, loot: list<array{item: string, n_min: int, n_max: int, chance: int}>}>
     */
    public function all(): array
    {
        $loot = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT l.*, i.name FROM monster_loot l JOIN items i ON i.id = l.item_id ORDER BY l.chance DESC, i.name'
        ) as $row) {
            $loot[(int) $row['race_id']][] = [
                'item' => (string) $row['name'], 'n_min' => (int) $row['n_min'], 'n_max' => (int) $row['n_max'], 'chance' => (int) $row['chance'],
            ];
        }

        return array_map(static fn (array $row): array => [
            'race_id' => (int) $row['race_id'],
            'name' => (string) $row['name'],
            'label' => (string) ($row['label'] ?: $row['name']),
            'temper' => (string) $row['temper'],
            'starts_asleep' => (bool) $row['starts_asleep'],
            'level' => (int) $row['level'],
            'xp' => $row['xp'] === null ? null : (int) $row['xp'],
            'chase_range' => (int) $row['chase_range'],
            'territory_radius' => (int) $row['territory_radius'],
            'pack_size' => (int) $row['pack_size'],
            'keeps_to_lair' => (bool) $row['keeps_to_lair'],
            'fears_fire' => (bool) $row['fears_fire'],
            'attack_action' => (string) $row['attack_action'],
            'attack_range' => (int) $row['attack_range'],
            'strike_backs' => (int) $row['strike_backs'],
            'attack_text' => (string) $row['attack_text'],
            'sign_text' => $row['sign_text'] === null ? null : (string) $row['sign_text'],
            'carcass' => $row['carcass'] === null ? null : (string) $row['carcass'],
            'alive' => (int) $row['alive'],
            'loot' => $loot[(int) $row['race_id']] ?? [],
        ], $this->db->fetchAllAssociative(
            'SELECT t.*, r.name, r.label,
                (SELECT COUNT(*) FROM monsters m JOIN players p ON p.id = m.player_id WHERE p.race = r.name AND m.state <> ?) AS alive
             FROM monster_types t JOIN races r ON r.id = t.race_id ORDER BY t.level, r.label',
            [State::Dead->value]
        ));
    }

    /**
     * What a form or a bundle says of a type, and nothing else: its keys become columns.
     *
     * @param array<string, mixed> $line
     * @return array{temper: string, starts_asleep: int, level: int, xp: ?int, chase_range: int, territory_radius: int, pack_size: int,
     *     keeps_to_lair: int, fears_fire: int, attack_action: string, attack_range: int, strike_backs: int, attack_text: string, sign_text: ?string, carcass: ?string}
     */
    public static function behaviour(array $line): array
    {
        $text = static fn (string $key): string => is_scalar($line[$key] ?? null) ? trim((string) $line[$key]) : '';

        return [
            'temper' => $text('temper'),
            'starts_asleep' => (int) !empty($line['starts_asleep']),
            'level' => (int) ($line['level'] ?? 1),
            'xp' => $text('xp') === '' ? null : (int) $text('xp'),
            'chase_range' => (int) ($line['chase_range'] ?? 0),
            'territory_radius' => (int) ($line['territory_radius'] ?? 0),
            'pack_size' => (int) ($line['pack_size'] ?? 1),
            'keeps_to_lair' => (int) !empty($line['keeps_to_lair']),
            'fears_fire' => (int) !empty($line['fears_fire']),
            'attack_action' => $text('attack_action'),
            'attack_range' => max(1, (int) ($line['attack_range'] ?? 1)),
            'strike_backs' => max(0, (int) ($line['strike_backs'] ?? 1)),
            'attack_text' => $text('attack_text') ?: 'attaque',
            'sign_text' => $text('sign_text') ?: null,
            'carcass' => $text('carcass') ?: null,
        ];
    }

    /**
     * @param array{temper: string, starts_asleep: int, level: int, xp: ?int, chase_range: int, territory_radius: int, pack_size: int,
     *     keeps_to_lair: int, fears_fire: int, attack_action: string, attack_range: int, strike_backs: int, attack_text: string, sign_text: ?string, carcass: ?string} $behaviour
     * @param list<array{item: string, n_min: int, n_max: int, chance: int}> $loot
     */
    public function save(int $raceId, array $behaviour, array $loot): void
    {
        if ($this->db->fetchOne("SELECT 1 FROM races WHERE id = ? AND kind = 'character'", [$raceId]) === false || !isset($this->tempers()[$behaviour['temper']])) {
            throw new InvalidArgumentException('Race ou tempérament inconnus.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM actions WHERE name = ?', [$behaviour['attack_action']]) === false) {
            throw new InvalidArgumentException('Action d\'attaque inconnue.');
        }
        if ($behaviour['carcass'] !== null && !isset($this->carcassTypes()[$behaviour['carcass']])) {
            throw new InvalidArgumentException('Carcasse « ' . $behaviour['carcass'] . ' » : bâtiment inconnu.');
        }
        if ($behaviour['level'] < 1 || $behaviour['pack_size'] < 1 || min((int) $behaviour['xp'], $behaviour['chase_range'], $behaviour['territory_radius']) < 0) {
            throw new InvalidArgumentException('Le rang et la meute doivent être supérieurs ou égaux à 1, et les autres nombres ne peuvent pas être négatifs.');
        }
        $this->db->transactional(static function (Connection $db) use ($raceId, $behaviour, $loot): void {
            $columns = array_keys($behaviour);
            $db->executeStatement(
                'INSERT INTO monster_types (race_id, ' . implode(', ', $columns) . ') VALUES (?' . str_repeat(', ?', count($columns)) . ')
                 ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "{$c} = VALUES({$c})", $columns)),
                [$raceId, ...array_values($behaviour)]
            );
            $db->delete('monster_loot', ['race_id' => $raceId]);
            foreach ($loot as $line) {
                if ($line['n_min'] < 1 || $line['n_max'] < $line['n_min'] || $line['chance'] < 1 || $line['chance'] > 100) {
                    throw new InvalidArgumentException('Butin « ' . $line['item'] . ' » : il faut au moins 1 objet, un maximum supérieur ou égal au minimum et une chance entre 1 et 100 %.');
                }
                if ($db->executeStatement(
                    'INSERT IGNORE INTO monster_loot (race_id, item_id, n_min, n_max, chance) SELECT ?, MIN(id), ?, ?, ? FROM items WHERE name = ? HAVING MIN(id) IS NOT NULL',
                    [$raceId, $line['n_min'], $line['n_max'], $line['chance'], $line['item']]
                ) === 0) {
                    throw new InvalidArgumentException('Butin « ' . $line['item'] . ' » : cet objet n\'existe pas ou il est deux fois dans la liste.');
                }
            }
        });
    }

    /** @return array<string, string> name => label of the structures a monster may leave behind */
    public function carcassTypes(): array
    {
        return $this->db->fetchAllKeyValue("SELECT name, label FROM races WHERE type_kind = 'building' ORDER BY label");
    }

    /** @return array<string, array<string, scalar|null>> code => line of `monster_tempers`, the most fearful first */
    public function tempers(): array
    {
        return array_column($this->db->fetchAllAssociative('SELECT * FROM monster_tempers ORDER BY attacks_from DESC, dying_under DESC, code'), null, 'code');
    }

    /**
     * Replace all the tempers; a line without its code is removed. Types saved
     * with them may leave a temper that goes, or take one that comes.
     *
     * @param ?list<array<string, string>> $lines null: the tempers stay
     * @param array<int, array{0: array{temper: string, starts_asleep: int, level: int, xp: ?int, chase_range: int, territory_radius: int, pack_size: int,
     *     keeps_to_lair: int, fears_fire: int, attack_action: string, attack_range: int, strike_backs: int, attack_text: string, sign_text: ?string, carcass: ?string}, 1: list<array{item: string, n_min: int, n_max: int, chance: int}>}> $types race id => behaviour, loot
     */
    public function saveTempers(?array $lines, array $types = []): void
    {
        $this->db->transactional(function (Connection $db) use ($lines, $types): void {
            if ($lines !== null) {
                $this->replaceTempers($lines);
            }
            foreach ($types as $raceId => [$behaviour, $loot]) {
                $this->save($raceId, $behaviour, $loot);
            }
            $orphan = $db->fetchOne('SELECT temper FROM monster_types WHERE temper NOT IN (SELECT code FROM monster_tempers) LIMIT 1');
            if ($orphan !== false) {
                throw new InvalidArgumentException("Des monstres ont encore le tempérament « {$orphan} ». Aucune modification enregistrée.");
            }
        });
    }

    /** @param list<array<string, string>> $lines */
    private function replaceTempers(array $lines): void
    {
        $this->replace('monster_tempers', 'code', array_map(static fn (array $line): array => [
            'code' => preg_match('/^[a-z0-9_]{1,16}$/', $line['code']) === 1 ? $line['code']
                : throw new InvalidArgumentException("« {$line['code']} » : un code contient 16 caractères au maximum : minuscules sans accent, chiffres et _."),
            'label' => $line['label'] ?: $line['code'],
            'hint' => $line['hint'],
            'attacks_from' => max(0, (int) $line['attacks_from']),
            'flees_under' => max(0, (int) $line['flees_under']),
            'hesitation' => max(100, (int) $line['hesitation']),
            'dying_under' => min(100, max(0, (int) $line['dying_under'])),
            'frightening' => (int) !empty($line['frightening']),
        ], self::filled($lines, 'code')));
    }

    /**
     * Replace the whole table; a line without its distance is removed.
     *
     * @param list<array<string, string>> $lines
     */
    public function saveNoticeChances(array $lines): void
    {
        $this->replace('monster_notice_chances', 'distance', array_map(static fn (array $line): array => [
            'distance' => max(1, (int) $line['distance']),
            'awake' => min(100, max(0, (int) $line['awake'])),
            'asleep' => min(100, max(0, (int) $line['asleep'])),
        ], self::filled($lines, 'distance')));
    }

    /** @return list<array{name: string, kind: string, reach: int}> what keeps away those that fear fire */
    public function fires(): array
    {
        return array_map(static fn (array $row): array => ['name' => (string) $row['name'], 'kind' => (string) $row['kind'], 'reach' => (int) $row['reach']], $this->db->fetchAllAssociative(
            'SELECT COALESCE(r.name, i.name) AS name, IF(f.race_id IS NULL, ?, ?) AS kind, f.reach
             FROM monster_fires f LEFT JOIN races r ON r.id = f.race_id LEFT JOIN items i ON i.id = f.item_id ORDER BY kind, name',
            [self::WORN, self::BUILDING]
        ));
    }

    /**
     * Replace the whole list; a line without its name is removed.
     *
     * @param list<array<string, string>> $lines
     */
    public function saveFires(array $lines): void
    {
        $rows = array_map(function (array $line): array {
            $isWorn = ($line['kind'] ?? '') === self::WORN;
            $id = $this->db->fetchOne($isWorn ? 'SELECT MIN(id) FROM items WHERE name = ?' : "SELECT MIN(id) FROM races WHERE name = ? AND kind = 'structure'", [$line['name']])
                ?: throw new InvalidArgumentException('« ' . $line['name'] . ' » : ' . ($isWorn ? 'objet inconnu.' : 'bâtiment inconnu.'));

            return ['race_id' => $isWorn ? null : (int) $id, 'item_id' => $isWorn ? (int) $id : null, 'reach' => $isWorn ? 0 : max(1, (int) ($line['reach'] ?? 1))];
        }, self::filled($lines, 'name'));
        if (count(array_unique(array_map(static fn (array $row): string => $row['race_id'] . '/' . $row['item_id'], $rows))) !== count($rows)) {
            throw new InvalidArgumentException('Deux lignes ont le même nom.');
        }
        $this->rewrite('monster_fires', $rows);
    }

    /**
     * @param list<array<string, string>> $lines
     * @return list<array<string, string>>
     */
    private static function filled(array $lines, string $key): array
    {
        return array_values(array_filter($lines, static fn (array $line): bool => ($line[$key] ?? '') !== ''));
    }

    /** @param list<array<string, int|string>> $rows */
    private function replace(string $table, string $key, array $rows): void
    {
        if ($rows === [] || count(array_unique(array_column($rows, $key))) !== count($rows)) {
            throw new InvalidArgumentException('Il faut au moins une ligne, et deux lignes ne peuvent pas avoir le même nom.');
        }
        $this->rewrite($table, $rows);
    }

    /** @param list<array<string, int|string|null>> $rows */
    private function rewrite(string $table, array $rows): void
    {
        $this->db->transactional(static function (Connection $db) use ($table, $rows): void {
            $db->executeStatement("DELETE FROM {$table}");
            foreach ($rows as $row) {
                $db->insert($table, $row);
            }
        });
    }
}
