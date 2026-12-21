<?php

namespace App\Board;

/** The new board's ES modules (js/board/), for a page's import map. */
final class BoardModules
{
    /**
     * Each module at its file's date, so a new version is never served from cache.
     *
     * @return array<string, string> './js/board/x.js' => './js/board/x.js?v=…'
     */
    public static function imports(): array
    {
        $imports = [];
        foreach (glob('js/board/*.js') ?: [] as $module) {
            $imports['./' . $module] = './' . $module . '?v=' . filemtime($module);
        }

        return $imports;
    }
}
