<?php
/**
 * A step for the new board (module BoardV2): the same rules as go.php
 * (StepService), the result as JSON. The body is JSON: {x, y} and, once a
 * question was answered, its field (digConfirmed, jumpConfirmed,
 * elevateChoice). Moved or refused, the step starts the turn due (`turn`).
 * Once something changed, `scene` is all the page shows around the
 * character (Scene::after), so a step takes one request.
 */

use App\Board\BoardRequest;
use App\Board\DueTurn;
use App\Board\Scene;
use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepService;
use App\Service\Map\Step\StepStatus;
use App\Tutorial\TutorialHelper;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->mustPost();
    $player = $request->player;
    $elevate = $request->get('elevateChoice');
    $result = (new StepService())->step($player, new StepRequest(
        $request->int('x'),
        $request->int('y'),
        digConfirmed: $request->flag('digConfirmed'),
        jumpConfirmed: $request->flag('jumpConfirmed'),
        elevateChoice: $elevate === null ? null : (int) $elevate,
        tutorialCostsMoves: TutorialHelper::movesCost((string) $player->getCoords()->plan),
    ));

    $turn = in_array($result->status, [StepStatus::Moved, StepStatus::Refused], true) ? DueTurn::start((int) $player->id) : null;

    return get_object_vars($result) + ['turn' => $turn, 'scene' => $result->status === StepStatus::Moved || $turn !== null ? Scene::after(
        (int) $player->id,
        $request->flag('projection'),
        (int) $request->get('feedLogId'),
        // A tutorial drives the selection itself
        ownCell: empty($_SESSION['in_tutorial'])
    ) : null];
});
