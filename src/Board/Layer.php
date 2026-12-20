<?php

namespace App\Board;

/** What is placed on a cell, bottom to top, each layer in its own table. */
enum Layer: string
{
    case Ground = 'ground';
    case Material = 'material';
    case Element = 'element';

    /** Where its images are, under img/ */
    public function imageDir(): string
    {
        return match ($this) {
            self::Ground => 'tiles',
            self::Material => \App\Service\Map\MaterialService::LAYER,
            self::Element => 'elements',
        };
    }

    public function table(): string
    {
        return match ($this) {
            self::Ground => 'map_tiles',
            self::Material => 'map_materials',
            self::Element => 'map_elements',
        };
    }
}
