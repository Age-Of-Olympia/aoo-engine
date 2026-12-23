<?php
/**
 * A side panel feed for the new board (module BoardV2), as data: the
 * messages of the day (?feed=mdj) or the events seen (?feed=events), as
 * load_chat.php and load_events.php show them on the game's page
 * (FeedRenderer).
 */

use App\Board\BoardRequest;
use App\Board\RequestRefused;
use App\View\Hud\FeedRenderer;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->player->get_data(false);

    return match ($request->get('feed')) {
        'mdj' => FeedRenderer::mdjData($request->player),
        'events' => FeedRenderer::eventsData($request->player),
        default => throw RequestRefused::invalid(),
    };
});
