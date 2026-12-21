<?php

namespace App\Board;

/**
 * What is placed on a cell, in the current board's order: ground,
 * materials and elements under plants and roads, items lying on the ground
 * and marks over them, the characters and structures next, foreground
 * pieces over everything.
 */
enum Layer: string
{
    case Ground = 'ground';
    case Material = 'material';
    case Element = 'element';
    case Item = 'item';
    case Mark = 'mark';
    case Foreground = 'foreground';
    // The map editor's only: never drawn in play, above everything there
    case Trigger = 'trigger';
    case Dialog = 'dialog';

    /** @return list<self> what the game's board draws: all but the editor's */
    public static function play(): array
    {
        return [self::Ground, self::Material, self::Element, self::Item, self::Mark, self::Foreground];
    }

    /** Where its images are, under img/ */
    public function imageDir(): string
    {
        return match ($this) {
            self::Ground => 'tiles',
            self::Material => \App\Service\Map\MaterialService::LAYER,
            self::Element => 'elements',
            // Whatever lies there, one bag shows it
            self::Item => 'tiles',
            self::Mark => 'marks',
            self::Foreground => 'foregrounds',
            self::Trigger => 'triggers',
            self::Dialog => 'dialogs',
        };
    }

    public function table(): string
    {
        return match ($this) {
            self::Ground => 'map_tiles',
            self::Material => 'map_materials',
            self::Element => 'map_elements',
            self::Item => 'map_items',
            self::Mark => 'map_marks',
            self::Foreground => 'map_foregrounds',
            self::Trigger => 'map_triggers',
            self::Dialog => 'map_dialogs',
        };
    }
}
