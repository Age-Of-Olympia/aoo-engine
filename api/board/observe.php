<?php
/**
 * What the character sees on a cell in sight, for the new board (module
 * BoardV2): ?x=&y= on the character's level, &entity= to look at one of
 * several entities there. The same rules as observe.php.
 */

use App\Board\BoardRequest;
use App\Board\CellObservation;
use App\Board\RequestRefused;
use App\Board\Scene;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static fn (BoardRequest $request): CellObservation => Scene::cell(
    $request->player,
    $request->int('x'),
    $request->int('y'),
    (int) $request->get('entity')
) ?? throw new RequestRefused(403, 'Cette case est hors de votre vue.'));
