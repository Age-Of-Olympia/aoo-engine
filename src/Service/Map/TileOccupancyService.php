<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Enum\EntityCategory;
use App\Service\RaceService;
use Doctrine\DBAL\Connection;

/**
 * Single source for "can a step land on this tile?", and its two neighbours
 * "can something land here?" and "can something be built here?".
 *
 * Core rule: a thing blocks the step if it blocks AND the mover can see it.
 * Structures are scenery and always seen; characters follow the plan's
 * `player_visibility` and their own hidden mode.
 */
final class TileOccupancyService
{

    private Connection $conn;
    private RaceService $raceService;

    public function __construct(?Connection $conn = null, ?RaceService $raceService = null)
    {
        $this->conn = $conn ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->raceService = $raceService ?? new RaceService();
    }

    /**
     * @param int  $moverId who is moving (players id; negative = NPC)
     * @param bool $charactersVisible plan's `player_visibility`; false when the
     *             plan has no JSON at all, matching the render rule
     *
     * @return string|null refusal reason, or null when the tile is walkable
     */
    public function stepRefusal(int $coordsId, int $moverId, bool $charactersVisible): ?string
    {
        return $this->blockedForStep([$coordsId], $moverId, $charactersVisible)[$coordsId] ?? null;
    }

    /**
     * Same rule over a whole field of view — three queries for the lot,
     * rather than three per tile. `stepRefusal()` calls it with one element.
     *
     * @param list<int> $coordsIds
     * @return array<int, string> coords_id => reason, blocked tiles only
     */
    /**
     * Cells something PERMANENT already refuses the step on.
     *
     * Answers what a `forbidden` trigger adds: a fence duplicating a wall is
     * dead weight now that the wall refuses by itself, and it lies — remove
     * the wall and the fence keeps standing, invisible.
     *
     * Characters are deliberately out: someone standing in a doorway blocks
     * it for a turn, which is no reason to call a fence redundant.
     *
     * @param list<int> $coordsIds
     * @return array<int, string> coords_id => what blocks it
     */
    public function permanentlyBlocked(array $coordsIds): array
    {
        $coordsIds = array_values(array_unique(array_map('intval', $coordsIds)));

        if ($coordsIds === []) {
            return [];
        }

        $in = implode(',', $coordsIds);
        $blocked = [];

        /* Les deux catalogues, gardés séparés : c'est le discriminant qui dit
         * lequel interroger, un nom seul ne le dirait pas. */
        $passableBy = (new \App\Service\ObstructionService($this->conn, $this->raceService))
            ->passableTypeNames();

        foreach ($this->occupations($in) as $row) {
            $verdict = EntityCellService::STEP_VERDICTS[(string) $row['role']] ?? null;

            if ($verdict === false) {
                continue; /* a drawing order screens nothing */
            }

            $passable = (string) ($row['player_type'] ?? '') === \App\Service\ObstructionService::ITEM_TYPE
                ? $passableBy['item']
                : $passableBy['race'];

            if ($verdict === null && in_array((string) $row['race'], $passable, true)) {
                continue;
            }

            if (!EntityCategory::fromPlayerType($row['player_type'] ?? null)->isStructure()) {
                continue; /* a character is not a wall */
            }

            $blocked[(int) $row['coords_id']] ??= (string) $row['race'];
        }

        return $blocked;
    }

