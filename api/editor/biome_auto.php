<?php
/** The biomes the map on screen suggests. Body {smallest, smoothing, trees}; answer: BiomeAutoService::propose(). Nothing is saved. */

use App\Board\EditorRequest;
use App\Service\Map\BiomeAutoService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static fn (EditorRequest $request): array => (new BiomeAutoService())->propose($request->biomePlan(), $request->ints(array_keys(BiomeAutoService::SETTINGS))));
