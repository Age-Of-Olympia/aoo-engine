<?php

namespace App\Service\Map;

use Classes\Db;
use Classes\Player;

/**
 * The single path for "the board changed". Code that changes what a board
 * shows says WHAT changed; this class finds WHO sees it (board_views, the
 * area each board was drawn with) and tells them through notify(), today by
 * flagging the board stale (polled by the HUD) and dropping its cached SVG.
 * A push channel (websockets…) plugs into notify() and nowhere else.
 *
 * Guarded by tests/Various/BoardChangesGuardTest.php: no other file deletes a
 * cached board or touches board_views.
 */
final class BoardChanges
{
    private static ?int $reach = null;

    /** A change on one cell (coords: x, y, z, plan); null, an entity off the board, changes nothing. */
    public static function cell(?object $coords): void
    {
        if ($coords === null) {
            return;
        }

        self::cells((string) $coords->plan, (int) $coords->z, (int) $coords->x, (int) $coords->x, (int) $coords->y, (int) $coords->y);
    }

    /**
     * A character of this race went from a cell to another (coords: x, y, z,
     * plan; null, from off the board). Its own size is known: cell() would
     * widen the change by the largest scenery, which takes reading all
     * there is of it.
     */
    public static function characterMoved(string $race, ?object $from, object $to): void
    {
        $footprint = (new EntityTypeFootprintService())->declared()[$race] ?? null;
        $reach = $footprint === null ? 0 : max($footprint->width(), $footprint->height()) - 1;
        $around = static fn (object $first, object $last): array => self::seeing(
            (string) $first->plan,
            (int) $first->z,
            min((int) $first->x, (int) $last->x) - $reach,
            max((int) $first->x, (int) $last->x) + $reach,
            min((int) $first->y, (int) $last->y) - $reach,
            max((int) $first->y, (int) $last->y) + $reach
        );
        $from ??= $to;
        $near = $from->plan == $to->plan && $from->z == $to->z && max(abs($from->x - $to->x), abs($from->y - $to->y)) <= 1;
        self::notify($near ? $around($from, $to) : array_values(array_unique([...$around($from, $from), ...$around($to, $to)])));
    }

    /** Changes on cells known by their coords ids, in one query; unknown ids change nothing. */
    public static function cellId(int ...$coordsIds): void
    {
        if ($coordsIds === array()) {
            return;
        }

        $reach = self::reach();
        $marks = implode(',', array_fill(0, count($coordsIds), '?'));
        $res = (new Db())->exe(
            'SELECT DISTINCT b.player_id FROM coords c
               JOIN board_views b ON b.plan = c.plan AND ' . self::levelsSeeing('b.z', 'c.z', 'b.plan') . '
                AND b.x_min <= c.x + ? AND b.x_max >= c.x - ? AND b.y_min <= c.y + ? AND b.y_max >= c.y - ?
              WHERE c.id IN (' . $marks . ')',
            array_merge(array($reach, $reach, $reach, $reach), $coordsIds)
        );

        self::notify(self::ids($res));
    }

    /** A change on what stands on a cell: the boards around that entity's cell. */
    public static function entity(int $playerId): void
    {
        $row = (new Db())->exe('SELECT coords_id FROM players WHERE id = ?', array($playerId))->fetch_object();
        self::cellId((int) ($row->coords_id ?? 0));
    }

    /**
     * Changes over a box of cells. The box is widened by the largest
     * footprint: a change reported at an anchor cell can reach that far.
     */
    public static function cells(string $plan, int $z, int $minX, int $maxX, int $minY, int $maxY): void
    {
        $reach = self::reach();
        self::notify(self::seeing($plan, $z, $minX - $reach, $maxX + $reach, $minY - $reach, $maxY + $reach));
    }

    /** @return list<int> whose board shows a part of the box */
    private static function seeing(string $plan, int $z, int $minX, int $maxX, int $minY, int $maxY): array
    {
        return self::ids((new Db())->exe(
            'SELECT player_id FROM board_views
              WHERE plan = ? AND ' . self::levelsSeeing('z', (string) $z, 'plan') . ' AND x_min <= ? AND x_max >= ? AND y_min <= ? AND y_max >= ?',
            array($plan, $maxX, $minX, $maxY, $minY)
        ));
    }

