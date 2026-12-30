<?php
/** Blends the grounds of the plan on screen where two biomes meet, or puts them back. Body {undo: 0|1, patch: smallest patch kept}; answer {notes}. */

use App\Board\EditorRequest;
use App\Service\Map\BiomeAutoService;
use App\Service\Map\GroundBlendService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::change(static function (EditorRequest $request): array {
    $plan = $request->biomePlan();
    $blends = new GroundBlendService();
    if ($request->int('undo') === 1) {
        return ['notes' => [$blends->unblend($plan) . ' cases ont retrouvé leur sol d\'origine.']];
    }
    $done = $blends->blend($plan, BiomeAutoService::setting('patch', $request->ints(['patch'])));
    $notes = [$done['cells'] . ' cases fondues, ' . $done['generated'] . ' tuiles créées.'];
    if ($done['missing'] !== []) {
        $notes[] = 'Image introuvable, bords laissés nets : ' . implode(', ', $done['missing']) . '.';
    }

    return ['notes' => $notes];
});
