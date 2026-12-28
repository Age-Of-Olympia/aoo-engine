<?php

namespace App\Service\Map\Step;

use App\Service\FactionService;
use App\Service\Map\BoardChanges;
use App\Service\Map\ElevationService;
use App\Service\Map\TriggerRequirements;
use App\Service\PlanAdminService;
use Classes\Db;
use Classes\Log;
use Classes\Player;
use Classes\View;

/**
 * The triggers that act when a character steps on their cell, by name. Each
 * one passes (null), refuses or asks (a result), or changes where the step
 * leads (the target). Other trigger names do nothing on a step: `grow` is a
 * growth point read by the plants' cron.
 */
final class StepTriggers
{
    /** @var list<string> */
    public const NAMES = ['elevate', 'forbidden', 'need', 'restore', 'rez', 'tp'];

    public function apply(string $name, string $params, int $triggerId, Player $player, StepRequest $request, StepTarget $target): ?StepResult
    {
        return match ($name) {
            'elevate' => $this->elevate($params, $player, $request, $target),
            'forbidden' => StepResult::refused('Impossible de se rendre à cet endroit.'),
            'need' => TriggerRequirements::met($player, $params) ? null : StepResult::refused(TriggerRequirements::REFUSAL),
            'restore' => $this->restore($params, $player),
            'rez' => $this->rez($player, $target),
            'tp' => $this->teleport($params, $triggerId, $player, $target),
            default => null,
        };
    }

    /**
     * params: "z,rank,days[,question|up|stay]". A player of at least that
     * rank goes up to level z of this plan, as far from this cell as `days`
     * days of their walk reach, on a floor (ElevationService); the cell's
     * other triggers then stop. A lower rank passes: the cell's next trigger
     * (a `rez`) acts. With a question, the player first chooses between two
     * buttons: `up` (blue) goes up, `stay` (red) passes too. The question may
     * hold commas: it is everything after the third one.
     */
    private function elevate(string $params, Player $player, StepRequest $request, StepTarget $target): ?StepResult
    {
        $parts = explode(',', $params, 4);
        [$z, $rank, $days] = array_map('intval', array_slice($parts, 0, 3) + ['0', '0', '0']);
        [$question, $up, $stay] = array_map('trim', explode('|', (string) ($parts[3] ?? ''), 3) + ['', 'Monter', 'Rester']);

        if ((int) $player->data->rank < $rank) {
            return null;
        }
        if ($question !== '') {
            if ($request->elevateChoice === null) {
                return StepResult::asks(new StepQuestion(StepQuestion::ELEVATE, $question, [
                    ['value' => 1, 'label' => $up, 'className' => 'aoo-dialog-choice--blue'],
                    ['value' => 0, 'label' => $stay, 'className' => 'aoo-dialog-choice--red'],
                ]));
            }
            if ($request->elevateChoice !== 1) {
                return null;
            }
        }

        if (!isset($player->caracs)) {
            $player->get_caracs();
        }
        // One cell short: the player lands on a free cell next to the target, never on it
        $landing = (new ElevationService())->landing($target->coords, $z, max(1, $days * (int) $player->caracs->mvt - 1));
        if ($landing === null) {
            return null;
        }

        $target->coords = $landing;
        $target->coordsId = (int) View::get_free_coords_id_arround($target->coords, 1, avoidElements: true);
        BoardChanges::cell($player->coords);
        $target->stopTriggers = true;

        return null;
    }

    /**
     * params: "[max rank]". The player gets back every hit point and magic
     * point they lost (negative pool bonuses); effects stay. With a rank,
     * only players of that rank or lower.
     */
    private function restore(string $params, Player $player): null
    {
        $maxRank = trim($params);
        if ($maxRank !== '' && (int) $player->data->rank > (int) $maxRank) {
            return null;
        }

        (new Db())->exe("DELETE FROM players_bonus WHERE player_id = ? AND name IN ('pv', 'pm') AND n < 0", [(int) $player->id]);
        $player->refresh_caracs();

        return null;
    }

    /** The faction's respawn point, out of the underworld. */
    private function rez(Player $player, StepTarget $target): null
    {
        $faction = (new FactionService())->getFactionData($player->data->faction);
        $plan = $faction->respawnPlan ?? plans()->worldPlan();
        $spawn = $faction->respawnCoords ?? (object) ['x' => 0, 'y' => 0, 'z' => 0];

        $target->coords = (object) ['x' => $spawn->x, 'y' => $spawn->y, 'z' => $spawn->z, 'plan' => $plan];
        $target->coordsId = (int) View::get_free_coords_id_arround($target->coords);

        // The event is logged on the arrival plan; go() still needs the cell left
        $leftPlan = $player->coords->plan;
        $player->coords->plan = $plan;
        Log::put($player, $player, $player->data->name . ' est arrivé sur Olympia.', type: 'rez');
        $player->coords->plan = $leftPlan;

        return null;
    }

    /**
     * params: "x,y,z,plan[,condition]"; a value left as its own name
     * (x, y, z, plan) or as `-` keeps the cell's. The split limit keeps the condition
     * whole, commas included.
     */
    private function teleport(string $params, int $triggerId, Player $player, StepTarget $target): ?StepResult
    {
        $parts = array_map('trim', explode(',', $params, 5));
        $need = $parts[4] ?? '';
        if ($need !== '' && !TriggerRequirements::met($player, $need)) {
            return StepResult::refused(TriggerRequirements::REFUSAL);
        }

        $here = $target->coords;
        $coords = (object) [
            'x' => is_numeric($parts[0]) ? $parts[0] : $here->x,
            'y' => is_numeric($parts[1] ?? '') ? $parts[1] : $here->y,
            'z' => is_numeric($parts[2] ?? '') ? $parts[2] : $here->z,
            'plan' => in_array($parts[3] ?? 'plan', ['plan', '-'], true) ? $here->plan : $parts[3],
        ];
        // An unknown plan would be created on the fly by the coords lookup: refuse and leave a trace
        if (!(new PlanAdminService())->planExists((string) $coords->plan)) {
            error_log('[tp] déclencheur ' . $triggerId . ' vers un plan inconnu : ' . $coords->plan);

            return StepResult::refused('Ce téléporteur mène vers un plan inexistant (« ' . $coords->plan . ' »). Signalez ce bug à l\'équipe.');
        }

        $target->coords = $coords;
        $target->coordsId = (int) View::get_free_coords_id_arround($target->coords, 1, avoidElements: true);
        BoardChanges::cell($player->coords);

        return null;
    }
}
