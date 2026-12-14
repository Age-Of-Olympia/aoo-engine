<?php

namespace App\Service\Action;

/** Icon classes available in the local stylesheets. */
final class IconCatalog
{
    /** @return list<string> */
    public static function stylesheetPaths(): array
    {
        $paths = ['/css/game-icons.css', '/css/vector-icons.css', '/css/shikashi-icons.css'];
        if (is_file(dirname(__DIR__, 3) . '/css/raven-icons.css')) {
            $paths[] = '/css/raven-icons.css';
        }

        return $paths;
    }

    /** @return list<string> */
    public function all(): array
    {
        static $icons = null;
        if ($icons === null) {
            $icons = (new RpgAwesomeIcons())->all();
            foreach (self::stylesheetPaths() as $path) {
                $css = (string) file_get_contents(dirname(__DIR__, 3) . $path);
                preg_match_all('/^\.([a-z0-9-]+)\{--(?:game-icon|catalog-icon|pixel-icon):/m', $css, $matches);
                array_push($icons, ...$matches[1]);
            }
        }

        return $icons;
    }

    public function contains(string $icon): bool
    {
        return in_array($icon, $this->all(), true);
    }

    public function assertKnown(string $icon): void
    {
        if ($icon !== '' && !$this->contains($icon)) {
            throw new \InvalidArgumentException("Icône inconnue : {$icon}.");
        }
    }
}
