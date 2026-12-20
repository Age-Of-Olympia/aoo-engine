<?php

namespace App\Board;

/**
 * What is placed on a cell, each layer in its own table: ground, materials
 * and elements under the entities, foreground pieces over them.
 */
enum Layer: string
{
    case Ground = 'ground';
    case Material = 'material';
    case Element = 'element';
    case Foreground = 'foreground';

    /** Where its images are, under img/ */
    public function imageDir(): string
    {
        return match ($this) {
            self::Ground => 'tiles',
            self::Material => \App\Service\Map\MaterialService::LAYER,
            self::Element => 'elements',
            self::Foreground => 'foregrounds',
        };
    }

    public function table(): string
    {
        return match ($this) {
            self::Ground => 'map_tiles',
            self::Material => 'map_materials',
            self::Element => 'map_elements',
            self::Foreground => 'map_foregrounds',
        };
    }
}
