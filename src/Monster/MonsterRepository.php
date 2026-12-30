<?php

namespace App\Monster;

use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeCellService;
use App\Service\Map\BoardChanges;
use App\Service\PlayerService;
use App\Service\TurnScheduleService;
use App\Service\TurnService;
use Doctrine\DBAL\Connection;

/** Reads and writes the `monsters` rows, and the players a monster may see. */
final class MonsterRepository
{
    private const SELECT = 'SELECT m.*, p.race, mt.*, t.chase_range, t.territory_radius, t.pack_size, t.starts_asleep, t.fears_fire, t.keeps_to_lair, t.attack_action, t.attack_range, t.strike_backs, t.attack_text, t.sign_text, c.x, c.y, c.z, c.plan
        FROM monsters m
        JOIN players p ON p.id = m.player_id
        JOIN races r ON r.name = p.race
        JOIN monster_types t ON t.race_id = r.id
        JOIN monster_tempers mt ON mt.code = t.temper
        JOIN coords c ON c.id = p.coords_id';

    /** Seconds */
    private const LOCK_WAIT = 5;

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    public function find(int $id): ?Monster
    {
        $row = $this->db->fetchAssociative(self::SELECT . ' WHERE m.player_id = ? AND m.state <> ?', [$id, State::Dead->value]);

        return $row === false ? null : Monster::fromRow($row);
    }

