<?php

namespace App\Service\Map\Step;

use App\Monster\MonsterSenses;
use App\Service\Action\ActionEventLogger;
use App\Service\ActionExecutorService;
use App\Service\ActionService;
use App\Service\Decay\StructureDecayService;
use App\Service\Map\BiomeRulesService;
use App\Service\Map\DigLimitService;
use App\Service\Map\FallService;
use App\Service\Map\GroundLayerService;
use App\Service\Map\MaterialService;
use App\Service\Map\SolidGroundService;
use App\Service\Map\TileOccupancyService;
use App\Service\MapElementService;
use App\Service\PlayerExchangeService;
use App\Service\PlayerService;
use App\Service\TriggerPaletteService;
use App\Service\WearService;
use App\View\ActionResultsView;
use Classes\Db;
use Classes\Element;
use Classes\Player;
use Classes\View;

/**
 * One step of a character onto a cell next to theirs (or their own cell,
 * to take its passage), in the game's order: refusals, the cell's
 * triggers, digging a full cell or jumping into a hole, the movement it
 * costs, the footprint, the move itself, then what follows it (a fall,
 * broken exchanges, a death, the road's upkeep).
 *
 * Everything between the triggers and the move runs in one transaction: a
 * refusal or a question there undoes what the triggers did.
 */
final class StepService
{
    private const PICKAXE = 'Pioche';