    /**
     * The boards that show a change on a level: those on it and, when the
     * level below shows through empty cells, those above the surface over it.
     */
    private static function levelsSeeing(string $boardZ, string $changeZ, string $boardPlan): string
    {
        $above = $boardZ . ' > ' . $changeZ . ' AND ' . $boardZ . ' > 0';
        $plans = \App\Module\Modules::onlyOnPlans(\App\Module\Module::LevelLowerView);
        if ($plans === null) {
            return '(' . $boardZ . ' = ' . $changeZ . ' OR (' . $above . '))';
        }
        // On some plans only: their slugs, checked when saved, inline (letters, digits, _ and -)
        $slugs = array_filter($plans, static fn (string $plan): bool => preg_match('/^[\w-]+$/', $plan) === 1);

        return $slugs === []
            ? $boardZ . ' = ' . $changeZ
            : '(' . $boardZ . ' = ' . $changeZ . ' OR (' . $boardPlan . " IN ('" . implode("','", $slugs) . "') AND " . $above . '))';
    }

    /** Every board drawn on this plan: its configuration changed (background, visibility, shade…). */
    public static function plan(string $plan): void
    {
        self::notify(self::ids((new Db())->exe('SELECT player_id FROM board_views WHERE plan = ?', array($plan))));
    }

    /** What this player's own board draws changed: Perception, options, effects, their entity. */
    public static function viewer(int $playerId): void
    {
        self::notify(array($playerId));
    }

    /** Every board at once: catalog changes, the console's purge. */
    public static function world(): void
    {
        (new Db())->exe('UPDATE board_views SET stale = 1');
        foreach (glob(dirname(Player::cachePath(0, '.svg')) . '/*.svg') ?: array() as $file) {
            @unlink($file);
        }
    }

    /**
     * MainView drew this board: record the area it shows, fresh.
     *
     * @param array{plan: string, z: int, x_min: int, x_max: int, y_min: int, y_max: int} $area View::area()
     */
    public static function drawn(int $playerId, array $area): void
    {
        (new Db())->exe(
            'INSERT INTO board_views (player_id, plan, z, x_min, x_max, y_min, y_max, stale)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0)
             ON DUPLICATE KEY UPDATE plan = VALUES(plan), z = VALUES(z),
                x_min = VALUES(x_min), x_max = VALUES(x_max), y_min = VALUES(y_min), y_max = VALUES(y_max), stale = 0',
            array($playerId, $area['plan'], $area['z'], $area['x_min'], $area['x_max'], $area['y_min'], $area['y_max'])
        );
    }

    /** Has something changed in this player's board since it was drawn? (HUD poll) */
    public static function isStale(int $playerId): bool
    {
        $row = (new Db())->exe('SELECT stale FROM board_views WHERE player_id = ?', array($playerId))->fetch_object();

        return (bool) ($row->stale ?? false);
    }

    /** @return list<int> */
    private static function ids(\mysqli_result $res): array
    {
        return array_map('intval', array_column($res->fetch_all(MYSQLI_ASSOC), 'player_id'));
    }

    /** @param list<int> $playerIds */
    private static function notify(array $playerIds): void
    {
        if ($playerIds === array()) {
            return;
        }

        $marks = implode(',', array_fill(0, count($playerIds), '?'));
        (new Db())->exe('UPDATE board_views SET stale = 1 WHERE player_id IN (' . $marks . ')', $playerIds);

        foreach ($playerIds as $id) {
            @unlink(Player::cachePath($id, '.svg'));
        }
    }

    /** How far a change reported at one cell can reach: the largest footprint, minus that cell. */
    private static function reach(): int
    {
        if (self::$reach === null) {
            self::$reach = 0;
            foreach ((new EntityTypeFootprintService())->catalogue() as $footprint) {
                self::$reach = max(self::$reach, $footprint->width() - 1, $footprint->height() - 1);
            }
        }

        return self::$reach;
    }
}
