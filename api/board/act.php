<?php
/**
 * An action for the new board (module BoardV2): the same checks and run as
 * action.php (ActionRunService), the outcome as JSON. The body is JSON
 * (ActRequest). The answer is data: the report and the deaths as messages
 * (ActionResultsView::data, DeathReport), each client draws them.
 * The report (rolls, damage) is still the game's HTML (ActionResultsView).
 */

use App\Board\ActRequest;
use App\Board\BoardRequest;
use App\Board\RequestRefused;
use App\Board\Scene;
use App\Service\Action\ActionRunResult;
use App\Service\Action\ActionRunService;
use App\View\ActionResultsView;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->mustPost();
    $player = $request->player;
    $plan = (string) $player->getCoords()->plan;
    $act = ActRequest::from($request->body) ?? throw RequestRefused::invalid();
    $run = (new ActionRunService())->run($player, $act->action, $act->targetId, $act->seenAt($plan), $act->input($plan));
    $ran = $run->status === ActionRunResult::RAN;
    $maxPv = (int) ($run->target?->caracs->pv ?? 0);

    return [
        'status' => $run->status,
        'message' => $run->message,
        'report' => $ran ? (new ActionResultsView($run->results))->data() : null,
        'deathReports' => $ran ? $run->deathReports : [],
        'targetPvPct' => $maxPv > 0 ? (int) floor($run->targetPvAfter / $maxPv * 100) : null,
        'scene' => $ran ? Scene::after((int) $player->id, $request->flag('projection'), (int) $request->get('feedLogId'), ownCell: false) : null,
    ];
});