    public function step(Player $player, StepRequest $request): StepResult
    {
        if ($player->getRemaining('mvt') < 1) {
            return StepResult::refused('Pas assez de Mouvements.');
        }

        $player->getCoords();
        $target = new StepTarget(
            (object) ['x' => $request->x, 'y' => $request->y, 'z' => $player->coords->z, 'plan' => $player->coords->plan],
            0
        );
        if (View::get_distance($player->coords, $target->coords) > 1) {
            return StepResult::invalid('error distance');
        }
        $aimed = clone $target->coords;
        $target->coordsId = (int) View::get_coords_id($target->coords);
        $target->coords->coordsId = $target->coordsId;

        $planJson = plans()->read($player->coords->plan);
        $refusal = (new TileOccupancyService())->stepRefusal(
            $target->coordsId,
            (int) $player->id,
            TileOccupancyService::charactersVisibleOn($planJson ?: null)
        );
        if ($refusal !== null) {
            return StepResult::refused($refusal);
        }

        $db = new Db();
        $db->beginTransaction();
        try {
            $result = $this->beforeMove($player, $request, $target, $aimed, $planJson, $db);
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if ($result instanceof StepResult) {
            $db->rollBack();

            return $result;
        }
        $db->commit();

        return $this->move($player, $target, $result);
    }

    /**
     * Triggers, digging, jumping, cost and footprint. A result stops the
     * step; otherwise what the move needs to know comes back.
     *
     * @return StepResult|array{jumping: bool, deathReports: list<\App\Action\DeathReport>, dugBareHanded: bool}
     */
    private function beforeMove(Player $player, StepRequest $request, StepTarget $target, object $aimed, mixed $planJson, Db $db): StepResult|array
    {
        $result = $this->triggers($player, $request, $target, $db);
        if ($result !== null) {
            return $result;
        }

        $jumping = false;
        $deathReports = [];
        $dugBareHanded = false;
        if ((new SolidGroundService())->isFull($target->coords)) {
            $dig = $this->dig($player, $request, $target);
            if ($dig instanceof StepResult) {
                return $dig;
            }
            [$deathReports, $dugBareHanded] = $dig;
        } elseif ($target->coords->z > 0
            && !Element::hasFloor($db, $target->coordsId)
            && !$player->effectService->grantsFlight($player->getEffects())
        ) {
            $jump = $this->jump($target, $request);
            if ($jump !== null) {
                return $jump;
            }
            $jumping = true;
        }

        $freeMoves = $this->pay($player, $request, $planJson);
        $this->leaveFootprint($player, $aimed, $planJson, $freeMoves);

        return ['jumping' => $jumping, 'deathReports' => $deathReports, 'dugBareHanded' => $dugBareHanded];
    }

    /** The cell's triggers, newest first; one that sends the character away ends the others. */
    private function triggers(Player $player, StepRequest $request, StepTarget $target, Db $db): ?StepResult
    {
        $res = $db->exe('SELECT id, name, params FROM map_triggers WHERE coords_id = ? ORDER BY id DESC', [$target->coordsId]);
        $triggers = new StepTriggers();
        while ($row = $res->fetch_object()) {
            if (!in_array($row->name, StepTriggers::NAMES, true)) {
                // A placed trigger whose code is gone does nothing; `grow` is read by the plants' cron
                if (!TriggerPaletteService::isKnown($row->name)) {
                    error_log('[go] déclencheur sans consommateur, ignoré : ' . $row->name);
                }
                continue;
            }
            $result = $triggers->apply($row->name, (string) $row->params, (int) $row->id, $player, $request, $target);
            if ($result !== null) {
                return $result;
            }
            if ($target->stopTriggers) {
                break;
            }
        }

        return null;
    }

    /**
     * A full cell, underground or of a material: the step digs it, through
     * the `creuser` action (cost, stone, malus and gallery live in its
     * conditions and instructions). Bare-handed digging tires: asked first.
     *
     * @return StepResult|array{list<\App\Action\DeathReport>, bool} who died of the dig, and whether it was dug bare-handed
     */
    private function dig(Player $player, StepRequest $request, StepTarget $target): StepResult|array
    {
        if (!isset($player->caracs)) {
            $player->get_caracs();
        }
        $refusal = (new MaterialService())->digRefusal($target->coords) ?? (new DigLimitService())->refusal($target->coords);
        if ($refusal !== null) {
            return StepResult::refused($refusal);
        }

        $bareHanded = $player->emplacements->main1->data->name !== self::PICKAXE;
        if ($bareHanded && !$request->digConfirmed) {
            return StepResult::asks(new StepQuestion(
                StepQuestion::DIG,
                "Vous n'avez pas de Pioche en main : creuser à mains nues fatigue (malus).\n\nCreuser quand même ?"
            ));
        }

        $action = (new ActionService())->getActionByName('creuser');
        if ($action === null) {
            throw new \RuntimeException('creuser action missing (run migrations)');
        }
        $executor = new ActionExecutorService($action, $player, $player, input: ['digX' => $target->coords->x, 'digY' => $target->coords->y]);
        $results = $executor->executeAction();
        $deathReports = $executor->getDeathReports();
        // An action always leaves an event, wherever it started from
        ActionEventLogger::write($action, $results, $player, $player, (new ActionResultsView($results))->getActionResults());

        if ($results->isBlocked() || !$results->isSuccess()) {
            $reason = 'Impossible de creuser ici.';
            foreach ($results->getConditionsResultsArray() as $conditionResult) {
                foreach (($conditionResult->getConditionFailureMessages() ?? []) as $message) {
                    $reason = $message;
                    break 2;
                }
            }

            // Refused, the step undoes all it did, the dig with it
            return StepResult::refused($reason);
        }

        return [$deathReports, $bareHanded];
    }

    /** No floor above the surface: a jump to the first ground below, asked first. Null when the jump is on. */
    private function jump(StepTarget $target, StepRequest $request): ?StepResult
    {
        $falls = new FallService();
        if (!$falls->isEmpty($target->coords)) {
            return StepResult::refused('Il faut pouvoir voler pour accéder à ce lieu.');
        }
        $landing = $falls->landing($target->coords);
        if ($landing === null) {
            return StepResult::refused('Il n\'y a rien en dessous pour se poser.');
        }
        if (!$request->jumpConfirmed) {
            $levels = (int) $target->coords->z - (int) $landing->z;

            return StepResult::asks(new StepQuestion(
                StepQuestion::JUMP,
                'Il n\'y a pas de sol ici : vous allez tomber de ' . $levels . ' niveau' . ($levels > 1 ? 'x' : '') . ".\n\nSauter ?"
            ));
        }

        return null;
    }

    /**
     * A step costs a movement on a plan that has a row, unless the biome
     * stepped from, or else the plan, says moves are free; a tutorial step
     * can ask for the cost anyway. Whether moves are free comes back.
     */
    private function pay(Player $player, StepRequest $request, mixed $planJson): bool
    {
        $freeMoves = (new BiomeRulesService())->freeMoves($player->coords) ?? !empty($planJson->free_moves);
        if (($planJson && !$freeMoves) || $request->tutorialCostsMoves) {
            $player->putBonus(['mvt' => -1]);
            // Wear: a move arms the equipped items worn out by moving (boots…), counted at the turn
            (new WearService())->arm($player->id, 'move');
            // The cached caracs show the movement left
            $player->get_caracs();
        }

        return $freeMoves;
    }

    /**
     * A footprint on the cell left, pointing where the step goes, for a
     * turn plus what the walker's effects add (mud). None for the discreet,
     * the flying, the light-footed, nor for taking one's own cell's passage.
     */
    private function leaveFootprint(Player $player, object $aimed, mixed $planJson, bool $freeMoves): void
    {
        if ($player->have_option('incognitoMode') || $player->have_option('invisibleMode')
            || $player->effectService->grantsFlight($player->getEffects())
        ) {
            return;
        }
        $direction = ($aimed->y > $player->coords->y ? 'n' : ($aimed->y < $player->coords->y ? 's' : ''))
            . ($aimed->x > $player->coords->x ? 'e' : ($aimed->x < $player->coords->x ? 'o' : ''));
        if ($direction === '' || $player->have_effect('leger')) {
            return;
        }

        $marks = new MapElementService();
        $marks->putMark('trace_pas_' . $direction, (int) $player->data->coords_id, 1 + $player->effectService->markTurns($player->getEffects()), (int) $player->id);
        // Free moves: no movement count limits the walk, so the plan limits the trail
        if ($freeMoves) {
            $marks->keepLastFootsteps((int) $player->id, (string) $player->coords->plan, (int) ($planJson->footsteps_kept ?? 10));
        }
    }

    /** @param array{jumping: bool, deathReports: list<\App\Action\DeathReport>, dugBareHanded: bool} $before */
    private function move(Player $player, StepTarget $target, array $before): StepResult
    {
        $notices = $player->go($target->coords);
        if ($before['jumping']) {
            // Off the edge: down to the first ground below; the death is settled just after
            array_push($notices, ...(new FallService())->fall($player, settleDeath: false));
        }

        // A step that breaks contact cancels character exchanges
        (new PlayerExchangeService())->cancelOpenExchangesAfterMove($player, $target->coords);

        // The cell's element or the fall may have taken the last PV
        if ($player->getRemaining('pv') < 1) {
            PlayerService::processSelfDeath($player, $before['jumping'] ? FallService::DEATH_CAUSE : 'aux éléments');

            return StepResult::died($before['deathReports']);
        }

        // The monsters that see the cell reached may notice: told in the events, shown by their marks
        $monsterPaths = [];
        if (!$before['jumping']) {
            $senses = new MonsterSenses();
            if ($senses->playerStepped($player) !== []) {
                // One may have struck at once: the death page is armed, else the bar shows the PV left
                if ($player->have_option('deathScreenPending')) {
                    return StepResult::died($before['deathReports']);
                }
                $player->refresh_data();
                $player->get_caracs();
            }
            $monsterPaths = $senses->pathsSeenBy($player);
        }

        // Walking a road keeps it: the step pushes its horizon and mends its wear
        foreach ((new GroundLayerService())->roadsOn((int) View::get_coords_id($target->coords)) as $roadId) {
            (new StructureDecayService())->touchAndHeal($roadId);
        }

        return StepResult::moved($notices, $player->biomeNotices, $before['deathReports'], $before['dugBareHanded'], $player->fishBites, $monsterPaths);
    }
}
