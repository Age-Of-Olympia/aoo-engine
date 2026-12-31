<?php

namespace App\Service;

use App\Cooking\Cookbook;
use App\Cooking\CookingCatalog;
use App\Cooking\CookingPlaces;
use App\Cooking\MixRule;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Classes\Item;
use Classes\Log;
use Classes\Player;
use Doctrine\DBAL\Connection;

/**
 * The cooking pot: a few ingredients on a fire give a dish, and the cook only
 * learns which one by trying. What each ingredient brings, how a mix becomes a
 * dish, the dishes and the fires are all data ({@see CookingCatalog}).
 *
 * @phpstan-import-type Ingredient from CookingCatalog
 * @phpstan-import-type Dish from CookingCatalog
 */
final class CookingService
{
    private const NOT_COOKABLE = 'Vous n\'avez pas ces ingrédients, ou ils ne se cuisinent pas.';
    private const NO_DISH = 'Ce mélange ne donne rien.';

    private const LOG_TYPE = 'craft';

    private Connection $db;
    private CookingCatalog $catalog;

    /** @var callable(int, int): int */
    private $random;

    public function __construct(?Connection $db = null, ?callable $random = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->catalog = new CookingCatalog($this->db);
        $this->random = $random ?? random_int(...);
    }

    public function mayCookAt(Player $player, int $fireId): bool
    {
        $coords = $player->getCoords();
        if ($coords === null || !Modules::on(Module::Cooking, (int) $player->id, (string) $coords->plan)) {
            return false;
        }

        return (new CookingPlaces($this->db))->isWithinReach($fireId, $coords);
    }

