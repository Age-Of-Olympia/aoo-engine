<?php
/**
 * Moves an admin's character to a cell, from the game's board or the map
 * editor. Body {x, y, z, plan, crossBiomes}: the character's own level and
 * plan when not given; from the game the biomes' effects apply as a step's
 * would, the editor moves silently.
 */

use App\Board\EditorRequest;
use App\Board\EditorView;
use App\Service\Map\BiomeEvents;
use Classes\View;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

EditorRequest::handle(static function (EditorRequest $request): array {
    $target = clone $request->player->getCoords();
    [$target->x, $target->y] = [$request->int('x'), $request->int('y')];
    if ($request->text('plan') !== '') {
        [$target->plan, $target->z] = [$request->text('plan'), $request->int('z')];
        if (!plans()->exists($target->plan)) {
            throw new InvalidArgumentException('Plan inconnu : ' . $target->plan);
        }
    }
    $target->coordsId = View::get_coords_id($target);
    $request->player->go($target, $request->int('crossBiomes') === 1 ? BiomeEvents::Cross : BiomeEvents::None);
    EditorView::moveCamera(null);

    return [];
});
