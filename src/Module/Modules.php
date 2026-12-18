<?php

namespace App\Module;

use App\Factory\EntityManagerFactory;

/**
 * Which modules are on, read from the `modules` table once per request.
 *
 * A module with no row is off. A row naming no module of the code is
 * ignored. Testers (`players`) get the module even while it is off, and so
 * does everyone on one of its plans (`plans`): a rule of the world can be
 * tried on a test plan or on one map first.
 */
final class Modules
{
    /** @var array<string, array{enabled: bool, players: list<int>, plans: list<string>}>|null */
    private static ?array $state = null;

    /** @var array<string, array{enabled: bool, players: list<int>, plans: list<string>}> test overrides */
    private static array $forced = [];

    /**
     * Is the module on for everyone, for this player as a tester, or on this
     * plan? Never while its parent is off there.
     */
    public static function on(Module $module, ?int $playerId = null, ?string $plan = null): bool
    {
        $parent = $module->parent();
        if ($parent !== null && !self::on($parent, null, $plan)) {
            return false;
        }
        $row = self::row($module);

        return $row['enabled']
            || ($playerId !== null && in_array($playerId, $row['players'], true))
            || ($plan !== null && in_array($plan, $row['plans'], true));
    }

    /** On for anyone or anywhere: an admin tool of the module shows as soon as it is used somewhere. */
    public static function used(Module $module): bool
    {
        $parent = $module->parent();
        if ($parent !== null && !self::used($parent)) {
            return false;
        }
        $row = self::row($module);

        return $row['enabled'] || $row['players'] !== [] || $row['plans'] !== [];
    }

    /** The module's own switch, whatever its parent's. */
    public static function isEnabled(Module $module): bool
    {
        return self::row($module)['enabled'];
    }

    /** @return list<int> the module's testers */
    public static function players(Module $module): array
    {
        return self::row($module)['players'];
    }

    /** @return list<string> the plans where the module is on for everyone */
    public static function plans(Module $module): array
    {
        return self::row($module)['plans'];
    }

    /**
     * The plans where at least one of the modules is on without being on
     * everywhere; null when one of them is on everywhere.
     *
     * @return list<string>|null
     */
    public static function onlyOnPlans(Module ...$modules): ?array
    {
        $plans = [];
        foreach ($modules as $module) {
            $where = self::onPlans($module);
            if ($where === null) {
                return null;
            }
            $plans = [...$plans, ...$where];
        }

        return array_values(array_unique($plans));
    }

    /**
     * Where the module is on for everyone: null everywhere, otherwise its
     * plans, within its parent's.
     *
     * @return list<string>|null
     */
    private static function onPlans(Module $module): ?array
    {
        $parent = $module->parent();
        $parentPlans = $parent === null ? null : self::onPlans($parent);
        $row = self::row($module);
        $own = $row['enabled'] ? null : $row['plans'];
        if ($own === null || $parentPlans === null) {
            return $own ?? $parentPlans;
        }

        return array_values(array_intersect($own, $parentPlans));
    }

    /**
     * @param list<int> $players
     * @param list<string> $plans
     */
    public static function save(Module $module, bool $enabled, array $players, array $plans = []): void
    {
        EntityManagerFactory::getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO modules (name, enabled, players, plans) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), players = VALUES(players), plans = VALUES(plans)',
            [$module->value, (int) $enabled, json_encode($players), json_encode($plans)]
        );
        self::$state = null;
    }

    /**
     * Plans typed by an admin ("demo_biomes, arcadia") → known slugs,
     * deduplicated.
     *
     * @return list<string>
     * @throws \InvalidArgumentException naming the first unknown plan
     */
    public static function parsePlans(string $input): array
    {
        $plans = array_values(array_unique(preg_split('/[\s,;]+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        foreach ($plans as $plan) {
            if (!plans()->exists($plan)) {
                throw new \InvalidArgumentException('Plan inconnu : ' . $plan . '.');
            }
        }

        return $plans;
    }

    /**
     * Matricules typed by an admin ("12, 40 7") → positive ids, deduplicated.
     *
     * @return list<int>
     */
    public static function parsePlayers(string $input): array
    {
        $ids = array_map('intval', preg_split('/[\s,;]+/', $input, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /**
     * Test helper: pin a module's state until reset().
     *
     * @param list<int> $players
     * @param list<string> $plans
     */
    public static function force(Module $module, bool $enabled, array $players = [], array $plans = []): void
    {
        self::$forced[$module->value] = ['enabled' => $enabled, 'players' => $players, 'plans' => $plans];
    }

    public static function reset(): void
    {
        self::$forced = [];
        self::$state = null;
    }

    /** @return array{enabled: bool, players: list<int>, plans: list<string>} */
    private static function row(Module $module): array
    {
        return self::$forced[$module->value]
            ?? self::state()[$module->value]
            ?? ['enabled' => false, 'players' => [], 'plans' => []];
    }

    /** @return array<string, array{enabled: bool, players: list<int>, plans: list<string>}> */
    private static function state(): array
    {
        if (self::$state !== null) {
            return self::$state;
        }

        self::$state = [];
        try {
            $rows = EntityManagerFactory::getEntityManager()->getConnection()
                // Every column: before the migration that adds `plans`, a row has none
                ->fetchAllAssociative('SELECT * FROM modules');
        } catch (\Throwable $e) {
            // A broken read turns every module off instead of failing the page
            error_log('[Modules] ' . $e->getMessage());
            return self::$state;
        }

        foreach ($rows as $row) {
            $players = json_decode((string) $row['players'], true);
            $plans = json_decode((string) ($row['plans'] ?? ''), true);
            self::$state[(string) $row['name']] = [
                'enabled' => (bool) $row['enabled'],
                'players' => is_array($players) ? array_map('intval', $players) : [],
                'plans' => is_array($plans) ? array_values(array_map('strval', $plans)) : [],
            ];
        }

        return self::$state;
    }
}
