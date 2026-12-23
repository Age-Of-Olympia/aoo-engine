<?php

namespace App\Service\Map;

use App\Service\TiledMapService;

/** What the map editor's chosen tool lays: a layer, what goes on it, its setting and its angle. */
final readonly class BrushStroke
{
    public int $rotation;

    public function __construct(public string $type, public string $src, public string $params = '', int $rotation = 0)
    {
        // The mouse wheel turns by quarters; anything else lands straight
        $this->rotation = in_array($rotation, TiledMapService::ROTATIONS, true) ? $rotation : 0;
    }

    /** How the undo list names it: the shade has a name of its own among the scenery. */
    public function undoType(): string
    {
        return $this->isShade() ? 'shade' : $this->type;
    }

    public function isShade(): bool
    {
        return $this->type === 'foregrounds' && $this->src === 'ombre';
    }
}
