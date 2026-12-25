<?php
/** Puts back the missing pieces of the scenery object a cell belongs to. Body {x, y, piece}; answer {notes}. */

use App\Board\EditorRequest;
use App\Board\EditorView;
use App\Service\Map\BoardChanges;
use App\Service\Map\SceneryObjectService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    $cell = $request->cell();
    $placed = (new SceneryObjectService())->complete($cell, $request->text('piece'));
    if ($placed === 0) {
        return ['notes' => ['Figure déjà complète.']];
    }
    EditorView::undo()->record('object_complete', [$cell]);
    BoardChanges::cellId($cell);

    return ['notes' => [$placed > 1 ? $placed . ' morceaux reposés.' : 'Morceau reposé.']];
});
