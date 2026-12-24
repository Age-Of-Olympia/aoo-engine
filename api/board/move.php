<?php
/**
 * A step for the new board (module BoardV2): the same rules as go.php
 * (StepService), the result as JSON. The body is JSON: {x, y} and, once a
 * question was answered, its field (digConfirmed, jumpConfirmed,
 * elevateChoice). Once moved, `scene` is all the page shows
 * around the character (Scene::after), so a step takes one request.
 */

use App\Board\BoardRequest;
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
    // A turn that fell due meanwhile waits for the page to be loaded (board.php), never starting by itself
    $result = (new StepService())->step($player, new StepRequest(
        $request->int('x'),
        $request->int('y'),
        digConfirmed: $request->flag('digConfirmed'),
        jumpConfirmed: $request->flag('jumpConfirmed'),
        elevateChoice: $elevate === null ? null : (int) $elevate,
        tutorialCostsMoves: TutorialHelper::movesCost((string) $player->getCoords()->plan),
    ));

    return get_object_vars($result) + ['scene' => $result->status === StepStatus::Moved ? Scene::after(
        (int) $player->id,
        $request->flag('projection'),
        (int) $request->get('feedLogId'),
        // A tutorial drives the selection itself
        ownCell: empty($_SESSION['in_tutorial'])
    ) : null];
});