    /**
     * One at a time on a level: two players acting at the same instant would
     * otherwise both spend the same movements and actions of a monster.
     *
     * @template T
     * @param callable(): T $do reads the monsters again: they may have changed while waiting
     * @return T|null null when the wait was too long
     */
    public function alone(string $plan, int $z, callable $do): mixed
    {
        $lock = md5($this->db->getDatabase() . ":monsters:$plan:$z");
        if ((int) $this->db->fetchOne('SELECT GET_LOCK(?, ?)', [$lock, self::LOCK_WAIT]) !== 1) {
            return null;
        }
        try {
            return $do();
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @return array<int, State> what each living monster of a plan is doing, for the marks of the board */
    public static function statesOn(string $plan): array
    {
        if (!Modules::on(Module::Monsters, null, $plan)) {
            return [];
        }

        return array_map(State::from(...), EntityManagerFactory::getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT m.player_id, m.state FROM monsters m JOIN players p ON p.id = m.player_id JOIN coords c ON c.id = p.coords_id
             WHERE m.state <> ? AND c.plan = ?',
            [State::Dead->value, $plan]
        ));
    }

    /** @return list<Monster> the hunting ones of a plan */
    public function huntingOn(string $plan): array
    {
        return array_map(Monster::fromRow(...), $this->db->fetchAllAssociative(
            self::SELECT . ' WHERE c.plan = ? AND m.state = ?',
            [$plan, State::Hunting->value]
        ));
    }

    /** Is one that no fire stops after that player? */
    public function isHuntedDespiteFire(int $playerId): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 FROM monsters m JOIN players p ON p.id = m.player_id JOIN races r ON r.name = p.race
             JOIN monster_types t ON t.race_id = r.id WHERE m.target_id = ? AND m.state = ? AND t.fears_fire = 0 LIMIT 1',
            [$playerId, State::Hunting->value]
        ) !== false;
    }

    /** @return list<Monster> the living ones within $range cells of a cell */
    public function near(string $plan, int $z, int $x, int $y, int $range): array
    {
        return array_map(Monster::fromRow(...), $this->db->fetchAllAssociative(
            self::SELECT . ' WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ? AND m.state <> ?',
            [$plan, $z, $x - $range, $x + $range, $y - $range, $y + $range, State::Dead->value]
        ));
    }

    /**
     * Those whose turn is due and worth playing: busy ones, and idle ones
     * with an active player around. The others wait, and will not catch up.
     *
     * @return list<int>
     */
    public function due(int $time, int $range): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT m.player_id FROM monsters m
             JOIN players p ON p.id = m.player_id
             JOIN coords c ON c.id = p.coords_id
             JOIN turns t ON t.player_id = m.player_id
             WHERE t.next_turn_time <= ? AND m.state <> ?
               AND (m.state IN (?, ?, ?, ?) OR EXISTS (
                   SELECT 1 FROM coords pc JOIN players pp ON pp.coords_id = pc.id JOIN accounts a ON a.player_id = pp.id
                   WHERE pc.plan = c.plan AND pc.z = c.z AND pc.x BETWEEN c.x - ? AND c.x + ? AND pc.y BETWEEN c.y - ? AND c.y + ?
                     AND pp.player_type = \'real\' AND a.last_login_time > ?))
             ORDER BY t.next_turn_time',
            [$time, State::Dead->value, State::Hunting->value, State::Fleeing->value, State::Returning->value, State::Watching->value,
                $range, $range, $range, $range, $time - INACTIVE_TIME]
        ));
    }

    /**
     * The players a monster may hunt around a cell: active, and neither
     * hidden nor out of the game world.
     *
     * @return array<int, array{x: int, y: int}> by player id, the closest first
     */
    public function preyAround(string $plan, int $z, int $x, int $y, int $range): array
    {
        $prey = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT p.id, c.x, c.y, a.last_login_time FROM coords c
             JOIN players p ON p.coords_id = c.id
             JOIN accounts a ON a.player_id = p.id
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ? AND p.player_type = 'real'
               AND NOT EXISTS (SELECT 1 FROM players_options o WHERE o.player_id = p.id AND o.name IN ('incognitoMode', 'invisibleMode'))
             ORDER BY GREATEST(ABS(c.x - ?), ABS(c.y - ?)), p.id",
            [$plan, $z, $x - $range, $x + $range, $y - $range, $y + $range, $x, $y]
        ) as $row) {
            if (!PlayerService::isInactiveSince((int) $row['last_login_time'])) {
                $prey[(int) $row['id']] = ['x' => (int) $row['x'], 'y' => (int) $row['y']];
            }
        }

        return $prey;
    }

    public function save(Monster $monster): void
    {
        $this->db->update('monsters', [
            'state' => $monster->state->value,
            'target_id' => $monster->targetId,
            'last_x' => $monster->lastX,
            'last_y' => $monster->lastY,
            'spotted_at' => $monster->spottedAt,
            'provoked' => (int) $monster->provoked,
            'misjudgement' => $monster->misjudgement,
            'switched_at' => $monster->switchedAt,
        ], ['player_id' => $monster->id]);
        if ($monster->state !== $monster->savedState) {
            // Its mark on the boards changes with it
            BoardChanges::cell($monster->coords());
            $monster->savedState = $monster->state;
        }
    }

    /**
     * Has the player already read that line since then?
     *
     * @param ?int $monsterId null: about any monster
     * @param string $line may end with %, for any ending
     */
    public function hasRead(int $playerId, ?int $monsterId, string $line, int $since): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 FROM players_logs WHERE player_id = ? AND (? IS NULL OR target_id = ?) AND type = ? AND time >= ? AND text LIKE ? LIMIT 1',
            [$playerId, $monsterId, $monsterId, MonsterVoice::LOG_TYPE, $since, $line]
        );
    }

    /** Has it struck its target since its turn began, other than in answer to a blow? */
    public function hasStruckThisTurn(Monster $monster): bool
    {
        return $this->strikes($monster, false, $this->turnBegan($monster->id)) > 0;
    }

    /** How many blows of its target it has answered since that player's turn began */
    public function strikeBacksUsed(Monster $monster): int
    {
        return $this->strikes($monster, true, $this->turnBegan((int) $monster->targetId));
    }

    private function strikes(Monster $monster, bool $areAnswers, int $since): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM monster_attacks WHERE player_id = ? AND monster_id = ? AND is_answer = ? AND attacked_at >= ?',
            [$monster->targetId, $monster->id, (int) $areAnswers, $since]
        );
    }

    public function turnBegan(int $characterId): int
    {
        $self = PlayerFactory::legacy($characterId);
        $self->get_caracs();

        return (int) (new TurnService($this->db))->nextTurnTime($characterId) - TurnScheduleService::turnDurationSeconds((int) $self->caracs->spd);
    }

    /** Cells between a cell and the monster's territory; 0 inside, null when farther than $within. */
    public function distanceToTerritory(Monster $monster, int $x, int $y, int $within): ?int
    {
        if ($monster->biomeId !== null) {
            return (new BiomeCellService($this->db))->distanceTo($monster->biomeId, $x, $y, $within);
        }
        $distance = max(0, Terrain::gap($x, $y, $monster->homeX, $monster->homeY) - $monster->territoryRadius);

        return $distance <= $within ? $distance : null;
    }

    public function noticeChances(): NoticeChances
    {
        $chances = [];
        foreach ($this->db->fetchAllAssociative('SELECT * FROM monster_notice_chances ORDER BY distance') as $row) {
            $chances[(int) $row['distance']] = [(int) $row['awake'], (int) $row['asleep']];
        }

        return new NoticeChances($chances);
    }

    public function recordAttack(int $playerId, int $monsterId, int $time, bool $isAnswer = false): void
    {
        $this->db->insert('monster_attacks', ['player_id' => $playerId, 'monster_id' => $monsterId, 'attacked_at' => $time, 'is_answer' => (int) $isAnswer]);
    }

    /** @return array{attacks: int, attackers: list<int>} what the player took from monsters since that time */
    public function attacksOn(int $playerId, int $since): array
    {
        $rows = $this->db->fetchAllKeyValue(
            'SELECT monster_id, COUNT(*) FROM monster_attacks WHERE player_id = ? AND attacked_at > ? GROUP BY monster_id',
            [$playerId, $since]
        );

        return ['attacks' => (int) array_sum($rows), 'attackers' => array_map('intval', array_keys($rows))];
    }

    public function forgetAttacksBefore(int $time): void
    {
        $this->db->executeStatement('DELETE FROM monster_attacks WHERE attacked_at < ?', [$time]);
    }
}
