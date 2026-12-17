<?php

namespace App\Service;

use App\Module\Module;
use App\Module\Modules;
use RuntimeException;

/**
 * The language the game is written in: a global option of the admin
 * dashboard (admin_settings, key `game_language`). Pages declare it as
 * their `lang`.
 */
class GameLanguageService
{
    public const SETTING = 'game_language';
    public const DEFAULT = 'fr';

    /** Languages offered: code (as in <html lang>) => label shown on the dashboard */
    public const LANGUAGES = [
        'fr' => 'Français',
    ];

    /** Read once per request: it does not change while a page renders */
    private static ?string $currentCache = null;

    public function current(): string
    {
        if (self::$currentCache === null) {
            $value = (new AdminSettingsService())->get(self::SETTING, self::DEFAULT);
            self::$currentCache = isset(self::LANGUAGES[$value]) ? $value : self::DEFAULT;
        }

        return self::$currentCache;
    }

    /** The attributes of <html>; js/modal.js applies French spacing where it finds its mark. */
    public function htmlAttributes(?int $playerId = null): string
    {
        $language = $this->current();
        $spacing = $language === 'fr' && Modules::on(Module::FrenchSpacing, $playerId) ? ' data-french-spacing' : '';

        return 'lang="' . $language . '"' . $spacing;
    }

    public function set(string $language): void
    {
        if (!isset(self::LANGUAGES[$language])) {
            throw new RuntimeException('Langue inconnue.');
        }

        (new AdminSettingsService())->set(self::SETTING, $language);
        self::$currentCache = $language;
    }
}
