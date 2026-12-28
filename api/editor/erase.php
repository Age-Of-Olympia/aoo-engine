<?php
/**
 * Removes one thing of a cell, from the map editor's cell panel. Body
 * {x, y, type, id, force}, the thing as cell.php lists it; answer {refusals}: what is protected, unless forced.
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
    $undo->record(match (true) {
        in_array($type, TiledUndoService::TABLES, true) => 'delete',
        $type === TileEraserService::SHADE_STEP => 'shade',
        default => 'delete_entity',
    }, [$cell], in_array($type, TiledUndoService::TABLES, true) ? $type : null);
    try {
        $refusals = (new TileEraserService())->eraseLayer($cell, $type, $request->int('force') === 1, $request->int('id') ?: null);
    } catch (Throwable $failure) {
        $undo->forget();
        throw $failure;
    }
    $refusals === [] ? $undo->settle() : $undo->forget();
    BoardChanges::cellId($cell);

    return ['refusals' => $refusals];
});
