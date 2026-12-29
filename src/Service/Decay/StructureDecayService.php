<?php

namespace App\Service\Decay;

use App\Entity\Race;
use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use App\Service\TurnScheduleService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Decay of player-built constructions.
 *
 * # Membership is the rule
 *
 * A row in `entity_decay` IS the criterion. It is written when a player
 * builds ({@see enrol()}), and what Tiled or the admin placed has none, so
 * the pass never even reads it. `players.owner_id` could not serve: it is
 * set on the admin's placement path too, and means "somebody owns this",
 * not "a player built this".
 *
 * # One clock, carrying the grace
 *
 * `decay_from` means "decay is owed from this instant". Using a building
 * pushes it to now + grace ({@see touch()}); the pass advances it by the
 * time it billed, so nothing is lost or billed twice. Keeping a separate
 * last-used stamp instead would let the catch-up bill the turns during
 * which the building was in use.
 *
 * # Two rules
 *
 * Constructions age in phases ({@see DecayCurve}), at a pace their type can
 * stretch (races.decay_lifespan, in percent; 0 = never). Roads lose a flat
 * figure each turn, in one set-based statement.
 *
 * # Every decay is really applied
 *
 * An abandoned wall must READ as abandoned to anyone who looks — the map,
 * the sheet, a fight. So nothing is computed at read time; the deficit in
 * `players_bonus` is always current, and a late pass catches up exactly.
 */
final class StructureDecayService
{
    /** Below this share of its life, a construction is flagged to its faction. */
    public const ALERT_BELOW_PCT = 75;

    /**
     * A turn lasts what the TYPE says — `turnDurationSeconds` written in SQL,
     * so decay counts at the same pace as the rest of the game.
     *
     * The shape of that formula is the one thing living in two languages; the
     * numbers are bound from TurnScheduleService, so only the shape could
     * drift, and that would take the turn economy ceasing to be linear.
     */
    private const TURN = '(:base - (r.spd - :baseline) * :perPoint)';

    /** Whole turns this construction owes. */
    private const OWED = 'FLOOR((:now - d.decay_from) / ' . self::TURN . ')';

    /** The family, not structure_nature: production files its roads under 'edifice'. */
    private const ROUTE = "r.type_kind = '" . Race::FAMILY_ROUTE . "'";

    /** What is enrolled (so player-built), standing, not a building site, and of a type that ages. */
    private const AGING_FROM = "FROM players e
                JOIN races r        ON CONVERT(r.name USING utf8mb4) = CONVERT(e.race USING utf8mb4)
                JOIN entity_decay d ON d.player_id = e.id
                LEFT JOIN players_bonus b ON b.player_id = e.id AND b.name = 'pv'
               WHERE NOT EXISTS (SELECT 1 FROM construction_sites cs WHERE cs.player_id = e.id)
                 AND r.decay_lifespan > 0
                 AND r.pv + COALESCE(b.n, 0) > 0";

    /** The roads that owe a turn. */
    private const DUE_ROADS = self::AGING_FROM . ' AND ' . self::ROUTE . ' AND d.decay_from <= :now - ' . self::TURN;

    /** Rows per write statement. */
    private const WRITE_CHUNK = 500;

    private Connection $conn;

    private DecayDefaultsService $defaults;

    public function __construct(?DecayDefaultsService $defaults = null)
    {
        $this->conn = EntityManagerFactory::getEntityManager()->getConnection();
        $this->defaults = $defaults ?? new DecayDefaultsService();
    }

    /**
     * This construction is a player's: it decays from now + its grace.
     *
     * Called at PLACEMENT, the one moment provenance is known — a finished
     * site cannot tell how it was raised. A site therefore carries its row
     * while still being built, and {@see run()} leaves it alone until
     * the last stone.
     */
    public function enrol(int $entityId, ?int $now = null): void
    {
        $now ??= time();

        $this->conn->executeStatement(
            'INSERT INTO entity_decay (player_id, decay_from) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE decay_from = VALUES(decay_from)',
            [$entityId, $now + $this->graceSecondsOf($entityId)]
        );
    }

    /**
     * Someone used it: the horizon moves, nothing is healed.
     *
     * A construction used once per grace period is never due. The horizon
     * only moves forward: using a wall early in its perfect period must not
     * cut that period short. Silently does nothing for anything not
     * enrolled — walking through a Tiled arch must not enrol it.
     */
    public function touch(int $entityId, ?int $now = null): void
    {
        $now ??= time();

        $this->conn->executeStatement(
            'UPDATE entity_decay SET decay_from = GREATEST(decay_from, ?) WHERE player_id = ?',
            [$now + $this->graceSecondsOf($entityId), $entityId]
        );
    }

