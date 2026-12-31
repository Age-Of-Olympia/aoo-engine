<?php

namespace App\Cooking;

use App\Factory\EntityManagerFactory;
use App\Service\AdminSettingsService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Everything cooking knows, as the pot reads it and admin › Cuisine saves it:
 * the ingredients, their kinds and their bases, the flavours, the rules, the dishes and
 * their kinds, the places where one cooks, and a few settings.
 *
 * @phpstan-type Ingredient array{id: int, name: string, label: string, kind: string, food: int, flavour: ?string, strength: int, base: ?string}
 * @phpstan-type Dish array{id: int, name: string, label: string, strength: int, food_needed: int}
 */
final class CookingCatalog
{
    public const MAX_INGREDIENTS = 'cooking_max_ingredients';
    public const MIXES_KEPT = 'cooking_mixes_kept';
    public const INTRO = 'cooking_intro';

    private Connection $db;
    private AdminSettingsService $settings;

    /** @var list<MixRule>|null */
    private ?array $rules = null;

    /** @var list<string>|null */
    private ?array $bases = null;

    public function __construct(?Connection $db = null, ?AdminSettingsService $settings = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->settings = $settings ?? new AdminSettingsService();
    }

    public function setting(string $name): int
    {
        return (int) $this->settings->get($name);
    }

    /** @return array<string, int|string> */
    public function settings(): array
    {
        return [
            self::MAX_INGREDIENTS => $this->setting(self::MAX_INGREDIENTS),
            self::MIXES_KEPT => $this->setting(self::MIXES_KEPT),
            self::INTRO => $this->intro(),
        ];
    }

    /** What the cook reads above the pot. */
    public function intro(): string
    {
        return $this->settings->get(self::INTRO);
    }

    /** @return list<MixRule> in the order they are tried */
    public function rules(): array
    {
        return $this->rules ??= array_map(static fn (array $row): MixRule => new MixRule(
            (string) $row['name'],
            self::split((string) $row['needs']),
            self::split((string) $row['refuses']),
            $row['flavours'] === null ? null : FlavourCount::from((string) $row['flavours']),
            (int) $row['at_least'],
            $row['dish_kind'] === null ? null : (string) $row['dish_kind'],
            StrengthSource::from((string) $row['strength_from']),
            (int) $row['strength'],
            (int) $row['perfect_chance'],
            (string) $row['note'],
        ), $this->db->fetchAllAssociative('SELECT * FROM cooking_rules ORDER BY position, name'));
    }

