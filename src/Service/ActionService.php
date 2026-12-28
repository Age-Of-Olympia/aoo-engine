<?php

namespace App\Service;

use App\Database\QueryCache;
use App\Database\QueryCounter;
use App\Entity\Action;
use App\Factory\EntityManagerFactory;
use App\Service\Action\ActionTypeRegistry;
use Doctrine\DBAL\ArrayParameterType;
use App\Interface\ActionInterface;

class ActionService
{
    private $entityManager;

    /**
     * Actions already read in this request, by name (null = no such action).
     * A card lists a dozen actions and asks for each more than once; any
     * write since the read may have changed one, so the map is dropped then.
     *
     * @var array<string, ?Action>
     */
    private static array $byName = [];
    private static int $readAtWrites = -1;
    /** What an Action is read from */
    private const TABLES = ['actions', 'action_conditions', 'action_condition_preconditions', 'action_outcomes', 'outcome_instructions'];

    public function __construct()
    {
        // Fetch the entity manager from your custom factory
        $this->entityManager = EntityManagerFactory::getEntityManager();
    }

    /** The action named so, or null. */
    public function getActionByName(string $name): ?Action
    {
        $this->forgetIfWritten();
        // Detached by an EntityManager::clear(): read again
        if (isset(self::$byName[$name]) && !$this->entityManager->contains(self::$byName[$name])) {
            self::$byName = [];
        }
        if (!array_key_exists($name, self::$byName)) {
            self::$byName[$name] = $this->entityManager->getRepository(Action::class)->findOneBy(['name' => $name]);
        }

        return self::$byName[$name];
    }

    /**
     * Reads these actions in one query, with their outcomes and conditions,
     * for the next getActionByName() calls.
     *
     * @param list<string> $names
     */
    public function preload(array $names): void
    {
        $this->forgetIfWritten();
        $missing = array_values(array_diff($names, array_keys(self::$byName)));
        if ($missing === []) {
            return;
        }

        $actions = $this->entityManager->createQuery(
            'SELECT a, o, c FROM ' . Action::class . ' a LEFT JOIN a.outcomes o LEFT JOIN a.actionConditions c WHERE a.name IN (:names)'
        )->setParameter('names', $missing)->getResult();

        foreach ($missing as $name) {
            self::$byName[$name] = null;
        }
        foreach ($actions as $action) {
            self::$byName[$action->getName()] = $action;
        }
    }

    private function forgetIfWritten(): void
    {
        $writes = QueryCounter::writesTo(...self::TABLES);
        if (self::$readAtWrites !== $writes) {
            self::$byName = [];
            self::$readAtWrites = $writes;
        }
    }

    public function getCostsArray(?string $actionName, ?ActionInterface $action, ?\App\Interface\ActorInterface $actor = null) : array {
        return array_map(
            fn(array $part) => $part['text'],
            $this->getCostParts($actionName, $action, $actor)
        );
    }

    /**
     * The action's cost, derived from its RequiresTraitValue condition — the
     * same parameters the executor actually charges, so the display can never
     * drift from the real cost. Each entry is ['trait' => carac key,
     * 'text' => label], e.g. ['trait' => 'pm', 'text' => '10 PM'].
     *
     * Mirrors the parameter shapes of RequiresTraitValueCondition:
     * - numeric ({"pm":10}): flat cost
     * - "remaining" ({"remaining":"a"}): spends everything left
     * - "imposture" ({"imposture":[pm,mvt]}): base scaled by the actor's
     *   imposture stacks + 1, shown as a multiplier; such parts carry
     *   'effect' => 'imposture' so HTML renderers can show the effect icon;
     *   given the actor, the amount it pays now instead
     * - passive-reduced ({"pm":[["maitre_lame",11],["none",15]]}): the base
     *   cost, or given the actor, the cost its passives select
     *
     * @return array<int, array{trait: string, text: string, effect?: string}>
     */
    public function getCostParts(?string $actionName, ?ActionInterface $action, ?\App\Interface\ActorInterface $actor = null) : array {
        if (!isset($action)) {
            $action = $this->getActionByName($actionName);
        }
        foreach ($action->getConditions() as $condition) {
            if ($condition->getConditionType() != 'RequiresTraitValue') {
                continue;
            }
            $parts = array();
            foreach ($condition->getParameters() as $key => $value) {
                if ($key == "energie") {
                    continue;
                }
                if ($key == "remaining" && isset(CARACS[$value])) {
                    $parts[] = ['trait' => $value, 'text' => 'Toutes les ' . CARACS[$value] . ' restantes'];
                } elseif ($key == "imposture" && is_array($value) && $actor !== null) {
                    // Same rounding as RequiresTraitValueCondition charges.
                    $multiplier = (new EffectService())->costMultiplier($actor->getEffects());
                    $parts[] = ['trait' => 'pm', 'text' => (int) floor($value[0] * $multiplier) . ' PM'];
                    $parts[] = ['trait' => 'mvt', 'text' => (int) floor($value[1] * $multiplier) . ' Mvt'];
                } elseif ($key == "imposture" && is_array($value)) {
                    $parts[] = ['trait' => 'pm', 'text' => $this->formatMultiplier($value[0]) . 'x(+1) PM', 'effect' => 'imposture'];
                    $parts[] = ['trait' => 'mvt', 'text' => $this->formatMultiplier($value[1]) . 'x(+1) Mvt', 'effect' => 'imposture'];
                } elseif (is_numeric($value) && isset(CARACS[$key])) {
                    $parts[] = ['trait' => $key, 'text' => $value . ' ' . CARACS[$key]];
                } elseif (is_array($value) && isset(CARACS[$key]) && $actor !== null) {
                    // Passive-reduced cost: what this actor pays, as the condition charges it.
                    $cost = (new \App\Action\Condition\RequiresTraitValueCondition())->costForActorPassive($actor, $value);
                    $parts[] = ['trait' => $key, 'text' => $cost . ' ' . CARACS[$key]];
                } elseif (is_array($value) && isset(CARACS[$key])) {
                    // Passive-reduced cost [[passive, cost], ..., ["none", cost]]: show the base cost.
                    foreach ($value as $option) {
                        if (($option[0] ?? null) === 'none') {
                            $parts[] = ['trait' => $key, 'text' => $option[1] . ' ' . CARACS[$key]];
                        }
                    }
                }
            }
            return $parts;
        }
        return array();
    }

