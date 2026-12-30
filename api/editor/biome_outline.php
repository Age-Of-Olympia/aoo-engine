<?php
/**
 * Saves the outline drawn on the map editor for a biome of the plan on
 * screen, or a new one (biome 0). Body {biome, zone, biomeType, name};
 * answer {notes}.
 */

use App\Board\EditorRequest;
use App\Service\Map\BiomeAdminService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    $saved = (new BiomeAdminService())->saveOutline($request->biomePlan(), $request->int('biome'), $request->text('zone'), $request->int('biomeType'), $request->text('name'));

    return ['notes' => ['Contour enregistré : le biome couvre ' . $saved['cells'] . ' cases.']];
});