    /**
     * The dishes made for the base of the pot, else those that go with any.
     *
     * @param list<Ingredient> $pot
     * @return list<Dish> the weakest first
     */
    public function dishesFor(string $kind, string $flavour, array $pot): array
    {
        $base = $this->baseOf($pot);
        $rows = $this->db->fetchAllAssociative(
            "SELECT i.id, i.name, i.label, d.strength, d.food_needed, d.base FROM cooking_dishes d JOIN items i ON i.id = d.item_id
             WHERE d.kind = ? AND d.flavour = ? AND d.base IN (?, '') ORDER BY d.strength",
            [$kind, $flavour, $base]
        );
        $made = array_filter($rows, static fn (array $row): bool => $row['base'] === $base);

        return array_values(array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'label' => (string) $row['label'],
            'strength' => (int) $row['strength'], 'food_needed' => (int) $row['food_needed'],
        ], $made ?: $rows));
    }

    /**
     * Of the bases in the pot, the first of the list: meat before fruit, say.
     *
     * @param list<Ingredient> $pot
     */
    private function baseOf(array $pot): string
    {
        $present = array_column($pot, 'base');
        $this->bases ??= array_map(strval(...), $this->db->fetchFirstColumn('SELECT code FROM cooking_bases ORDER BY position, code'));

        return array_find($this->bases, static fn (string $base): bool => in_array($base, $present, true)) ?? '';
    }

    /**
     * The recipes found in the pot: their exact ingredients give their result,
     * before any rule is read.
     *
     * @param ?string $race only those this race knows; null: all
     * @return list<array{recipe: string, dish: Dish, count: int, ingredients: array<int, int>}> ingredients: item id => how many
     */
    public function cookedRecipes(?string $race = null): array
    {
        $recipes = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT r.id AS recipe_id, r.name AS recipe, i.id, i.name, i.label, rr.count AS made, g.item_id, g.count
             FROM craft_recipes r
             JOIN craft_recipes_results rr ON rr.id = (SELECT MIN(id) FROM craft_recipes_results WHERE recipe_id = r.id)
             JOIN items i ON i.id = rr.item_id
             JOIN craft_recipes_ingredients g ON g.recipe_id = r.id
             WHERE r.cooked = 1 AND (? IS NULL OR NOT EXISTS (SELECT 1 FROM race_recipes WHERE recipe_id = r.id)
                OR EXISTS (SELECT 1 FROM race_recipes x JOIN races ra ON ra.id = x.race_id WHERE x.recipe_id = r.id AND ra.name = ?))
             ORDER BY r.name, r.id',
            [$race, $race]
        ) as $row) {
            $recipes[(int) $row['recipe_id']] ??= [
                'recipe' => (string) $row['recipe'],
                'dish' => ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'label' => (string) ($row['label'] ?: $row['name']), 'strength' => 0, 'food_needed' => 0],
                'count' => max(1, (int) $row['made']),
                'ingredients' => [],
            ];
            $recipes[(int) $row['recipe_id']]['ingredients'][(int) $row['item_id']] = (int) $row['count'];
        }

        return array_values($recipes);
    }

    /** @return list<string> the cooked recipes nobody can find: too many ingredients, or one that does not go in the pot */
    public function impossibleRecipes(): array
    {
        $known = array_map('intval', $this->db->fetchFirstColumn('SELECT item_id FROM cooking_ingredients'));
        $most = $this->setting(self::MAX_INGREDIENTS);

        return array_values(array_map(
            static fn (array $recipe): string => $recipe['recipe'],
            array_filter($this->cookedRecipes(), static fn (array $recipe): bool => array_sum($recipe['ingredients']) > $most
                || array_diff(array_keys($recipe['ingredients']), $known) !== [])
        ));
    }

    /** @return array<string, string> flavour => what the cook reads about it */
    public function flavourHints(): array
    {
        return $this->db->fetchAllKeyValue('SELECT code, hint FROM cooking_flavours ORDER BY code');
    }

    /**
     * Any ingredients, carried or not, for the admin's test pot.
     *
     * @param list<string> $names item names, one entry per ingredient
     * @return list<Ingredient>
     */
    public function ingredientsNamed(array $names): array
    {
        $known = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT ci.*, i.name, i.label FROM cooking_ingredients ci JOIN items i ON i.id = ci.item_id WHERE i.name IN (?)',
            [$names],
            [ArrayParameterType::STRING]
        ) as $row) {
            $known[(string) $row['name']] = self::ingredient($row);
        }

        return array_map(static fn (string $name): array => $known[$name] ?? throw new InvalidArgumentException("« {$name} » n'est pas un ingrédient."), $names);
    }

    /**
     * @param array<string, mixed> $row
     * @return Ingredient
     */
    public static function ingredient(array $row): array
    {
        return [
            'id' => (int) $row['item_id'],
            'name' => (string) $row['name'],
            'label' => ucfirst((string) ($row['label'] ?: $row['name'])),
            'kind' => (string) $row['kind'],
            'food' => (int) $row['food'],
            'flavour' => $row['flavour'] === null ? null : (string) $row['flavour'],
            'strength' => (int) $row['strength'],
            'base' => $row['base'] === null ? null : (string) $row['base'],
        ];
    }

    /**
     * The lines of a list; those about an item or a building carry its name.
     *
     * @return list<array<string, scalar|null>>
     */
    public function lines(string $list): array
    {
        return $this->db->fetchAllAssociative(match ($list) {
            'cooking_ingredients' => 'SELECT l.*, i.name, i.label FROM cooking_ingredients l JOIN items i ON i.id = l.item_id
                LEFT JOIN cooking_ingredient_kinds k ON k.code = l.kind ORDER BY k.position, i.name',
            'cooking_dishes' => 'SELECT l.*, i.name, i.label FROM cooking_dishes l JOIN items i ON i.id = l.item_id
                LEFT JOIN cooking_dish_kinds k ON k.code = l.kind LEFT JOIN cooking_bases b ON b.code = l.base ORDER BY k.position, l.flavour, b.position, l.strength',
            'cooking_places' => 'SELECT l.*, r.name, r.label FROM cooking_places l JOIN races r ON r.id = l.race_id ORDER BY r.name',
            'cooking_flavours' => 'SELECT * FROM cooking_flavours ORDER BY code',
            'cooking_ingredient_kinds', 'cooking_bases', 'cooking_dish_kinds', 'cooking_rules' => "SELECT * FROM {$list} ORDER BY position",
            default => throw new InvalidArgumentException('Liste inconnue.'),
        });
    }

    /**
     * Mixes that would give nothing: a rule leads to a dish that does not exist.
     *
     * @return list<string>
     */
    public function missingDishes(): array
    {
        $existing = $this->db->fetchFirstColumn("SELECT DISTINCT CONCAT(kind, '/', flavour) FROM cooking_dishes WHERE base = ''");
        $missing = [];
        foreach ($this->rules() as $rule) {
            if ($rule->dishKind === null) {
                continue;
            }
            foreach ($rule->flavours === FlavourCount::One ? array_keys($this->flavourHints()) : [''] as $flavour) {
                if (!in_array($rule->dishKind . '/' . $flavour, $existing, true)) {
                    $missing[] = $rule->dishKind . ($flavour === '' ? ' sans vertu' : ' de vertu ' . $flavour);
                }
            }
        }

        return array_values(array_unique($missing));
    }

    /** @return list<string> */
    public static function split(string $kinds): array
    {
        return $kinds === '' ? [] : array_map(trim(...), explode(',', $kinds));
    }
}
