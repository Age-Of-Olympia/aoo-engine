<?php
/** Saves the levels a biome lies on. Body {biome, zMin, zMax}, an empty level for no limit. */

use App\Board\EditorRequest;
use App\Service\Map\BiomeAdminService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    (new BiomeAdminService())->saveBiomeLevels(
        $request->int('biome'),
        BiomeAdminService::level($request->text('zMin')),
        BiomeAdminService::level($request->text('zMax'))
    );

    return [];
});
