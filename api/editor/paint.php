<?php
/**
 * The map editor's tool on cells. Body {type, src, params, rotation} and
 * either {cells}, a list of [x, y], or {from, to}, a rectangle's corners;
 * {confirmed} once the user accepted what the eraser cannot give back;
 * answer {notes, refusals}.
 */

use App\Board\EditorRequest;
use App\Board\EditorView;
use App\Service\Map\BrushStroke;
use App\Service\Map\EditorBrushService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    $stroke = new BrushStroke($request->text('type'), $request->text('src'), $request->text('params'), $request->int('rotation'));
    $cells = $request->cells();
    $undo = EditorView::undo();
    if ($stroke->type === 'eraser' && $request->int('confirmed') !== 1) {
        $question = $undo->eraserQuestion($cells);
        if ($question !== null) {
            return ['asks' => $question];
        }
    }
    $brush = new EditorBrushService();
    $undo->record($stroke->undoType(), $brush->reach($stroke, $cells));
    try {
        $answer = $brush->apply($stroke, $cells, (int) $request->player->id);
    } catch (Throwable $failure) {
        // Nothing was painted: nothing to take back
        $undo->forget();
        throw $failure;
    }
    if ($answer['changed'] === 0) {
        $undo->forget();
    }
    $undo->settle();

    return ['notes' => $answer['notes'], 'refusals' => $answer['refusals']];
});
