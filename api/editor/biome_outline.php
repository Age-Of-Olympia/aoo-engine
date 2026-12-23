<?php
/**
 * Saves the outline drawn on the map editor for a biome of the plan on
 * screen, or a new one (biome 0). Body {biome, zone, biomeType, name};
 * answer {notes}.
 */

use App\Board\EditorRequest;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\BiomeAdminService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static function (EditorRequest $request): array {
    $plan = (string) $request->here->plan;
    if (!Modules::on(Module::Biomes, null, $plan)) {
        throw new InvalidArgumentException('Module désactivé');
    }
    $saved = (new BiomeAdminService())->saveOutline($plan, $request->int('biome'), $request->text('zone'), $request->int('biomeType'), $request->text('name'));

    return ['notes' => ['Contour enregistré : le biome couvre ' . $saved['cells'] . ' case(s).']];
});
