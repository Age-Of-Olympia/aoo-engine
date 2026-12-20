<?php

namespace App\Board;

/** What is placed on a cell, bottom to top, each layer in its own table. */
enum Layer: string
{
    case Ground = 'ground';
    case Material = 'material';
    case Element = 'element';

    public function table(): string
    {
        return match ($this) {
            self::Ground => 'map_tiles',
            self::Material => 'map_materials',
            self::Element => 'map_elements',
        };
    }
}
