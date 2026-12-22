<?php

namespace App\Board;

/** The ES modules of the new board (js/board/) and the map editor (js/editor/), for a page's import map. */
final class BoardModules
{
    /**
     * Each module at its file's date, so a new version is never served from cache.
     *
     * @param string ...$folders under js/
     * @return array<string, string> './js/board/x.js' => './js/board/x.js?v=…'
     */
    public static function imports(string ...$folders): array
    {
        $imports = [];
        foreach ($folders as $folder) {
            foreach (glob('js/' . $folder . '/*.js') ?: [] as $module) {
                $imports['./' . $module] = './' . $module . '?v=' . filemtime($module);
            }
        }

        return $imports;
    }
}
