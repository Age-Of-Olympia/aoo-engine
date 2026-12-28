<?php

namespace App\Discovery;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Monster\MonsterLife;
use Classes\Player;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The creatures a player has looked at. Hunting fills their page: how many
 * they brought down, and what those were seen to drop.
 */
final class CreatureBook implements Chapter
{
    private Connection $db;
    private Discoveries $discoveries;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->discoveries = new Discoveries($this->db);
    }

    public function see(Player $viewer, Player $target): void
    {
        if (self::isKeptBy((int) $viewer->id) && MonsterLife::isMonster((int) $target->id)) {
            $this->discoveries->record((int) $viewer->id, Book::Creatures, (string) $target->data->race, static fn (array $notes): array => $notes);
        }
    }

    /** @param list<string> $loot labels of what it dropped */
    public function kill(int $hunterId, string $race, array $loot): void
    {
        if (!self::isKeptBy($hunterId)) {
            return;
        }
        $this->discoveries->record($hunterId, Book::Creatures, $race, static fn (array $notes): array => [
            'kills' => ($notes['kills'] ?? 0) + 1,
            'loot' => array_values(array_unique([...$notes['loot'] ?? [], ...$loot])),
        ]);
    }

    public function pages(Player $player): array
    {
        $found = $this->discoveries->in((int) $player->id, Book::Creatures);
        $items = $this->db->fetchAllKeyValue('SELECT i.label, i.name FROM monster_loot l JOIN items i ON i.id = l.item_id');

        return array_map(static function (array $race) use ($found, $items): Page {
            $discovery = $found[$race['name']];
            $kills = (int) ($discovery->notes['kills'] ?? 0);
            $pinned = [];
            foreach ($discovery->notes['loot'] ?? [] as $label) {
                if (isset($items[$label])) {
                    $pinned[$label] = 'img/items/' . $items[$label] . '_mini.webp';
                }
            }

            return new Page(
                (string) $race['label'],
                MonsterLife::image('portraits', (string) $race['name']),
                (string) $race['description'],
                ['Vu le ' . $discovery->day() . ($kills === 0 ? '' : ', vaincu ' . $kills . ' fois')],
                $pinned,
                $kills === 0
            );
        }, $this->db->fetchAllAssociative(
            'SELECT r.name, r.label, r.description FROM monster_types t JOIN races r ON r.id = t.race_id WHERE r.name IN (?) ORDER BY t.level, r.label',
            [self::names($found)],
            [ArrayParameterType::STRING]
        ));
    }

    /** Those that live in a biome, and those already found: a type no one can meet is not missing. */
    public function size(Player $player): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM monster_types t JOIN races r ON r.id = t.race_id
              WHERE r.name IN (?) OR EXISTS (SELECT 1 FROM biome_populations p WHERE p.race_id = t.race_id)
                 OR EXISTS (SELECT 1 FROM biome_type_populations p WHERE p.race_id = t.race_id)',
            [self::names($this->discoveries->in((int) $player->id, Book::Creatures))],
            [ArrayParameterType::STRING]
        );
    }

    /**
     * @param array<string, Discovery> $found
     * @return list<string> race names; the empty one matches nothing, and keeps the list from being empty
     */
    private static function names(array $found): array
    {
        return ['', ...array_map(strval(...), array_keys($found))];
    }

    private static function isKeptBy(int $playerId): bool
    {
        return $playerId > 0 && Modules::on(Module::Notebook, $playerId);
    }
}
