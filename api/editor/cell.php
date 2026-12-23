<?php
/** What lies on a cell of the map editor. Body {x, y}; answer {things} (CellContentsService). */

use App\Board\EditorRequest;
use App\Service\Map\CellContentsService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static fn (EditorRequest $request): array => ['things' => (new CellContentsService())->of($request->cell())]);