    public function blockedForStep(array $coordsIds, int $moverId, bool $charactersVisible): array
    {
        $coordsIds = array_values(array_unique(array_map('intval', $coordsIds)));
        if ($coordsIds === []) {
            return [];
        }

        $in = implode(',', $coordsIds);
        $blocked = [];

        foreach ($this->conn->fetchFirstColumn(
            "SELECT coords_id FROM map_triggers WHERE name = 'forbidden' AND coords_id IN ({$in})"
        ) as $id) {
            $blocked[(int) $id] = 'Impossible de se rendre à cet endroit.';
        }

        /* Les deux catalogues, gardés séparés : c'est le discriminant qui dit
         * lequel interroger, un nom seul ne le dirait pas. */
        $passableBy = (new \App\Service\ObstructionService($this->conn, $this->raceService))
            ->passableTypeNames();
        $doors = $this->raceService->getDoorRaceNames();

        foreach ($this->occupations($in) as $row) {
            if ((int) $row['id'] === $moverId) {
                continue;
            }

            // An open door is walked through; a chest's lid decides its
            // contents, not passage. Doors are race types only, hence the
            // discriminator check against homonymous items.
            if ((string) ($row['player_type'] ?? '') !== \App\Service\ObstructionService::ITEM_TYPE
                && in_array((string) $row['race'], $doors, true)
                && (int) $row['is_open'] === 1) {
                continue;
            }

            $verdict = EntityCellService::STEP_VERDICTS[(string) $row['role']] ?? null;

            if ($verdict === false) {
                continue; /* walkable whatever the type says */
            }

            $passable = (string) ($row['player_type'] ?? '') === \App\Service\ObstructionService::ITEM_TYPE
                ? $passableBy['item']
                : $passableBy['race'];

            if ($verdict === null && in_array((string) $row['race'], $passable, true)) {
                continue;
            }

            $isStructure = EntityCategory::fromPlayerType($row['player_type'] ?? null)->isStructure();

            if (!$isStructure) {
                /* Un plan qui masque les personnages (isolation du tutoriel)
                 * masque les AUTRES joueurs — les PNJ y restent dessinés
                 * (View.php n'écarte que id > 0), donc ils barrent le pas :
                 * on ne traverse pas la Gaïa qu'on a devant soi. */
                $isNpc = (string) ($row['player_type'] ?? '') === 'npc';

                if ($row['invisible'] !== null || (!$charactersVisible && !$isNpc)) {
                    continue;
                }
            }

            $blocked[(int) $row['coords_id']] ??= $row['name'] . ' obstrue ton chemin.';
        }

        return $blocked;
    }

    /**
     * Which entity holds which of the given tiles, cell by cell.
     *
     * @param string $in coords_id list, already cast to integers
     * @return list<array{id: int|string, coords_id: int|string, role: string, name: string, race: string, player_type: ?string, is_open: int|string, invisible: ?int}>
     */
    private function occupations(string $in): array
    {
        $rows = $this->conn->fetchAllAssociative(
            "SELECT p.id, occupied.coords_id, occupied.role, p.name, p.race, p.player_type, p.is_open,
                    (SELECT 1 FROM players_options o
                      WHERE o.player_id = p.id AND o.name = 'invisibleMode' LIMIT 1) AS invisible
               FROM (" . self::heldSql($in) . ") AS occupied
               JOIN players p ON p.id = occupied.player_id"
        );

        /* Both sources list the origin cell, so the same (entity, tile) pair
         * shows up twice; an explicit role wins over `part`, which decides nothing. */
        $occupations = [];

        foreach ($rows as $row) {
            $pair = $row['id'] . ':' . $row['coords_id'];

            if (!isset($occupations[$pair]) || (string) $row['role'] !== EntityCellService::ROLE_PART) {
                $occupations[$pair] = $row;
            }
        }

        return array_values($occupations);
    }

    /**
     * "Does an entity hold this tile?" — one definition, shared by the three
     * verbs. `entity_cells` and `players.coords_id` ADD UP: an entity moved
     * without `syncCells()` keeps stale cells, and dropping either source
     * would make it walk-through where it actually stands.
     *
     * What is merely DROPPED is excluded: it lies on the tile without holding
     * it. Counting it would make a sword on the floor block construction and
     * bar the step, which no ground loot has ever done.
     *
     * @param string $in coords_id list, already cast to integers
     */
    private static function heldSql(string $in): string
    {
        return "SELECT player_id, coords_id, role
                  FROM entity_cells
                 WHERE coords_id IN ({$in})
                 UNION ALL
                SELECT id, coords_id, '" . EntityCellService::ROLE_PART . "'
                  FROM players
                 WHERE coords_id IN ({$in})
                   AND slot <> '" . EntityLocationService::SLOT_DROPPED . "'";
    }

    /** Name of an entity holding this tile, at any title; null when none does.
     * A hidden character stays anonymous: the refusal must not unmask it. */
    private function holderOf(int $coordsId, bool $countScenery = false): ?string
    {
        $exceptScenery = $countScenery ? '' : " AND p.player_type <> 'scenery'";

        $name = $this->conn->fetchOne(
            "SELECT CASE WHEN EXISTS (SELECT 1 FROM players_options o
                                        WHERE o.player_id = p.id AND o.name = 'invisibleMode')
                         THEN 'une entité'
                         ELSE p.name END
               FROM (" . self::heldSql((string) $coordsId) . ") AS held
               JOIN players p ON p.id = held.player_id
              WHERE 1" . $exceptScenery . '
              LIMIT 1'
        );

