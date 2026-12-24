<?php
/**
 * Removes one layer of a cell, from the map editor's cell panel. Body
 * {x, y, type, force}; answer {refusals}: what is protected, unless forced.
 */

use App\Board\EditorRequest;
use App\Board\EditorView;
use App\Service\Map\BoardChanges;
use App\Service\Map\TiledUndoService;
use App\Service\Map\TileEraserService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    [$cell, $type] = [$request->cell(), $request->text('type')];
    $undo = EditorView::undo();
    $undo->record(in_array($type, TiledUndoService::TABLES, true) ? 'delete' : 'delete_entity', [$cell]);
    try {
        $refusals = (new TileEraserService())->eraseLayer($cell, $type, $request->int('force') === 1);
    } catch (InvalidArgumentException $unknown) {
        $undo->forget();
        throw $unknown;
    }
    if ($refusals !== []) {
        $undo->forget();
    }
    BoardChanges::cellId($cell);

    return ['refusals' => $refusals];
});
