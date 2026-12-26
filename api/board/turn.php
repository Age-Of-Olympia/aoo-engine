<?php
/**
 * After a gesture another page answered (picking up, a screen in the
 * panel), for the new board (module BoardV2): starts the character's turn
 * if one is due. POST {}; the answer {turn}, null when none was (DueTurn).
 * Steps and actions carry theirs in their own answer.
 */

use App\Board\BoardRequest;
use App\Board\DueTurn;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->mustPost();

    return ['turn' => DueTurn::start((int) $request->player->id)];
});
