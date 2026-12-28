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
    /** The action that gives an altar to a god */
    public const ACTION = 'consacrer';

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
               LEFT JOIN players g ON g.id = a.godId AND g.race = 'dieu'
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
        $action = (new ActionService())->getActionByName(self::ACTION);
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
