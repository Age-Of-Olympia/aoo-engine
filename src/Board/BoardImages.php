<?php

namespace App\Board;

/** Which picture stands for what the board shows: a layer's tile, a structure, an object lying there. */
final class BoardImages
{
    /** The plan's ground image, as the board draws it at z 0, still */
    public static function background(string $plan): ?string
    {
        $config = plans()->read($plan);
        foreach ([is_object($config) && !empty($config->bg) ? (string) $config->bg : '', 'img/tiles/' . $plan . '.webp', 'img/tiles/' . $plan . '.png'] as $image) {
            if ($image !== '' && is_file($image)) {
                return AnimatedImage::still($image);
            }
        }

        return null;
    }

    /**
     * Image of a layer tile by name, first format found in the catalog's
     * precedence order (TileCatalogService::IMAGE_EXTENSIONS); the png path
     * when none exists, so a missing image stays visible as a broken tile.
     * Memoised: one stat per name per board.
     */
    public static function layerImage(string $dir, string $name): string
    {
        static $found = [];

        $key = $dir .'/'. $name;
        if(!isset($found[$key])){

            $found[$key] = 'img/'. $key .'.png';
            foreach(\App\Service\TileCatalogService::IMAGE_EXTENSIONS as $ext){

                if(file_exists('img/'. $key .'.'. $ext)){

                    $found[$key] = 'img/'. $key .'.'. $ext;
                    break;
                }
            }
        }

        return $found[$key];
    }

    /**
     * The one rule for what a structure SHOWS: its type's avatar
     * (resolveAvatar's fallback chain), else the initials frame. The
     * board and the build picker's ghost read HERE — a second copy of
     * the chain would drift.
     */
    public static function structureSprite(string $type, string $name): string{

        $resolved = \App\Service\BuildingService::resolveAvatar($type);

        return $resolved !== '' ? $resolved : self::structureInitialsAvatar($name);
    }

    /**
     * The one rule for what a placed OBJECT shows in VIGNETTES
     * (inventory rows, previews, peeks): its item art
     * (img/items/{type}), else the structure chain — a chest without a
     * picture wears its initials frame like any structure.
     */
    public static function exemplarSprite(string $itemName, string $label): string{

        foreach(['webp', 'png'] as $ext){

            $img = 'img/items/'. $itemName .'.'. $ext;

            if(file_exists($img)){

                return $img;
            }
        }

        return self::structureSprite($itemName, $label);
    }

    /**
     * The same object on the BOARD: the structure art first — a placed
     * chest is scenery-scale, its walls sprite fills the tile where the
     * item icon is a small vignette — then the item art, then the
     * initials frame.
     */
    public static function boardExemplarSprite(string $itemName, string $label): string{

        $resolved = \App\Service\BuildingService::resolveAvatar($itemName);

        if($resolved !== ''){

            return $resolved;
        }

        foreach(['webp', 'png'] as $ext){

            $img = 'img/items/'. $itemName .'.'. $ext;

            if(file_exists($img)){

                return $img;
            }
        }

        return self::structureInitialsAvatar($label);
    }

    public static function structureInitialsAvatar(string $name): string{

        $name = trim($name);
        $initials = mb_strtoupper(mb_substr($name, 0, 1), 'UTF-8')
            . mb_strtolower(mb_substr($name, 1, 1), 'UTF-8');

        // width/height : les dimensions intrinsèques sont OBLIGATOIRES —
        // sans elles, un <img> dans un conteneur shrink-to-fit (fiche)
        // s'effondre à 0. Vectoriel : le damier le rend à 50px sans perte.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200" viewBox="0 0 50 50">'
            . '<rect x="2.5" y="2.5" width="45" height="45" rx="7" fill="#efe3c4" stroke="#5b4322" stroke-width="3"/>'
            . '<rect x="7" y="7" width="36" height="36" rx="4" fill="none" stroke="#b39767" stroke-width="1.5"/>'
            . '<text x="25" y="27" text-anchor="middle" dominant-baseline="central"'
            . ' font-family="Georgia,serif" font-size="19" font-weight="bold" fill="#4a3115">'
            . htmlspecialchars($initials, ENT_QUOTES, 'UTF-8')
            . '</text></svg>';

        return 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
    }
}
