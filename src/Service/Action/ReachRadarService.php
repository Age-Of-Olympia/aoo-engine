<?php

namespace App\Service\Action;

use App\Action\Combat\ReachForecast;
use App\Action\Condition\AntiSpellCondition;
use App\Action\Condition\ComputeCondition;
use App\Action\Condition\ConditionRegistry;
use App\Action\Condition\RequiresDistanceCondition;
use App\Entity\Action;
use App\Entity\ActionCondition;
use App\Enum\ReachOutlook;
use App\Service\BuildingService;
use Classes\Player;
use Classes\View;

/** The radar shown while an action waits for its confirmation: how far the player's own dice can carry it. */
final class ReachRadarService
{
    /**
     * One outlook per cell of the line, from the actor's cell to the target's.
     * Each counts the walls and characters met before it.
     *
     * @return array{cells: list<array{x: int, y: int, outlook: string}>, label: string}|null null for an action without a threshold
     */
    public function scan(Player $actor, Action $action, Player $target): ?array
    {
        [$condition, $forecast] = $this->forecast($actor, $action) ?? [null, null];
        if ($condition === null || $forecast === null) {
            return null;
        }

        $refusal = $this->magicRefusal($actor, $condition);
        $from = $actor->getCoords();
        $to = View::get_nearest_cell_of($from, $target->getId(), $target->getCoords());
        $passWall = $condition->canPassWalls();
        $line = (new BuildingService())->lineOfFireReport($from, $to, $target->getId(), $passWall);

        $fromCell = [(int) $from->x, (int) $from->y];
        $isBlocked = false;
        $malus = 0;
        $outlook = ReachOutlook::Impossible;
        $cells = [];
        foreach ([$fromCell, ...$line['path'], [(int) $to->x, (int) $to->y]] as $cell) {
            $obstacles = count(array_keys($line['obstacles'], $cell, true));
            $isBlocked = $isBlocked || ($obstacles > 0 && !$passWall);
            $distance = max(abs($cell[0] - $fromCell[0]), abs($cell[1] - $fromCell[1]));
            $outlook = $refusal !== null || $isBlocked || !$this->isAllowedAt($action, $distance)
                ? ReachOutlook::Impossible
                : $forecast->outlook($distance, $malus);
            $cells[] = ['x' => $cell[0], 'y' => $cell[1], 'outlook' => $outlook->value];

            $malus += $obstacles * BuildingService::OBSTACLE_MALUS
                + count(array_keys($line['characters'], $cell, true)) * BuildingService::CHARACTER_MALUS;
        }

        return ['cells' => $cells, 'label' => $refusal ?? ($isBlocked ? 'un obstacle bloque la ligne de tir' : $outlook->label($forecast->isLanding))];
    }

    /** What the actor wears may forbid magic, wherever the target stands (AntiSpell, a precondition of the roll). */
    private function magicRefusal(Player $actor, ActionCondition $condition): ?string
    {
        foreach ((new ConditionPreconditionResolver())->resolve($condition->getConditionType()) as $precondition) {
            if ($precondition->handler() instanceof AntiSpellCondition) {
                $refusals = AntiSpellCondition::refusals($actor);

                return $refusals === [] ? null : rtrim($refusals[0], '.');
            }
        }

        return null;
    }

    /** @return array{ActionCondition, ReachForecast}|null */
    private function forecast(Player $actor, Action $action): ?array
    {
        $registry = new ConditionRegistry();
        foreach ($action->getConditions() as $condition) {
            $rule = $registry->getCondition($condition->getConditionType());
            $forecast = $rule instanceof ComputeCondition ? $rule->reachForecast($actor, $condition) : null;
            if ($forecast !== null) {
                return [$condition, $forecast];
            }
        }

        return null;
    }

    private function isAllowedAt(Action $action, int $distance): bool
    {
        foreach ($action->getConditions() as $condition) {
            if ($condition->getConditionType() === 'RequiresDistance'
                && !RequiresDistanceCondition::accepts($condition->getParameters() ?? [], $distance)) {
                return false;
            }
        }

        return true;
    }
}
