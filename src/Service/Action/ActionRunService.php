<?php

namespace App\Service\Action;

use App\Entity\Action;
use App\Factory\PlayerFactory;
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
        $target->get_data();
        $target->get_caracs();
        $pvBefore = $target->getRemaining('pv');

        $action = (new ActionService())->getActionByName($actionName);
        if ($action instanceof Action && (new ActionTypeRegistry())->isA($action, 'heal') && $pvBefore == $target->caracs->pv) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Ce personnage n\'a pas besoin de soins.');
        }

        // A real target must have been seen somewhere: leaving the cell out does not get around the check
        if ($targetId !== null && $seenAt === null) {
            return new ActionRunResult(ActionRunResult::INVALID, 'error coords');
        }
        // A target on no cell is put away or carried: it cannot be the one aimed at
        $at = $target->getCoords();
        if ($at === null || ($seenAt !== null
            && ($seenAt->x != $at->x || $seenAt->y != $at->y || $seenAt->z != $at->z || $seenAt->plan != $at->plan))) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Votre cible s\'est déplacée.');
        }

        // An unknown name is refused, never guessed: a typo must not become an attack
        if (!$action instanceof Action) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Action inconnue.');
        }
        $owned = (new PlayerActionsService())->getActionsWithType($player->getId());
        if (($owned[$action->getName()] ?? '') === 'sort'
            && !SkillPrerequisiteService::forPlayer($player->getId())->areOwnedActionPrerequisitesMet($action)) {
            return new ActionRunResult(ActionRunResult::REFUSED, 'Les pré-requis de cette compétence ne sont plus remplis.');
        }

        try {
            $executor = new ActionExecutorService($action, $player, $target, input: $input);
            $results = $executor->executeAction();
        } catch (\Exception $e) {
            return new ActionRunResult(ActionRunResult::FAILED, $e->getMessage(), $target, targetPvBefore: $pvBefore, targetPvAfter: $target->getRemaining('pv'));
        }

        $resultsText = (new ActionResultsView($results))->getActionResults();
        // An action always leaves its event, wherever it was started from
        ActionEventLogger::write($action, $results, $player, $target, $resultsText);
        // Arena capture: a blocked action changes no pixel, no frame for it
        if (!$results->isBlocked()) {
            try {
                (new ScreenshotService())->generateAutomaticScreenshot($player, $action->getName());
            } catch (\Throwable $e) {
                error_log('Capture arene impossible : ' . $e->getMessage());
            }
        }
        // The cached board is out of date: the next page draws it again
        if ($action->refreshScreen()) {
            $board = 'datas/private/players/' . $player->id . '.svg';
            if (file_exists($board)) {
                unlink($board);
            }
        }

        return new ActionRunResult(
            ActionRunResult::RAN,
            target: $target,
            results: $results,
            resultsText: $resultsText,
            deathReports: $executor->getDeathReports(),
            targetPvBefore: $pvBefore,
            targetPvAfter: $executor->getFinalTargetPv(),
            redraw: $action->refreshScreen(),
        );
    }
}
