<?php

namespace App\Monster;

use App\Service\AdminSettingsService;

/** The numbers every monster goes by, set in admin › Monstres. */
final class MonsterRules
{
    // What protects the players
    public const ATTACK_DELAY = 'monster_attack_delay_hours';
    public const MAX_ATTACKERS = 'monster_max_attackers';
    public const MAX_ATTACKS = 'monster_max_attacks';
    public const LIMIT_WINDOW = 'monster_limit_window_hours';
    public const HUNT_LENGTH = 'monster_hunt_hours';
    public const RESPITE = 'monster_respite_hours';
    public const LATE = 'monster_late_hours';
    public const KEPT_ACTIONS = 'monster_kept_actions';
    public const HIDDEN_FROM = 'monster_spawn_distance';

    // What they perceive
    public const SIGHT_MAX = 'monster_sight_max';
    public const SCENT = 'monster_scent_range';
    public const SIGN_ONE_IN = 'monster_sign_one_in';

    // How they judge a fight
    public const MISJUDGEMENT = 'monster_misjudgement_percent';
    public const ALLIES_RANGE = 'monster_allies_range';
    public const COMPANIONS_RANGE = 'monster_companions_range';
    public const RECOVERY_WEIGHT = 'monster_recovery_weight_percent';
    public const DAUNTING = 'monster_daunting_percent';
    public const HARD_HIT = 'monster_hard_hit_percent';

    // How they move
    public const SAFE_DISTANCE = 'monster_safe_distance';
    public const RUNS_ONE_IN = 'monster_runs_one_in';
    public const LIMPS_UNDER = 'monster_limps_under_percent';
    public const LIMP = 'monster_limp_divisor';
    public const STROLL = 'monster_stroll';
    public const STROLL_SHARE = 'monster_stroll_percent';
    public const PACK_SPREAD = 'monster_pack_spread';
    public const PROWL = 'monster_prowl_distance';
    public const FIRE_DISTANCE = 'monster_fire_distance';

    /** name => the least it may be: a divisor or a range of 0 would make no sense */
    public const LEAST = [
        self::ATTACK_DELAY => 0, self::MAX_ATTACKERS => 0, self::MAX_ATTACKS => 0, self::LIMIT_WINDOW => 1, self::HUNT_LENGTH => 1,
        self::RESPITE => 0, self::LATE => 0, self::KEPT_ACTIONS => 0, self::HIDDEN_FROM => 0,
        self::SIGHT_MAX => 1, self::SCENT => 1, self::SIGN_ONE_IN => 1,
        self::MISJUDGEMENT => 0, self::ALLIES_RANGE => 0, self::COMPANIONS_RANGE => 0, self::RECOVERY_WEIGHT => 0, self::DAUNTING => 0, self::HARD_HIT => 1,
        self::SAFE_DISTANCE => 1, self::RUNS_ONE_IN => 1, self::LIMPS_UNDER => 0, self::LIMP => 1, self::STROLL => 0, self::STROLL_SHARE => 0, self::PACK_SPREAD => 1, self::PROWL => 1, self::FIRE_DISTANCE => 1,
    ];

    private AdminSettingsService $settings;

    /** @var array<string, int>|null read at once: a reaction writes a lot, and each write would have them read again */
    private ?array $values = null;

    public function __construct(?AdminSettingsService $settings = null)
    {
        $this->settings = $settings ?? new AdminSettingsService();
    }

    public function get(string $name): int
    {
        if ($this->values === null) {
            foreach (array_keys(self::LEAST) as $known) {
                $value = $this->settings->get($known);
                $this->values[$known] = $value === '' ? throw new \RuntimeException("Réglage absent de admin_settings : {$known}.") : (int) $value;
            }
        }

        return $this->values[$name];
    }

    public function set(string $name, int $value): void
    {
        $this->settings->set($name, (string) max(self::LEAST[$name], $value));
        $this->values = null;
    }

    /** In seconds, for the settings written in hours. */
    public function seconds(string $name): int
    {
        return $this->get($name) * 3600;
    }
}
