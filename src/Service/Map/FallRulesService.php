<?php

namespace App\Service\Map;

use App\Service\AdminSettingsService;

/**
 * How much a fall hurts, set from the admin home (Chutes): a share of the
 * faller's max PV by number of levels fallen, the last value for any
 * deeper fall, and the share of that damage the one landed on takes. Every
 * value is a percentage; 100 or more kills.
 */
final class FallRulesService
{
    public const LEVEL_1 = 'fall_damage_1';
    public const LEVEL_2 = 'fall_damage_2';
    public const LEVEL_3 = 'fall_damage_3';
    public const LEVEL_4 = 'fall_damage_4';
    public const LANDED_ON = 'fall_landed_on_share';

    /** The values the game shipped with */
    public const DEFAULTS = [
        self::LEVEL_1 => 10,
        self::LEVEL_2 => 30,
        self::LEVEL_3 => 60,
        self::LEVEL_4 => 100,
        self::LANDED_ON => 50,
    ];

    private AdminSettingsService $settings;

    public function __construct(?AdminSettingsService $settings = null)
    {
        $this->settings = $settings ?? new AdminSettingsService();
    }

    public function get(string $name): int
    {
        return (int) $this->settings->get($name, (string) self::DEFAULTS[$name]);
    }

    public function set(string $name, int $percent): void
    {
        $this->settings->set($name, (string) max(0, min(1000, $percent)));
    }

    /** The damage of a fall of that many levels, in % of max PV */
    public function damagePct(int $levels): int
    {
        return $this->get([self::LEVEL_1, self::LEVEL_2, self::LEVEL_3, self::LEVEL_4][max(1, min(4, $levels)) - 1]);
    }
}