        return $name === false ? null : (string) $name;
    }

    /**
     * Natural ground around a cell, where a creature left to itself walks: a
     * ground tile, not full of rock, nothing that blocks a step, no element
     * but blood, and no trigger (stairs, teleporters, forbidden cells).
     *
     * @return array<string, int> "x,y" => coords id
     */
    public function openGroundAround(string $plan, int $z, int $x, int $y, int $range, int $moverId): array
    {
        $cells = [];
        foreach ($this->conn->fetchAllAssociative(
            "SELECT c.id, c.x, c.y FROM coords c
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?
               AND EXISTS (SELECT 1 FROM map_tiles t WHERE t.coords_id = c.id AND t.foreground = 0)
               AND NOT EXISTS (SELECT 1 FROM map_elements e WHERE e.coords_id = c.id AND e.name <> 'sang')
               AND NOT EXISTS (SELECT 1 FROM map_triggers g WHERE g.coords_id = c.id AND g.name <> 'grow')",
            [$plan, $z, $x - $range, $x + $range, $y - $range, $y + $range]
        ) as $row) {
            $cells[(int) $row['id']] = [(int) $row['x'], (int) $row['y']];
        }
        $blocked = $this->blockedForStep(array_keys($cells), $moverId, true);
        $full = (new SolidGroundService($this->conn))->fullAmong($plan, $z, array_values($cells));

        $open = [];
        foreach ($cells as $id => [$cellX, $cellY]) {
            if (!isset($blocked[$id]) && !isset($full["$cellX,$cellY"])) {
                $open["$cellX,$cellY"] = $id;
            }
        }

        return $open;
    }

    /**
     * Landing question: is the tile EMPTY? Stricter than the step — every
     * trigger counts, and neither hidden mode nor plan visibility applies.
     * Elements do not: one is pushed into water or lava.
     */
    public function isVacant(int $coordsId): bool
    {
        foreach ($this->occupations((string) $coordsId) as $row) {
            if ($this->fillsForLanding((string) $row['race'], $row['player_type'])) {
                return false;
            }
        }

        return !(bool) $this->conn->fetchOne(
            'SELECT 1 FROM map_triggers WHERE coords_id = ? LIMIT 1',
            [$coordsId]
        );
    }

    /** @var array{race: list<string>, item: list<string>}|null */
    private ?array $passableBy = null;

    /**
     * Whether an entity of this type fills a tile one lands on. Decor and
     * the types one walks through (roads, plants…) do not: one walks on
     * them, so one lands on them.
     */
    public function fillsForLanding(string $race, ?string $playerType): bool
    {
        if ($playerType === 'scenery') {
            return false;
        }

        $this->passableBy ??= (new \App\Service\ObstructionService($this->conn, $this->raceService))
            ->passableTypeNames();

        $passable = $playerType === \App\Service\ObstructionService::ITEM_TYPE
            ? $this->passableBy['item']
            : $this->passableBy['race'];

        return !in_array($race, $passable, true);
    }

    /**
     * Building question: counts elements (water, lava, blood) unless the
     * catalogue declares them buildable over, and ignores triggers — so a
     * teleporter can be built on but not landed on. Legacy behaviour, kept.
     *
     * @return string|null refusal reason, or null when buildable
     */
    public function buildRefusal(int $coordsId, bool $overScenery = false): ?string
    {
        /* Decor counts as occupied for a PLAYER: one does not raise a wall
         * through a statue. An animator placing from the editor may, to tuck
         * something behind it — hence the flag rather than a blanket rule. */
        $holder = $this->holderOf($coordsId, !$overScenery);
        if ($holder !== null) {
            /* Escaped: build refusals land in HTML action logs. */
            return 'Case occupée par ' . htmlspecialchars($holder) . '.';
        }

        /* Same rule for elements (water, lava…): they stop a player's
         * construire, not an animator composing a map from the editors. */
        if ($overScenery) {
            return null;
        }

        $elements = new \App\Service\MapElementService();
        foreach ($this->conn->fetchFirstColumn('SELECT name FROM map_elements WHERE coords_id = ?', [$coordsId]) as $element) {
            if (!$elements->isBuildableOver((string) $element)) {
                return 'Case occupée par un élément (' . $element . ').';
            }
        }

        return null;
    }

    /** Same condition as the render (`Classes/View.php`): hidden characters do not block. */
    public static function charactersVisibleOn(?object $planJson): bool
    {
        if (!$planJson) {
            return false;
        }

        return !(isset($planJson->player_visibility) && $planJson->player_visibility === false);
    }
}
