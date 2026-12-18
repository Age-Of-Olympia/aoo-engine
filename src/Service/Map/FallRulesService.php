<?php

namespace App\Service\Map;

use App\Service\AdminSettingsService;

/**
 * How much a fall hurts, set from the admin home (Chutes): damage per level
 * fallen, from which the faller takes off an Agility roll and its Endurance,
 * and the share of what is left that the one landed on takes instead of the
 * faller. With 40 a
 * level, an agile character drops one level almost unhurt, two levels hurt
 * badly, three rarely leave anyone standing, four kill.
 */
final class FallRulesService
{
    public const DAMAGE_PER_LEVEL = 'fall_damage_per_level';
    public const LANDED_ON = 'fall_landed_on_share';

    /** The values the game shipped with */
    public const DEFAULTS = [
        self::DAMAGE_PER_LEVEL => 40,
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

    public function set(string $name, int $value): void
    {
        $this->settings->set($name, (string) max(0, min(1000, $value)));
    }

    /** The damage of a fall of that many levels, before the faller's Agility roll and Endurance */
    public function damage(int $levels): int
    {
        return $this->get(self::DAMAGE_PER_LEVEL) * max(1, $levels);
    }
}