    /**
     * "2" for 2, "1/2" for 0.5 — matches how the imposture-scaled stealth
     * costs have always been shown to players.
     */
    private function formatMultiplier(float $value): string
    {
        if ($value > 0 && $value < 1) {
            return '1/' . (int) round(1 / $value);
        }

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    public function getPrice($level) : int
        {

        switch ($level) {
            case 1:
                return 50;
            case 2:
                return 100;
            case 3:
                return 200;
            case 4:
                return 300;
            case 5:
                return 300;
            default:
                return 50;
        }
    }

    public function getActionsByCategory(string $category): array
    {
        $query = $this->entityManager->createQuery(
        'SELECT a FROM App\Entity\Action a
         WHERE a.category LIKE :cat
         ORDER BY a.level ASC, a.name ASC'
        )
        ->setParameter('cat', $category . '%');

        return $query->getResult();
    }

    /**
     * Every action name the game knows, for admin pickers/autocomplete:
     * the configured actions (with their type as label) plus the legacy
     * names that only exist as granted rows or race-list entries, sans
     * ligne dans `actions`.
     *
     * Merged in PHP: the four tables carry mixed collations, a SQL UNION
     * on them throws.
     *
     * @return array<string, string> name => type label ('' when unknown)
     */
    public function getKnownActionNames(): array
    {
        $connection = $this->entityManager->getConnection();

        $names = [];
        foreach ($connection->fetchAllAssociative('SELECT name, type FROM actions') as $row) {
            $names[$row['name']] = (string) $row['type'];
        }

        $legacySources = [
            'SELECT DISTINCT name FROM players_actions',
            'SELECT DISTINCT name FROM race_starter_actions',
            'SELECT DISTINCT name FROM race_spells',
        ];
        foreach ($legacySources as $sql) {
            foreach ($connection->fetchFirstColumn($sql) as $name) {
                $names[$name] ??= '';
            }
        }

        ksort($names);

        return $names;
    }

    /**
     * Tree data of the whole catalog in one query: name => category + level + innate.
     * @return array<string, array{category: ?string, level: int, innate?: bool}>
     */
    /**
     * The learned combat skills an item may carry, name => display name.
     *
     * The same classes PlayerActionsService marks as `type = 'sort'` when a
     * player learns one — so an item grants exactly what a war school could
     * teach, and nothing else (no `attaquer`, no `fouiller`).
     *
     * @return array<string, string>
     */
    public function getCastableSpellNames(): array
    {
        $types = new ActionTypeRegistry();
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT name, display_name FROM actions WHERE type IN (?) ORDER BY name ASC',
            [array_merge($types->withDescendants('technique'), $types->withDescendants('buff'))],
            [ArrayParameterType::STRING]
        );

        $names = [];
        foreach ($rows as $row) {
            $names[$row['name']] = (string) ($row['display_name'] ?: $row['name']);
        }

        return $names;
    }

    /**
     * Every action as name => display name.
     *
     * @return array<string, string>
     */
    public function getAllNames(): array
    {
        $rows = $this->entityManager->createQuery(
            'SELECT a.name, a.displayName FROM App\Entity\Action a'
        )->getArrayResult();

        $names = [];
        foreach ($rows as $row) {
            $names[$row['name']] = (string) ($row['displayName'] ?: $row['name']);
        }

        return $names;
    }

    public function getCatalogMeta(): array
    {
        $rows = QueryCache::remember(['actions'], 'actions:catalog', fn (): array => $this->entityManager->createQuery(
            'SELECT a.name, a.category, a.level, a.innate FROM App\Entity\Action a'
        )->getArrayResult());

        $meta = [];
        foreach ($rows as $row) {
            $meta[$row['name']] = ['category' => $row['category'], 'level' => (int) $row['level'], 'innate' => (bool) $row['innate']];
        }

        return $meta;
    }

    /** @var list<string>|null read once per request */
    private static ?array $innateNames = null;

    /**
     * Actions every character knows without a players_actions row.
     *
     * @return list<string>
     */
    public function innateNames(): array
    {
        self::$innateNames ??= array_map('strval', array_keys(array_filter(
            $this->getCatalogMeta(),
            static fn (array $action): bool => $action['innate']
        )));

        return self::$innateNames;
    }

    public static function clearInnateCache(): void
    {
        self::$innateNames = null;
    }
}
