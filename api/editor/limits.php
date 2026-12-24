<?php
/**
 * Where the level on screen already passes a digging limit (warned, never
 * refused). Apart from the board: it reads the whole level, and no edit
 * waits for it. Answer {warnings: list of strings}.
 */

use App\Board\EditorRequest;
use App\Service\Map\DigLimitService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static function (EditorRequest $request): array {
    // The next edit needs the session: it does not wait for this
    session_write_close();

    return ['warnings' => (new DigLimitService())->breaches((string) $request->here->plan, (int) $request->here->z)];
});
