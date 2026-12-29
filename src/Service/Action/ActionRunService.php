<?php

namespace App\Service\Action;

use App\Action\ActionResults;
use App\Action\Condition\ConditionObject;
use App\Action\Condition\ConditionRegistry;
use App\Entity\Action;
use App\Factory\EntityManagerFactory;
use App\Factory\PlayerFactory;
use App\Monster\MonsterSenses;
use App\Service\ActionExecutorService;
use App\Service\ActionService;
use App\Service\PlayerActionsService;
use App\Service\ScreenshotService;
use App\Service\WarSchool\SkillPrerequisiteService;
use App\View\ActionResultsView;
use Classes\Player;

/**
 * A character runs one of their actions on a target, with the checks
 * action.php made before it: the target is the one observed (still on the
 * cell it was seen on), the action exists and its prerequisites hold, a
 * heal needs a wound. Then the action runs (ActionExecutorService), leaves
 * its event, and its arena frame unless it was blocked.
 */
final class ActionRunService
{
    /** What an action takes from its actor: points, items */
    private const COSTS = ['RequiresTraitValue', 'RequiresItem', 'ItemPick'];

    /**
     * @param ?int $targetId null: the action is on oneself (a build from the inventory…)
     * @param ?object $seenAt the target's cell when it was observed (x, y, z, plan); required for a target
     * @param array<string, mixed> $input what the action reads (an item picked, a text…)
     */
    public function run(Player $player, string $actionName, ?int $targetId, ?object $seenAt, array $input = []): ActionRunResult
    {
        $player->get_data();
        $player->get_caracs();
        // The conditions read the actor's cell (PlanCondition…): loaded before anything runs
        $player->getCoords();
        $target = PlayerFactory::legacy($targetId ?? (int) $player->id);
        // Gone since it was seen (a building destroyed…): get_data() would end the page
        if ($targetId !== null && EntityManagerFactory::getEntityManager()->getConnection()->fetchOne('SELECT 1 FROM players WHERE id = ?', [$targetId]) === false) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Votre cible a disparu.');
        }
        $target->get_data();
        $target->get_caracs();
        $pvBefore = $target->getRemaining('pv');
        $action = (new ActionService())->getActionByName($actionName);

        $refusal = $this->refusal($player, $action, $target, $targetId !== null, $seenAt, $pvBefore);
        if ($refusal !== null) {
            return $refusal;
        }
        // refusal() refuses an unknown action
        \assert($action instanceof Action);
        try {
            $executor = new ActionExecutorService($action, $player, $target, input: $input);
            $results = $executor->executeAction();
        } catch (\Exception $e) {
            return new ActionRunResult(ActionRunResult::FAILED, $e->getMessage(), $target, targetPvBefore: $pvBefore, targetPvAfter: $target->getRemaining('pv'));
        }
        $resultsText = (new ActionResultsView($results))->getActionResults();
        $monsterPaths = $this->afterRun($player, $action, $target, $results, $resultsText);

        return new ActionRunResult(
            ActionRunResult::RAN,
            target: $target,
            results: $results,
            resultsText: $resultsText,
            deathReports: $executor->getDeathReports(),
            targetPvBefore: $pvBefore,
            targetPvAfter: $executor->getFinalTargetPv(),
            redraw: $action->refreshScreen(),
            monsterPaths: $monsterPaths,
            repeatable: $this->isRepeatable($player, $action, $target, $executor->getFinalTargetPv(), $input),
        );
    }

    /**
     * Why the action may not run, or null: a heal on someone unhurt, a
     * target not seen or gone from where it was seen, an unknown action,
     * a skill whose prerequisites no longer hold.
     */
    private function refusal(Player $player, ?Action $action, Player $target, bool $aimed, ?object $seenAt, int|float $pvBefore): ?ActionRunResult
    {
        if ($action !== null && (new ActionTypeRegistry())->isA($action, 'heal') && $pvBefore == $target->caracs->pv) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Ce personnage n\'a pas besoin de soins.');
        }
        // A real target must have been seen somewhere: leaving the cell out does not get around the check
        if ($aimed && $seenAt === null) {
            return new ActionRunResult(ActionRunResult::INVALID, 'error coords');
        }
        // A target on no cell is put away or carried: it cannot be the one aimed at
        $at = $target->getCoords();
        if ($at === null || ($seenAt !== null
            && ($seenAt->x != $at->x || $seenAt->y != $at->y || $seenAt->z != $at->z || $seenAt->plan != $at->plan))) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Votre cible s\'est déplacée.');
        }
        // An unknown name is refused, never guessed: a typo must not become an attack
        if ($action === null) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Action inconnue.');
        }
        $owned = (new PlayerActionsService())->getActionsWithType($player->getId());
        if (($owned[$action->getName()] ?? '') === 'sort'
            && !SkillPrerequisiteService::forPlayer($player->getId())->areOwnedActionPrerequisitesMet($action)) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Les pré-requis de cette compétence ne sont plus remplis.');
        }

        return null;
    }

    /**
     * Whether « Refaire » is worth offering: the target is not dead, and the
     * actor has the points and the item for another one.
     *
     * @param array<string, mixed> $input
     */
    private function isRepeatable(Player $player, Action $action, Player $target, int|float $targetPv, array $input): bool
    {
        if ($targetPv < 1) {
            return false;
        }
        $actor = new Player((int) $player->id);
        $actor->get_data();
        $actor->get_caracs();
        $registry = new ConditionRegistry();
        foreach ($action->getConditions() as $condition) {
            if (in_array($condition->getConditionType(), self::COSTS, true)
                && $registry->getCondition($condition->getConditionType())?->check($actor, $target, $condition, new ConditionObject($input))->isSuccess() === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * What follows an action that ran: its event, wherever it was started
     * from; its arena frame unless it was blocked (it changed no pixel);
     * what the monsters around do about it; the cached board dropped when
     * the action changes it.
     *
     * @return array<int, mixed> the cells the monsters in sight walked
     */
    private function afterRun(Player $player, Action $action, Player $target, ActionResults $results, string $resultsText): array
    {
        ActionEventLogger::write($action, $results, $player, $target, $resultsText);
        if (!$results->isBlocked()) {
            try {
                (new ScreenshotService())->generateAutomaticScreenshot($player, $action->getName());
            } catch (\Throwable $e) {
                error_log('Capture arene impossible : ' . $e->getMessage());
            }
        }
        // Like a step, an action stirs the monsters that see it; one that survives an attack, landed or not, answers it
        $monsterPaths = [];
        if (!$results->isBlocked()) {
            $attacked = (int) $target->id < 0 && (new ActionTypeRegistry())->isA($action, 'attack') ? (int) $target->id : null;
            $senses = new MonsterSenses();
            // Told in the events, shown by their marks
            $senses->playerActed($player, $attacked);
            $monsterPaths = $senses->pathsSeenBy($player);
        }
        if ($action->refreshScreen()) {
            $board = 'datas/private/players/' . $player->id . '.svg';
            if (file_exists($board)) {
                unlink($board);
            }
        }

        return $monsterPaths;
    }
}