    /**
     * The ingredients the player carries.
     *
     * @return list<array{id: int, name: string, label: string, kind: string, food: int, flavour: ?string, strength: int, base: ?string, n: int, hint: string}>
     */
    public function carried(int $playerId): array
    {
        $carried = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT ci.*, i.name, i.label, pi.n, COALESCE(f.hint, k.hint) AS hint, k.strong_hint FROM cooking_ingredients ci
             JOIN items i ON i.id = ci.item_id
             JOIN cooking_ingredient_kinds k ON k.code = ci.kind
             LEFT JOIN cooking_flavours f ON f.code = ci.flavour
             JOIN players_items pi ON pi.item_id = i.id AND pi.player_id = ? AND pi.slot = ''
             WHERE pi.n > 0 ORDER BY k.position, i.name",
            [$playerId]
        ) as $row) {
            $strong = (int) $row['strength'] > 1 && $row['strong_hint'] !== '' ? ' (' . $row['strong_hint'] . ')' : '';
            $carried[] = CookingCatalog::ingredient($row) + ['n' => (int) $row['n'], 'hint' => $row['hint'] . $strong];
        }

        return $carried;
    }

    /**
     * What each ingredient does in the pot, to read under the item in the bag.
     *
     * @return array<int, string> by item id
     */
    public function hints(): array
    {
        return $this->db->fetchAllKeyValue(
            'SELECT ci.item_id, COALESCE(f.hint, k.hint) FROM cooking_ingredients ci
             JOIN cooking_ingredient_kinds k ON k.code = ci.kind LEFT JOIN cooking_flavours f ON f.code = ci.flavour'
        );
    }

    /**
     * @param array<int, int> $wanted item id => how many
     * @return list<Ingredient> one entry per ingredient; short of those not carried or not cookable
     */
    private function pot(int $playerId, array $wanted): array
    {
        $pot = [];
        foreach ($this->carried($playerId) as $ingredient) {
            $n = $wanted[$ingredient['id']] ?? 0;
            if ($n > 0 && $n <= $ingredient['n']) {
                array_push($pot, ...array_fill(0, $n, $ingredient));
            }
        }

        return $pot;
    }

    /**
     * The first rule this pot fits.
     *
     * @param list<Ingredient> $pot one entry per ingredient put in
     */
    public function ruleFor(array $pot): ?MixRule
    {
        return array_find($this->catalog->rules(), static fn (MixRule $rule): bool => $rule->fits($pot));
    }

    /**
     * What a pot gives: an exact recipe first, else what the rules say. Chance
     * may give the better dish instead.
     *
     * @param list<Ingredient> $pot
     * @param ?string $race the cook's: some recipes belong to one race; null: every recipe
     * @return array{by: string, dish: Dish, count: int, better: ?Dish, chance: int, note: string} by: the recipe or the rule that decided
     * @throws \InvalidArgumentException when it gives nothing
     */
    public function outcome(array $pot, ?string $race = null): array
    {
        $recipe = $this->recipeFor($pot, $race);
        if ($recipe !== null) {
            return ['by' => $recipe['recipe'], 'dish' => $recipe['dish'], 'count' => $recipe['count'], 'better' => null, 'chance' => 0, 'note' => ''];
        }
        $rule = $this->ruleFor($pot);
        if ($rule === null || $rule->dishKind === null) {
            throw new \InvalidArgumentException($rule === null ? self::NO_DISH : $rule->note);
        }
        $dishes = $this->catalog->dishesFor($rule->dishKind, $rule->flavourOf($pot), $pot);
        if ($dishes === []) {
            throw new \InvalidArgumentException(self::NO_DISH);
        }
        $reached = count(array_filter($dishes, static fn (array $dish): bool => $rule->reaches($dish, $pot)));
        // Every strength reaches the first dish of its kind
        $tier = max(0, $reached - 1);

        return ['by' => $rule->name, 'dish' => $dishes[$tier], 'count' => 1, 'better' => $dishes[$tier + 1] ?? null, 'chance' => $rule->perfectChance, 'note' => $rule->note];
    }

    private static function tooMany(int $most): string
    {
        return 'Mettez de un à ' . $most . ' ingrédients dans la marmite.';
    }

    /**
     * How high the pot reaches among the dishes of its kind.
     *
     * @param list<Ingredient> $pot
     */
    private function intensityOf(array $pot): string
    {
        $rule = $this->ruleFor($pot);
        $dishes = $rule?->dishKind === null ? [] : $this->catalog->dishesFor($rule->dishKind, $rule->flavourOf($pot), $pot);
        if ($rule === null || count($dishes) < 2) {
            return '';
        }
        $reached = count(array_filter($dishes, static fn (array $dish): bool => $rule->reaches($dish, $pot)));
        $next = $dishes[max(1, $reached)] ?? null;
        $isHungry = $next !== null && $next['strength'] <= $rule->strengthOf($pot) && $rule->lacksFoodFor($next, $pot);

        return match ($reached) {
            count($dishes) => 'L\'odeur emplit tout le camp !',
            0, 1 => 'L\'odeur est légère.',
            default => 'L\'odeur est forte.',
        } . ($isHungry ? ' Il manque de quoi nourrir.' : '');
    }

    /**
     * @param list<Ingredient> $pot
     * @return array{recipe: string, dish: Dish, count: int, ingredients: array<int, int>}|null
     */
    private function recipeFor(array $pot, ?string $race): ?array
    {
        $mix = array_count_values(array_column($pot, 'id'));

        // == : the same items in the same numbers, in any order
        return array_find($this->catalog->cookedRecipes($race), static fn (array $recipe): bool => $recipe['ingredients'] == $mix);
    }

    /**
     * Cook: the ingredients go, the dish lands in the bag (or at the feet of
     * a cook whose bag is full) and in the cookbook.
     *
     * @param array<int, int> $wanted item id => how many
     * @return array{item: int, name: string, label: string, perfect: bool, new: bool, dropped: bool, count: int, note: string}
     * @throws \InvalidArgumentException with what to tell the cook
     */
    public function cook(Player $player, int $fireId, array $wanted): array
    {
        if (!$this->mayCookAt($player, $fireId)) {
            throw new \InvalidArgumentException('Il faut être à côté d\'un feu de camp.');
        }
        $wanted = array_filter($wanted, static fn (int $n): bool => $n > 0);
        $count = array_sum($wanted);
        $most = $this->catalog->setting(CookingCatalog::MAX_INGREDIENTS);
        if ($count < 1 || $count > $most) {
            throw new \InvalidArgumentException(self::tooMany($most));
        }

        $pot = $this->pot((int) $player->id, $wanted);
        if (count($pot) !== $count) {
            throw new \InvalidArgumentException(self::NOT_COOKABLE);
        }
        $player->get_data();
        ['dish' => $dish, 'count' => $made, 'better' => $better, 'chance' => $chance, 'note' => $note] = $this->outcome($pot, (string) $player->data->race);
        $perfect = $better !== null && ($this->random)(1, 100) <= $chance;
        $dish = $perfect ? $better : $dish;

        $mix = array_count_values(array_column($pot, 'name'));

        [$dropped, $new] = $this->db->transactional(function (Connection $db) use ($player, $wanted, $mix, $dish, $made): array {
            $stacks = new ItemStackService($db);
            foreach ($wanted as $itemId => $n) {
                // Checked as it is taken: two clicks must not share the same meat
                if (!$stacks->take((int) $player->id, $itemId, $n)) {
                    throw new \InvalidArgumentException('Il vous manque un ingrédient.');
                }
            }

            return [GroundLootService::giveOrDrop($player, new Item($dish['id']), $made), (new Cookbook($db, $this->catalog))->write((int) $player->id, $dish['name'], $mix)];
        });

        Log::put($player, $player, $player->data->name . ' cuisine : ' . $dish['label'] . '.', self::LOG_TYPE);

        return ['item' => $dish['id'], 'name' => $dish['name'], 'label' => $dish['label'], 'perfect' => $perfect, 'new' => $new, 'dropped' => $dropped, 'count' => $made, 'note' => $note];
    }

    /**
     * What the nose says of a pot before cooking it: its tastes, and
     * whether they get along. The dish itself stays a surprise.
     *
     * @param array<int, int> $wanted item id => how many
     */
    public function smell(Player $player, array $wanted): string
    {
        $pot = $this->pot((int) $player->id, $wanted);
        if (count($pot) !== array_sum($wanted)) {
            return self::NOT_COOKABLE;
        }
        $most = $this->catalog->setting(CookingCatalog::MAX_INGREDIENTS);
        if (count($pot) > $most) {
            return self::tooMany($most);
        }
        $hints = $this->catalog->flavourHints();
        $tastes = array_map(static fn (string $flavour): string => lcfirst($hints[$flavour] ?? $flavour), MixRule::flavoursOf($pot));
        $smell = $tastes === [] ? 'Aucune vertu ne domine.' : (count($tastes) > 1 ? 'Vertus : ' : 'Vertu : ') . implode(', ', $tastes) . '.';

        $player->get_data();
        $isRecipe = $this->recipeFor($pot, (string) $player->data->race) !== null;

        return trim($smell . ' ' . ($isRecipe ? 'Ce mélange-là a quelque chose de particulier.' : trim($this->ruleFor($pot)?->note . ' ' . $this->intensityOf($pot))));
    }
}
