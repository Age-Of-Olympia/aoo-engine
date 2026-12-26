<?php

namespace App\Service;

use App\Action\Condition\ConditionObject;
use App\Action\Condition\ConditionRegistry;
use App\Factory\EntityManagerFactory;
use App\Service\Action\ActionTypePreconditionResolver;
use Classes\Player;
use Doctrine\DBAL\Connection;

/** Shared rules for deciding which plans are controlled by consecrated altars. */
final class AltarControlService
{
    private Connection $connection;

    public function __construct()
    {
        $this->connection = EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * @param list<string>|null $plans
     * @return list<string>
     */
    public function contestedPlans(?array $plans = null): array
    {
        $filter = '';
        $parameters = [];
        if ($plans !== null) {
            if ($plans === []) {
                return [];
            }
            $filter = ' AND ec.plan IN (' . implode(', ', array_fill(0, count($plans), '?')) . ')';
            $parameters = $plans;
        }

        return array_map('strval', $this->connection->fetchFirstColumn(
            "SELECT ec.plan
               FROM players a
               JOIN entity_cells ec ON ec.player_id = a.id
              WHERE a.race = 'altar' AND a.godId != 0{$filter}
              GROUP BY ec.plan
             HAVING COUNT(DISTINCT a.godId) > 1",
            $parameters
        ));
    }

    /**
     * Plans of the current game season (plus the every-season ones): the only
     * ones whose altars count for rankings and rewards.
     *
     * @return list<string>
     */
    public function seasonPlans(?int $season = null): array
    {
        return array_map('strval', array_keys((new PlanService())->forSeason($season)));
    }

    /**
     * Divine control shown for the actor's current plan, by the rule of the
     * ranking: the consecrated altars standing there decide. Without any, the
     * Plan conditions that block `consacrer` tell whether one could.
     *
     * @return array{status: 'uncontrollable'|'uncontrolled'|'contested'|'controlled', godName: ?string}
     */
    public function planControlStatus(string $plan, Player $actor): array
    {
        $planConfig = (new PlanService())->read($plan);
        if ($planConfig === false) {
            return ['status' => 'uncontrollable', 'godName' => null];
        }

        $gods = $this->connection->fetchAllAssociative(
            "SELECT DISTINCT a.godId, g.name
               FROM players a
               JOIN entity_cells ec ON ec.player_id = a.id
               LEFT JOIN players g ON g.id = a.godId AND EXISTS (SELECT 1 FROM cults k WHERE k.god_id=g.id)
              WHERE a.race = 'altar' AND a.godId != 0 AND ec.plan = ?
              ORDER BY a.godId",
            [$plan]
        );

        if ($gods === []) {
            return [
                'status' => $this->consecrationIsBlockedByPlan($actor) ? 'uncontrollable' : 'uncontrolled',
                'godName' => null,
            ];
        }
        if (count($gods) > 1) {
            return ['status' => 'contested', 'godName' => null];
        }

        return [
            'status' => 'controlled',
            'godName' => $gods[0]['name'] === null ? null : (string) $gods[0]['name'],
        ];
    }

    /** Called inside the action transaction, after the cult and target locks. */
    public function consecrate(int $player, int $altar, int $god): string
    {
        $db = $this->connection;
        if (!$db->isTransactionActive()) {
            throw new \LogicException('La consécration exige une transaction.');
        }
        PantheonService::resolve($player, $god, true);
        $plan = $db->fetchOne('SELECT p.slug FROM plans p JOIN entity_cells ec ON ec.plan=p.slug
            WHERE ec.player_id=? LIMIT 1 FOR UPDATE', [$altar]);
        if ($plan === false) {
            throw new \InvalidArgumentException('Cet autel est hors du monde.');
        }
        $before = $this->planGods($plan, true);
        $changed = $db->executeStatement(
            "UPDATE players SET godId=? WHERE id=? AND player_type='building' AND race='altar' AND godId=0",
            [$god, $altar]
        );
        if (!$changed) {
            throw new \InvalidArgumentException('Cet autel est indisponible.');
        }
        $after = $this->planGods($plan, true);
        if (self::earnsAffinity($before, $after, $god)) {
            return PantheonService::vary($player, $god, 'consecration');
        }
        $reason = count($before) > 1 ? 'Le plan était déjà contesté' : 'Votre divinité contrôlait déjà ce plan';
        return "Altar consacré. $reason, votre affinité reste inchangée.";
    }

    /** @return list<int> */
    public function planGods(string $plan, bool $lock = false): array
    {
        // Current reads even if the transaction already has a repeatable-read snapshot.
        return array_map('intval', $this->connection->fetchFirstColumn(
            "SELECT DISTINCT a.godId FROM entity_cells ec JOIN players a ON a.id=ec.player_id
             WHERE ec.plan=? AND a.race='altar' AND a.godId<>0" . ($lock ? ' FOR UPDATE' : ''), [$plan]
        ));
    }

    /** @param list<int> $before
     *  @param list<int> $after */
    public static function earnsAffinity(array $before, array $after, int $god): bool
    {
        return count($before) < 2 && !in_array($god, $before, true)
            && in_array($god, $after, true) && count($after) === count($before) + 1;
    }

    /** The localized status used above both the minimap and the map panel. */
    public function planControlMessage(string $plan, Player $actor): string
    {
        $control = $this->planControlStatus($plan, $actor);

        return match ($control['status']) {
            'uncontrollable' => 'Ce plan ne peut pas être contrôlé par une divinité',
            'contested' => 'Les divinités sont contestées sur ce plan',
            'controlled' => ($control['godName'] ?? 'Une divinité') . ' contrôle ce plan',
            default => 'Aucune divinité ne contrôle ce plan',
        };
    }

    private function consecrationIsBlockedByPlan(Player $actor): bool
    {
        $action = (new ActionService())->getActionByName('consacrer');
        if ($action === null) {
            return true;
        }

        $conditions = array_merge(
            (new ActionTypePreconditionResolver())->resolve($action),
            $action->getConditions()->toArray()
        );
        $planCondition = (new ConditionRegistry())->getCondition('Plan');
        if ($planCondition === null) {
            return false;
        }
        $conditionObject = new ConditionObject();

        foreach ($conditions as $condition) {
            if ($condition->getConditionType() !== 'Plan') {
                continue;
            }

            $result = $planCondition->check($actor, null, $condition, $conditionObject);
            if (!$result->isSuccess() && ($condition->isBlocking() || $result->isBlocking())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Consecrated altars per god on the given plans (season plans by default).
     * A naked altar (godId 0) is neutral and never counted.
     *
     * @param list<string>|null $plans
     * @return array<int, int> godId => altar count
     */
    public function altarCountsByGod(?array $plans = null): array
    {
        $plans ??= $this->seasonPlans();
        if ($plans === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($plans), '?'));
        $counts = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT a.godId, COUNT(DISTINCT a.id) AS total
               FROM players a
               JOIN entity_cells ec ON ec.player_id = a.id
              WHERE a.race = 'altar' AND a.godId != 0 AND ec.plan IN ({$marks})
              GROUP BY a.godId",
            $plans
        ) as $row) {
            $counts[(int) $row['godId']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Plans held by exactly one god, counted per god: a plan with altars of two
     * gods is contested and belongs to nobody.
     *
     * @param list<string>|null $plans season plans by default
     * @return array<int, int> godId => controlled plan count
     */
    public function controlledPlanCountsByGod(?array $plans = null): array
    {
        $plans ??= $this->seasonPlans();
        if ($plans === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($plans), '?'));
        $counts = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT MIN(a.godId) AS godId
               FROM players a
               JOIN entity_cells ec ON ec.player_id = a.id
              WHERE a.race = 'altar' AND a.godId != 0 AND ec.plan IN ({$marks})
              GROUP BY ec.plan
             HAVING COUNT(DISTINCT a.godId) = 1",
            $plans
        ) as $row) {
            $godId = (int) $row['godId'];
            $counts[$godId] = ($counts[$godId] ?? 0) + 1;
        }

        return $counts;
    }
}
