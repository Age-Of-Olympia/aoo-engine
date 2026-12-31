<?php

namespace App\Service\Action;

use App\Factory\EntityManagerFactory;

/** Icon classes available in the local stylesheets. */
final class IconCatalog
{
    /** Passive glyphs are selected by tree, except for spell slots. */
    public const PASSIVE_ICONS = [
        'melee' => 'gi-lorc-swords-emblem',
        'distance' => 'gi-lorc-target-arrows',
        'magic' => 'gi-delapouite-dragon-orb',
        'spell-slot' => 'gi-delapouite-spell-book',
        'stealth' => 'gi-lorc-hood',
        'survival' => 'gi-lorc-winged-shield',
    ];

    /** Columns that hold one icon class. Dialogue buttons keep theirs in dialogs.dialog_data. */
    public const ICON_COLUMNS = [
        'actions' => 'icon',
        'effects' => 'icon',
        'factions' => 'raFont',
        'tutorial_catalog' => 'icon',
    ];

    /**
     * Every collection, over 1 MB: for the admin pages with the icon picker.
     * Game pages take usedIconsCss() instead.
     *
     * @return list<string>
     */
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

    /** CSS of the passive glyphs and icons saved in the database, RPG Awesome aside (it has its own font file). */
    public function usedIconsCss(): string
    {
        $db = EntityManagerFactory::getEntityManager()->getConnection();

        // Compared as bytes: these tables do not share one collation.
        $reads = ["SELECT CAST(dialog_data AS BINARY) FROM dialogs WHERE dialog_data LIKE '%\"icon\"%'"];
        foreach (self::ICON_COLUMNS as $table => $column) {
            $reads[] = "SELECT CAST({$column} AS BINARY) FROM {$table} WHERE {$column} NOT LIKE 'ra-%'";
        }

        $icons = array_values(self::PASSIVE_ICONS);
        foreach ($db->fetchFirstColumn(implode(' UNION ', $reads)) as $value) {
            // A dialogue comes back as its whole JSON, the other rows as one icon class.
            if (str_starts_with($value, '[') || str_starts_with($value, '{')) {
                preg_match_all('/"icon"\s*:\s*"([^"]+)"/', $value, $matches);
                array_push($icons, ...$matches[1]);
            } else {
                $icons[] = $value;
            }
        }

        return $this->cssFor($icons);
    }

    /**
     * The rules of these icons, with the base rule of each collection they come from.
     *
     * @param list<string> $icons
     */
    public function cssFor(array $icons): string
    {
        $icons = array_filter(
            array_unique($icons),
            static fn (string $icon): bool => $icon !== '' && !str_starts_with($icon, 'ra-'),
        );
        if ($icons === []) {
            return '';
        }

        $wanted = implode('|', array_map(static fn (string $icon): string => preg_quote($icon, '/'), $icons));
        $css = '';
        foreach (self::stylesheetPaths() as $path) {
            $sheet = (string) file_get_contents(dirname(__DIR__, 3) . $path);
            if (preg_match_all('/^\.(?:' . $wanted . ')\{--.*$/m', $sheet, $rules) > 0) {
                // A sheet is its base rule, then one line per icon.
                $base = (string) preg_replace('/^\.[a-z0-9-]+\{--.*/ms', '', $sheet, 1);
                $css .= $base . implode("\n", $rules[0]) . "\n";
            }
        }

        // Inlined in a page, the paths no longer start from the css folder.
        return str_replace('url(', 'url(/css/', $css);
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