    /**
     * A road is walked back into shape: the horizon moves AND the wear is
     * mended.
     *
     * Roads alone heal, because decay is their only source of damage — so
     * mending in full needs no accounting of what took what. The day
     * something can deliberately damage a road, this has to be revisited: a
     * step must not undo sabotage.
     */
    public function touchAndHeal(int $entityId, ?int $now = null): void
    {
        $this->touch($entityId, $now);

        $this->conn->executeStatement(
            "DELETE FROM players_bonus WHERE player_id = ? AND name = 'pv'",
            [$entityId]
        );
    }

    /**
     * Apply everything owed to every enrolled construction and road, then
     * destroy what this pass — and only this pass — brought to zero. A
     * building already at zero from a siege is left « en ruine ».
     *
     * @return array{decayed: int, collapsed: list<int>}
     */
    public function run(?int $now = null): array
    {
        $now ??= time();

        $this->holdAgelessTypes($now);

        $roads = $this->applyRoads($now);
        $constructions = $this->applyConstructions($now);

        $building = new BuildingService();
        $collapsed = [];

        foreach ([...$roads['doomed'], ...$constructions['doomed']] as $id) {
            /* remove() cascades the entity_decay row away with the entity. */
            if ($building->remove($id)) {
                $collapsed[] = $id;
            }
        }

        return ['decayed' => $roads['decayed'] + $constructions['decayed'], 'collapsed' => $collapsed];
    }

    /** A type that never ages owes nothing: lifting the exemption later must not bill the past. */
    private function holdAgelessTypes(int $now): void
    {
        $this->conn->executeStatement(
            'UPDATE entity_decay d
               JOIN players e ON e.id = d.player_id
               JOIN races r   ON CONVERT(r.name USING utf8mb4) = CONVERT(e.race USING utf8mb4)
                SET d.decay_from = :now
              WHERE r.decay_lifespan = 0 AND d.decay_from < :now',
            ['now' => $now]
        );
    }

