<?php
namespace App\Service;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * @phpstan-type RankedCult array{id:int, name:string, total_affinity:int, followers:int,
 *     top_id:int, top_name:string, controlled_plans:int}
 */
final class PantheonService
{
    /**
     * The ranking and monthly rewards use the same eligible cults.
     *
     * @param list<string> $plans
     * @return list<RankedCult>
     */
    public static function faithRanking(array $plans): array
    {
        $altars = new AltarControlService();
        $gods = array_keys($altars->altarCountsByGod($plans));
        if ($gods === []) {
            return [];
        }

        $planMarks = implode(', ', array_fill(0, count($plans), '?'));
        $godMarks = implode(', ', array_fill(0, count($gods), '?'));
        $rows = CultService::db()->fetchAllAssociative(
            "SELECT g.id, g.name, f.total_affinity, f.followers, f.top_id, f.top_name
               FROM (
                   SELECT pg.god_id, p.id AS top_id, p.name AS top_name,
                          SUM(pg.affinity) OVER (PARTITION BY pg.god_id) AS total_affinity,
                          COUNT(*) OVER (PARTITION BY pg.god_id) AS followers,
                          ROW_NUMBER() OVER (
                              PARTITION BY pg.god_id ORDER BY pg.affinity DESC, p.name, p.id
                          ) AS position_in_cult
                     FROM player_gods pg
                     JOIN players p ON p.id = pg.player_id
                     JOIN accounts acc ON acc.player_id = p.id
                     JOIN coords c ON c.id = p.coords_id
                    WHERE p.id > 0 AND pg.affinity > 0 AND acc.last_login_time >= ?
                      AND c.plan IN ($planMarks) AND pg.god_id IN ($godMarks)
               ) f
               JOIN cults k ON k.god_id = f.god_id
               JOIN players g ON g.id = k.god_id
              WHERE f.position_in_cult = 1
              ORDER BY f.total_affinity DESC, g.name, g.id",
            [time() - INACTIVE_TIME, ...$plans, ...$gods]
        );

        $controlled = $altars->controlledPlanCountsByGod($plans);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'total_affinity' => (int) $row['total_affinity'],
            'followers' => (int) $row['followers'],
            'top_id' => (int) $row['top_id'],
            'top_name' => (string) $row['top_name'],
            'controlled_plans' => $controlled[(int) $row['id']] ?? 0,
        ], $rows);
    }

    /**
     * A tie in territory cannot be broken by affinity or display order.
     *
     * @param list<RankedCult> $ranking
     * @return list<RankedCult>
     */
    public static function territorialLeaders(array $ranking): array
    {
        $maxPlans = $ranking ? max(array_column($ranking, 'controlled_plans')) : 0;
        if ($maxPlans === 0) {
            return [];
        }

        return array_values(array_filter($ranking, static fn (array $row): bool =>
            $row['controlled_plans'] === $maxPlans
        ));
    }

    /**
     * @phpstan-impure
     * @return array<int,array<string,mixed>>
     */
    public static function cards(int $player): array
    {
        return CultService::db()->fetchAllAssociativeIndexed('SELECT g.god_id,p.name,p.portrait,g.affinity,
            (f.player_id IS NOT NULL) AS favorite FROM player_gods g JOIN players p ON p.id=g.god_id
            LEFT JOIN pantheon_favorites f ON f.player_id=g.player_id AND f.god_id=g.god_id
            WHERE g.player_id=? ORDER BY g.discovered_at,g.god_id',[$player]);
    }

    public static function preferred(int $player): int
    {
        return (int)CultService::db()->fetchOne('SELECT god_id FROM pantheon_favorites WHERE player_id=?',[$player]);
    }

    public static function favorite(int $player,int $god): void
    {
        CultService::db()->transactional(static function(Connection $db) use ($player,$god) {
            ChoirAccessService::lock();
            if (!isset(self::cards($player)[$god]) || (CultService::isGod($player) && $player!==$god)) {
                throw new InvalidArgumentException('Favori indisponible.');
            }
            $db->executeStatement('INSERT INTO pantheon_favorites VALUES (?,?) ON DUPLICATE KEY UPDATE god_id=VALUES(god_id)',[$player,$god]);
        });
    }

    public static function resolve(int $player,mixed $choice,bool $altar=false): int
    {
        return self::resolveFromCards(self::cards($player), self::preferred($player), $choice, $altar);
    }

    /** @param array<int,array<string,mixed>> $cards */
    public static function resolveFromCards(array $cards, int $favorite, mixed $choice, bool $altar): int
    {
        $god=$choice===null ? $favorite : (int)filter_var($choice,FILTER_VALIDATE_INT);
        if ($altar) {
            if (!$favorite || !isset($cards[$favorite])) {
                throw new InvalidArgumentException('Choisissez votre divinité favorite dans le Panthéon.');
            }
            if ($god !== $favorite) {
                throw new InvalidArgumentException('Vous ne pouvez consacrer un Altar qu’à votre divinité favorite.');
            }
            if ($cards[$favorite]['affinity'] < max(0, PantheonSettingsService::all()['altar'])) {
                throw new InvalidArgumentException('Votre affinité avec votre divinité favorite est insuffisante.');
            }
            return $favorite;
        }
        if (!isset($cards[$god])) {
            throw new InvalidArgumentException('Choisissez un Dieu connu dans le Panthéon.');
        }
        return $god;
    }

    public static function discovery(int $player,int $temple): int
    {
        $god=(int)(CultService::getCultByTemenos($temple)['god_id']??0);
        return self::checkDiscovery($god, CultService::isGod($player), self::cards($player));
    }

    /** @param array<int,array<string,mixed>> $cards */
    public static function checkDiscovery(int $god, bool $divine, array $cards): int
    {
        if (!$god || $divine || isset($cards[$god])) {
            throw new InvalidArgumentException('Temenos indisponible ou Dieu déjà découvert.');
        }
        return $god;
    }

    /** @return array{score:int,message:string} */
    public static function previewDiscovery(int $player, int $god, ?int $simulatedBalance = null): array
    {
        $v = PantheonSettingsService::all();
        $pending = $simulatedBalance ?? (int) CultService::db()->fetchOne(
            'SELECT penalty FROM pending_god_penalties WHERE player_id=? AND god_id=?', [$player, $god]
        );
        $pending = self::bound($pending, $v);
        $score = self::bound($v['discovery'] + $pending, $v);
        $message = "Découverte +{$v['discovery']}".($pending ? sprintf(' · affinité en attente %+d', $pending) : '')." · affinité $score";
        return ['score'=>$score, 'message'=>$message];
    }

    public static function discover(int $player,int $temple): string
    {
        $db=CultService::db();
        $god=self::discovery($player,$temple);
        $key=['player_id'=>$player,'god_id'=>$god];
        ['score'=>$score, 'message'=>$message] = self::previewDiscovery($player, $god);
        $db->insert('player_gods',$key+['affinity'=>$score,'max_affinity'=>$score]);
        $db->delete('pending_god_penalties',$key);
        $db->executeStatement('INSERT IGNORE INTO pantheon_favorites VALUES (?,?)',[$player,$god]);
        self::refresh($player);
        return self::withRevelations($player, $god, $message);
    }

    public static function vary(int $player, int $god, string $event, bool $includeSummary = true): string
    {
        $v=PantheonSettingsService::all();
        $cards=self::cards($player);
        if (CultService::isGod($player)) {
            return $includeSummary ? 'Affinité divine fixe à +1 000.' : '';
        }
        if (in_array($event, ['destruction', 'chant_received'], true) && !isset($cards[$god])) {
            self::addPending($player, $god, $v[$event], $v);
            return '';
        }
        if (!isset($cards[$god])) {
            throw new InvalidArgumentException('Divinité inconnue.');
        }
        $others = match ($event) {
            'prayer' => 'others',
            'chant_gain' => 'chant_others',
            default => null,
        };
        $summary=[];
        foreach ($cards as $id=>$row) {
            $rule = $id === $god ? $event : $others;
            if ($rule === null) {
                continue;
            }
            $score=self::bound($row['affinity']+$v[$rule],$v);
            self::storeAffinity($player, $id, $score);
            if ($includeSummary) {
                $summary[] = sprintf('%s %+d', $row['name'], $score - $row['affinity']);
            }
        }
        self::refresh($player);
        return self::withRevelations($player, $god, implode(' · ', $summary));
    }

    /** Called under the cult lock. Return the actual change after applying the limits.
     * @return array{delta:int,pending:bool,notice:string}
     */
    public static function adjustAffinity(int $player, int $god, int $amount): array
    {
        $db = CultService::db();
        $v = PantheonSettingsService::all();
        $current = $db->fetchOne('SELECT affinity FROM player_gods WHERE player_id=? AND god_id=? FOR UPDATE', [$player, $god]);
        $pending = $current === false;
        if ($pending) {
            $current = $db->fetchOne('SELECT penalty FROM pending_god_penalties WHERE player_id=? AND god_id=? FOR UPDATE', [$player, $god]);
        }
        $score = self::bound((int) $current + $amount, $v);
        $delta = $score - (int) $current;
        if (!$delta) {
            throw new InvalidArgumentException('La limite d’affinité est déjà atteinte. Aucun événement publié.');
        }
        $notice = '';
        if ($pending) {
            self::addPending($player, $god, $delta, $v);
        } else {
            self::storeAffinity($player, $god, $score);
            self::refresh($player);
            $notice = self::withRevelations($player, $god, '');
        }
        return ['delta'=>$delta, 'pending'=>$pending, 'notice'=>$notice];
    }

    /** @param array<string,int> $v */
    private static function addPending(int $player, int $god, int $delta, array $v): void
    {
        if ($delta !== 0) {
            CultService::db()->executeStatement('INSERT INTO pending_god_penalties (player_id,god_id,penalty) VALUES (?,?,?)
                ON DUPLICATE KEY UPDATE penalty=GREATEST(?,LEAST(?,penalty+?))',
                [$player, $god, self::bound($delta, $v), $v['floor'], $v['cap'], $delta]);
        }
    }

    private static function storeAffinity(int $player, int $god, int $score): void
    {
        CultService::db()->executeStatement(
            'UPDATE player_gods SET max_affinity=GREATEST(max_affinity, ?), affinity=?
              WHERE player_id=? AND god_id=?',
            [$score, $score, $player, $god]
        );
    }

    private static function withRevelations(int $player, int $god, string $message): string
    {
        $count = RevelationService::unlock($god, $player);
        if (!$count) {
            return $message;
        }
        $notice = $count === 1 ? 'Une nouvelle révélation vous attend' : "$count nouvelles révélations vous attendent";
        return ($message === '' ? '' : $message.' · ').$notice.' dans le Panthéon.';
    }

    public static function destroyAltar(int $player,int $target): void
    {
        CultService::db()->transactional(static function(Connection $db) use ($player,$target) {
            ChoirAccessService::lock();
            $god=(int)$db->fetchOne("SELECT p.godId FROM players p JOIN buildings b ON b.player_id=p.id
                WHERE p.id=? AND p.race='altar' FOR UPDATE",[$target]);
            if ((new BuildingService())->vanish($target) && $god && CultService::isGod($god)) {
                self::vary($player,$god,'destruction');
            }
        });
    }

    /** @param array<string,int> $v */
    public static function bound(int $n,array $v): int
    {
        return max($v['floor'],min($v['cap'],$n));
    }

    private static function refresh(int $player): void
    {
        ChoirAccessService::sync($player);
        @unlink(\App\View\Classement\FoiView::CACHE);
    }
}
