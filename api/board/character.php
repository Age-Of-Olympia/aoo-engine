<?php
/**
 * The character's own counters for the new board (module BoardV2): the
 * same as the current board's top bar (CharacterCounters).
 */

use App\Board\BoardRequest;
use App\Board\Scene;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static fn (BoardRequest $request): array => Scene::character($request->player));
