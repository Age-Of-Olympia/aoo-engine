<?php
/**
 * What the character sees, as data, for the new board (module BoardV2):
 * cells, tiles, materials, elements and entities in world coordinates.
 * `projection`: the projection view is on, the levels around come too.
 */

use App\Board\BoardRequest;
use App\Board\Scene;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static fn (BoardRequest $request): array => Scene::board($request->player, $request->flag('projection')));
