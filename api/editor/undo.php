<?php
/** Takes back the map editor's last change. Answer {notes}. */

use App\Board\EditorRequest;
use App\Board\EditorView;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    $undone = EditorView::undo()->undo($request->text('expected') ?: null);
    if ($undone['place'] !== null) {
        EditorView::bringInto($request->player, $undone['place']);
    }

    return ['notes' => $undone['notes'], 'refusals' => $undone['refusals']];
});
