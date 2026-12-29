<?php

namespace App\Monster;

use App\Factory\EntityManagerFactory;
use App\Service\LootSpillService;
use App\Service\Map\BiomeEvents;
use App\Service\Map\BoardChanges;
use App\Service\Map\CharacterMoveService;
use App\Service\Map\EntityLocationService;
use App\Service\ProgressionService;
use App\Service\TurnScheduleService;
use App\Service\TurnService;
use Classes\Player;
use Doctrine\DBAL\Connection;

/**
 * A monster appears, and dies. It is an NPC with a row in `monsters`; its
 * loot is drawn when it appears; it stays in its carcass, or falls where it dies. It does not go to
 * the Enfers: it leaves the board, its row stays for the events naming it.
 */
final class MonsterLife
{
    private const IMAGE_DIR = 'monstres';

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** Only an NPC can be one: anyone else answers without a query. */
    public static function isMonster(int $id): bool
    {
        return $id < 0 && EntityManagerFactory::getEntityManager()->getConnection()
            ->fetchOne('SELECT 1 FROM monsters WHERE player_id = ?', [$id]) !== false;
    }

    /**
     * @param string $race a type of the `monster_types` catalogue
     * @return int its players id
     */
    public function appear(string $race, int $coordsId, ?int $biomeId = null): int
    {
        $type = $this->db->fetchAssociative(
            'SELECT t.*, r.label, r.spd, r.description FROM monster_types t JOIN races r ON r.id = t.race_id WHERE r.name = ?',
            [$race]
        );
        $cell = $this->db->fetchAssociative('SELECT x, y FROM coords WHERE id = ?', [$coordsId]);
        if ($type === false || $cell === false) {
            throw new \InvalidArgumentException('Type de monstre ou case inconnus.');
        }

        $id = Player::put_player((string) $type['label'], $race, true);
        $this->db->update('players', [
            'avatar' => self::image('avatars', $race),
            'portrait' => self::image('portraits', $race),
            'faction' => '',
            'text' => (string) $type['description'],
        ], ['id' => $id]);
        (new ProgressionService($this->db))->gain($id, 0, 0, max(1, (int) $type['level']));
        $this->db->insert('monsters', [
            'player_id' => $id,
            'state' => ($type['starts_asleep'] ? State::Asleep : State::Wandering)->value,
            'biome_id' => $biomeId,
            'home_x' => (int) $cell['x'],
            'home_y' => (int) $cell['y'],
        ]);
        $this->drawLoot($id, (int) $type['race_id']);
        // Monsters born the same night must not all play at the same hour
        (new TurnService($this->db))->setNextTurnTime($id, time() + random_int(1, TurnScheduleService::turnDurationSeconds((int) $type['spd'])));

        (new CharacterMoveService($this->db))->move($id, $coordsId, BiomeEvents::None);
        BoardChanges::cellId($coordsId);

        return $id;
    }

    /**
     * It leaves the board, and its loot where it stood.
     *
     * @param ?Player $killer a carcass that cannot lie there goes to the free cell closest to them
     * @return ?Spoils null when it had none
     */
    public function die(Player $monster, ?Player $killer = null): ?Spoils
    {
        $coords = $monster->getCoords();
        $carcasses = new Carcasses($this->db);
        $carcassType = $carcasses->typeLeftBy((string) $monster->data->race);
        if ($carcassType === null || $coords === null) {
            $loot = array_values((new LootSpillService())->spill($monster, holderSurvives: true));
            $this->remove((int) $monster->id);
            $carcassCell = null;
        } else {
            $stacks = $carcasses->contentsOf((int) $monster->id);
            // Its cell must be free before the carcass takes it
            $this->remove((int) $monster->id);
            $carcassCell = $carcasses->leave($carcassType, (string) $monster->data->name, $coords, $stacks, $killer?->getCoords());
            $loot = array_map(Carcasses::label(...), $stacks);
        }

        if ($loot === [] || $coords === null) {
            return null;
        }
        $cell = $carcassCell ?? $coords;

        return new Spoils((string) $monster->data->name, $loot, (int) $cell->x, (int) $cell->y, $carcassCell !== null);
    }

    /** Off the board with nothing left behind (an animator takes it away). */
    public function remove(int $id): void
    {
        $coordsId = (int) (new EntityLocationService($this->db))->cellOf($id);
        $this->db->transactional(static function (Connection $db) use ($id): void {
            foreach (['players_bonus', 'players_effects', 'players_items', 'players_assists'] as $table) {
                $db->delete($table, [$table === 'players_assists' ? 'target_id' : 'player_id' => $id]);
            }
            $db->update('monsters', ['state' => State::Dead->value, 'target_id' => null], ['player_id' => $id]);
            (new EntityLocationService($db))->shelve($id);
        });
        BoardChanges::cellId($coordsId);
    }

    /** XP the kill shares: the type's own, else null (by rank, as for any NPC). */
    public static function killXp(int $id): ?int
    {
        $xp = $id < 0 ? EntityManagerFactory::getEntityManager()->getConnection()->fetchOne(
            'SELECT t.xp FROM monsters m JOIN players p ON p.id = m.player_id JOIN races r ON r.name = p.race
             JOIN monster_types t ON t.race_id = r.id WHERE m.player_id = ?',
            [$id]
        ) : null;

        return is_numeric($xp) ? (int) $xp : null;
    }

    private function drawLoot(int $id, int $raceId): void
    {
        foreach ($this->db->fetchAllAssociative('SELECT item_id, n_min, n_max, chance FROM monster_loot WHERE race_id = ?', [$raceId]) as $loot) {
            if (random_int(1, 100) <= (int) $loot['chance']) {
                $this->db->insert('players_items', [
                    'player_id' => $id,
                    'item_id' => (int) $loot['item_id'],
                    'n' => random_int((int) $loot['n_min'], max((int) $loot['n_min'], (int) $loot['n_max'])),
                ]);
            }
        }
    }

    /** @param string $family avatars or portraits */
    public static function image(string $family, string $race, string $size = ''): string
    {
        return 'img/' . $family . '/' . self::IMAGE_DIR . '/' . $race . $size . '.webp';
    }
}
