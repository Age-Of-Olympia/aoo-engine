<?php
/** What the biome brush would paint from a cell. Body {x, y}; answer {name, cells}: the biome and how many cells, refused without a biome. */

use App\Board\EditorRequest;
use App\Service\Map\BiomeBrushService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static function (EditorRequest $request): array {
    $extent = (new BiomeBrushService())->extent($request->cell()) ?? throw new InvalidArgumentException('Aucun biome sur cette case.');

    return ['name' => $extent['name'], 'cells' => count($extent['coords'])];
});
