<?php
/**
 * The map editor's tool on the cells of a rectangle, one cell when both
 * corners are the same. Body {type, src, params, rotation, from, to};
 * answer {notes, refusals}.
 */

use App\Board\EditorRequest;
use App\Board\EditorView;
use App\Service\Map\BrushStroke;
use App\Service\Map\EditorBrushService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static function (EditorRequest $request): array {
    $stroke = new BrushStroke($request->text('type'), $request->text('src'), $request->text('params'), $request->int('rotation'));
    $cells = $request->cells();
    $undo = EditorView::undo();
    $undo->record($stroke->undoType(), $cells);
    $answer = (new EditorBrushService())->apply($stroke, $cells, (int) $request->player->id);
    if ($answer['changed'] === 0) {
        $undo->forget();
    }

    return ['notes' => $answer['notes'], 'refusals' => $answer['refusals']];
});
