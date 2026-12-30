<?php
/** Saves the biomes the map suggests over those of the plan on screen. Body {smallest, smoothing, trees}, as proposed; answer {notes}. */

use App\Board\EditorRequest;
use App\Service\Map\BiomeAutoService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    $applied = (new BiomeAutoService())->apply($request->biomePlan(), $request->ints(array_keys(BiomeAutoService::SETTINGS)));

    return ['notes' => [$applied['zones'] . ' biomes enregistrés, ' . $applied['deleted'] . ' anciens supprimés.']];
});