    /**
     * Age every construction past its horizon along the curve.
     *
     * The clock advances by the time the lost PV cost, so a type with few
     * PV keeps its progress towards the next one from pass to pass. Both
     * writes are relative: a blow or a repair landing meanwhile is kept.
     *
     * @return array{decayed: int, doomed: list<int>}
     */
    private function applyConstructions(int $now): array
    {
        $due = $this->conn->fetchAllAssociative(
            'SELECT e.id, r.pv AS max_life, r.pv + COALESCE(b.n, 0) AS life,
                    :now - d.decay_from AS elapsed, r.spd, r.decay_lifespan '
            . self::AGING_FROM . ' AND NOT ' . self::ROUTE . ' AND d.decay_from < :now',
            ['now' => $now]
        );

        $curve = $this->defaults->curve();
        $losses = [];
        $spent = [];
        $worn = [];
        $doomed = [];

        foreach ($due as $row) {
            $id = (int) $row['id'];
            $life = (int) $row['life'];
            $maxLife = (int) $row['max_life'];
            $after = $curve->wear($life, $maxLife, (int) $row['elapsed'], self::agingTurnSeconds($row));
            if ($after['life'] === $life) {
                continue;
            }

            $losses[$id] = $after['life'] - $life;
            $spent[$id] = $after['spent'];
            if ($after['life'] === 0) {
                $doomed[] = $id;
            } elseif ($after['life'] <= $maxLife / 2) {
                $worn[] = $id;
            }
        }

        $this->conn->transactional(function () use ($losses, $spent): void {
            $this->addToEach("INSERT INTO players_bonus (player_id, n, name) VALUES %s
                              ON DUPLICATE KEY UPDATE n = n + VALUES(n)", "(?, ?, 'pv')", $losses);
            $this->addToEach('INSERT INTO entity_decay (player_id, decay_from) VALUES %s
                              ON DUPLICATE KEY UPDATE decay_from = decay_from + VALUES(decay_from)', '(?, ?)', $spent);
        });

        // Below half its life a construction shows its damaged image.
        $building = new BuildingService();
        foreach ($worn as $id) {
            $building->refreshWoundSprite($id);
        }

        return ['decayed' => count($losses), 'doomed' => $doomed];
    }

    /**
     * Write one amount per entity, many rows a statement.
     *
     * @param array<int, int> $amounts entity id => amount
     */
    private function addToEach(string $sql, string $rowMarks, array $amounts): void
    {
        foreach (array_chunk($amounts, self::WRITE_CHUNK, true) as $chunk) {
            $values = [];
            foreach ($chunk as $id => $amount) {
                array_push($values, $id, $amount);
            }
            $this->conn->executeStatement(
                sprintf($sql, implode(', ', array_fill(0, count($chunk), $rowMarks))),
                $values
            );
        }
    }

    /**
     * Roads: a flat loss per whole turn owed, two set-based writes whatever
     * their number. INSERT rather than UPDATE because an intact road has no
     * deficit row to update. Running it twice in a turn changes nothing.
     *
     * @return array{decayed: int, doomed: list<int>}
     */
    private function applyRoads(int $now): array
    {
        return $this->conn->transactional(function (Connection $conn) use ($now): array {
            // Read before the writes: afterwards the doomed look like any other ruin.
            $isDoomedById = $conn->fetchAllKeyValue(
                'SELECT e.id, r.pv + COALESCE(b.n, 0) - :rate * ' . self::OWED . ' <= 0 ' . self::DUE_ROADS,
                $this->bindings($now)
            );
            if ($isDoomedById === []) {
                return ['decayed' => 0, 'doomed' => []];
            }

            $conn->executeStatement(
                "INSERT INTO players_bonus (player_id, name, n)
                 SELECT e.id, 'pv', GREATEST(-r.pv, COALESCE(b.n, 0) - :rate * " . self::OWED . ')
                 ' . self::DUE_ROADS . '
                 ON DUPLICATE KEY UPDATE n = VALUES(n)',
                $this->bindings($now)
            );

            /* The clock moves by WHOLE turns, never to now: the turn grid
               must not drift. */
            $conn->executeStatement(
                'UPDATE entity_decay d
                   JOIN players e ON e.id = d.player_id
                   JOIN races r   ON CONVERT(r.name USING utf8mb4) = CONVERT(e.race USING utf8mb4)
                    SET d.decay_from = d.decay_from + ' . self::TURN . ' * ' . self::OWED . '
                  WHERE d.player_id IN (:due)',
                ['due' => array_keys($isDoomedById)] + $this->bindings($now),
                ['due' => ArrayParameterType::INTEGER]
            );

            return ['decayed' => count($isDoomedById), 'doomed' => array_keys(array_filter($isDoomedById))];
        });
    }

    /**
     * Every value the road statements can ask for, by NAME: the fragments
     * above are reused in different orders, and an unused name costs nothing.
     *
     * @return array<string, int>
     */
    private function bindings(int $now): array
    {
        return [
            'now' => $now,
            'rate' => $this->defaults->rate(),
            'base' => TurnScheduleService::BASE_TURN_SECONDS,
            'baseline' => TurnScheduleService::SPD_BASELINE,
            'perPoint' => TurnScheduleService::SECONDS_PER_SPD_POINT,
        ];
    }

    /**
     * A turn of this type as its material feels it: twice as long at 200 %.
     *
     * @param array<string, mixed> $type spd and decay_lifespan
     */
    private static function agingTurnSeconds(array $type): float
    {
        return TurnScheduleService::turnDurationSeconds((int) $type['spd']) * (int) $type['decay_lifespan'] / 100;
    }

    /**
     * How long it holds from now, in seconds: the perfect period for a
     * construction at full life, the short grace for a worn one or a road.
     */
    private function graceSecondsOf(int $entityId): int
    {
        $row = $this->conn->fetchAssociative(
            "SELECT r.spd, r.decay_lifespan, NOT " . self::ROUTE . " AND COALESCE(b.n, 0) >= 0 AS pristine
               FROM players e
               JOIN races r ON CONVERT(r.name USING utf8mb4) = CONVERT(e.race USING utf8mb4)
               LEFT JOIN players_bonus b ON b.player_id = e.id AND b.name = 'pv'
              WHERE e.id = ?",
            [$entityId]
        );

        if ($row !== false && $row['pristine']) {
            return (int) round($this->defaults->perfectTurns() * self::agingTurnSeconds($row));
        }

        $spd = $row !== false ? (int) $row['spd'] : TurnScheduleService::SPD_BASELINE;

        return $this->defaults->graceTurns() * TurnScheduleService::turnDurationSeconds($spd);
    }
}
