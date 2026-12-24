<?php

namespace App\ReadModel;

use Classes\Player;

/** Where a character stands, as the top bar names it. */
final class CharacterPlace
{
    /**
     * Where the character stands, as the top bar says it: the plan's name,
     * the coordinates and the first biome of the cell, if any.
     *
     * @return array{plan: string, x: int, y: int, z: int, biome: ?string}
     */
    public static function of(Player $player): array
    {
        $coords = $player->getCoords();
        $planJson = plans()->read($coords->plan);
        $biomes = (new \App\Service\Map\BiomeCellService())->namesAt((string) $coords->plan, (int) $coords->x, (int) $coords->y, (int) $coords->z, (int) $player->id);

        return [
            'plan' => is_object($planJson) ? (string) $planJson->name : '?',
            'x' => (int) $coords->x,
            'y' => (int) $coords->y,
            'z' => (int) $coords->z,
            'biome' => $biomes[0] ?? null,
        ];
    }
}
