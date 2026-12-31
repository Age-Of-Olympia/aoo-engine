<?php

namespace Tests\Various;

use App\Cooking\Cookbook;
use App\Cooking\CookingCatalog;
use App\Cooking\CookingEditor;
use App\Entity\Recipe;
use App\Module\Module;
use App\Module\Modules;
use App\Service\BuildingService;
use App\Service\CookingService;
use App\Service\RecipeService;
use Classes\Player;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Player\Mock\LegacyPlayerFixtureTestCase;
use Tests\Support\BundleFixtures;

class CookingServiceTest extends LegacyPlayerFixtureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        BundleFixtures::load('cooking');
    }

    /** @return array<string, array{0: list<string>, 1: array{0: ?string, 1: string, 2: int}}> */
    public static function pots(): array
    {
        return [
            'meat alone' => [['meat', 'meat'], ['plat', '', 4]],
            'one flavour' => [['meat', 'mint', 'mint', 'salt'], ['plat', 'adresse', 3]],
            'two flavours cancel' => [['meat', 'mint', 'poppy'], ['plat', '', 2]],
            'an elixir' => [['mint', 'heart'], ['elixir', 'adresse', 4]],
            'a monster part spoils the meat' => [['meat', 'heart'], ['rate', '', 0]],
            'two plants alone' => [['mint', 'mint', 'mint'], ['plat', 'adresse', 1]],
            'one plant alone' => [['mint'], ['plat', '', 0]],
            'one plant and much salt' => [['mint', 'salt', 'salt'], ['plat', '', 0]],
            'salted plants' => [['mint', 'mint', 'salt'], ['plat', 'adresse', 1]],
            'salt alone' => [['salt'], [null, '', 0]],
            'a monster part alone' => [['heart'], ['rate', '', 0]],
            'an elixir of two flavours' => [['mint', 'poppy', 'heart'], ['rate', '', 0]],
        ];
    }

    /**
     * @param list<string> $pot
     * @param array{0: ?string, 1: string, 2: int} $expected kind, flavour, strength
     */
    #[DataProvider('pots')]
    public function testTheMixDecidesTheDish(array $pot, array $expected): void
    {
        $shelf = ['meat' => ['aliment', 2, null, 0], 'mint' => ['plante', 0, 'adresse', 1], 'poppy' => ['plante', 0, 'cuirasse', 1],
            'salt' => ['epice', 1, null, 1], 'heart' => ['monstre', 0, null, 3]];
        $ingredients = array_map(static fn (string $name): array => ['id' => 0, 'name' => $name, 'label' => $name,
            'kind' => $shelf[$name][0], 'food' => $shelf[$name][1], 'flavour' => $shelf[$name][2], 'strength' => $shelf[$name][3], 'base' => null], $pot);

        $rule = (new CookingService($this->link))->ruleFor($ingredients);

        $this->assertSame($expected, [$rule?->dishKind, $rule?->flavourOf($ingredients), $rule?->strengthOf($ingredients)]);
    }

    public function testCookingTakesTheIngredientsAndFillsTheCookbook(): void
    {
        $meat = (int) $this->link->fetchOne("SELECT id FROM items WHERE name = 'test_viande'");
        Modules::force(Module::Cooking, true);
        $cook = $this->createRealPlayer('GmCuistot');
        $here = $cook->getCoords();
        $fire = (new BuildingService())->place('feu_test', (object) ['x' => $here->x + 1, 'y' => $here->y, 'z' => $here->z, 'plan' => $here->plan], null, '');
        $this->createdPlayerIds[] = $fire;
        $this->link->insert('players_items', ['player_id' => $cook->id, 'item_id' => $meat, 'n' => 3]);
        $kitchen = new CookingService($this->link, static fn (int $min, int $max): int => $max);

        $dish = $kitchen->cook(new Player($cook->id), $fire, [$meat => 2]);

        $this->assertSame(['test_ragout', true, false], [$dish['name'], $dish['new'], $dish['perfect']]);
        $this->assertSame(1, (int) $this->link->fetchOne('SELECT n FROM players_items WHERE player_id = ? AND item_id = ?', [$cook->id, $meat]));
        $this->assertSame(1, (int) $this->link->fetchOne('SELECT n FROM players_items WHERE player_id = ? AND item_id = ?', [$cook->id, $dish['item']]));
        $this->assertSame(['Ragoût'], array_column((new Cookbook($this->link))->pages($cook), 'title'));

        $this->expectExceptionMessage('Vous n\'avez pas ces ingrédients');
        $kitchen->cook(new Player($cook->id), $fire, [$meat => 2]);
    }

    public function testAStrongDishAlsoNeedsFood(): void
    {
        $catalog = new CookingCatalog($this->link);
        $kitchen = new CookingService($this->link);
        $gives = static fn (string ...$pot): string => $kitchen->outcome($catalog->ingredientsNamed(array_values($pot)))['dish']['name'];

        $this->assertSame('test_plat_adresse_1', $gives('test_coco', 'test_menthe', 'test_menthe', 'test_menthe'));
        $this->assertSame('test_plat_adresse_3', $gives('test_viande', 'test_menthe', 'test_menthe', 'test_menthe'));
        // Plants alone have their strength from the rule: nobody asks them to feed
        $strength = $this->link->fetchOne("SELECT strength FROM cooking_rules WHERE name = 'Plantes seules'");
        $this->link->update('cooking_rules', ['strength' => 3], ['name' => 'Plantes seules']);
        try {
            $alone = (new CookingService($this->link))->outcome($catalog->ingredientsNamed(['test_menthe', 'test_menthe']));
            $this->assertSame('test_plat_adresse_3', $alone['dish']['name']);
        } finally {
            $this->link->update('cooking_rules', ['strength' => $strength], ['name' => 'Plantes seules']);
        }

        $cook = $this->createRealPlayer('GmCuistot');
        $ids = $this->link->fetchAllKeyValue("SELECT name, id FROM items WHERE name IN ('test_coco', 'test_menthe', 'test_viande')");
        foreach ($ids as $id) {
            $this->link->insert('players_items', ['player_id' => $cook->id, 'item_id' => $id, 'n' => 3]);
        }
        $this->assertStringContainsString('Il manque de quoi nourrir.', $kitchen->smell($cook, [$ids['test_coco'] => 1, $ids['test_menthe'] => 3]));
        $this->assertStringNotContainsString('Il manque', $kitchen->smell($cook, [$ids['test_viande'] => 1, $ids['test_menthe'] => 3]));
        $this->assertStringNotContainsString('Il manque', $kitchen->smell($cook, [$ids['test_coco'] => 1, $ids['test_menthe'] => 1]));
    }

    public function testTheBaseOfThePotNamesThePlainDish(): void
    {
        $catalog = new CookingCatalog($this->link);
        $kitchen = new CookingService($this->link);
        $gives = static fn (string ...$pot): string => $kitchen->outcome($catalog->ingredientsNamed(array_values($pot)))['dish']['name'];

        $this->assertSame('test_fruits', $gives('test_coco'));
        $this->assertSame('test_compote', $gives('test_coco', 'test_coco', 'test_coco', 'test_coco'));
        $this->assertSame('test_poelee', $gives('test_viande', 'test_coco'), 'meat comes before fruit, and has no dish of its own here');
        $this->assertSame('test_plat_adresse_1', $gives('test_coco', 'test_menthe'), 'a flavoured dish goes with any base');
        $this->assertSame('test_poelee', $gives('test_menthe'), 'no base at all');
    }

    public function testABaseStillInUseCannotGo(): void
    {
        $this->expectExceptionMessage('Une liste utilise des codes qui n\'existent pas : viande, fruit');
        (new CookingEditor($this->link))->saveList('cooking_bases', []);
    }

    public function testAnExactRecipeGoesBeforeTheRulesAndLeavesTheCraftScreen(): void
    {
        [$coco, $mint] = array_map(fn (string $name): int => (int) $this->link->fetchOne('SELECT MIN(id) FROM items WHERE name = ?', [$name]), ['test_coco', 'test_menthe']);
        $potion = (int) $this->link->fetchOne("SELECT MIN(id) FROM items WHERE name = 'test_festin'");
        $this->link->insert('craft_recipes', ['name' => 'potion_test', 'cooked' => 1]);
        $recipeId = (int) $this->link->lastInsertId();
        try {
            foreach ([$coco => 1, $mint => 2] as $itemId => $count) {
                $this->link->insert('craft_recipes_ingredients', ['recipe_id' => $recipeId, 'item_id' => $itemId, 'count' => $count]);
            }
            $this->link->insert('craft_recipes_results', ['recipe_id' => $recipeId, 'item_id' => $potion, 'count' => 2]);
            $kitchen = new CookingService($this->link);
            $catalog = new CookingCatalog($this->link);

            $exact = $kitchen->outcome($catalog->ingredientsNamed(['test_menthe', 'test_coco', 'test_menthe']));
            $this->assertSame(['potion_test', $potion, 2], [$exact['by'], $exact['dish']['id'], $exact['count']]);
            $this->assertSame('Plat à effet', $kitchen->outcome($catalog->ingredientsNamed(['test_menthe', 'test_coco']))['by'], 'one less is another mix');
            $this->assertNotContains('potion_test', $catalog->impossibleRecipes());

            $cook = $this->createRealPlayer('GmCuistot');
            $names = static fn (): array => array_map(static fn (Recipe $recipe): ?string => $recipe->getName(), (new RecipeService())->getRecipes($cook));
            Modules::force(Module::Cooking, false);
            $this->assertContains('potion_test', $names(), 'without the module it is crafted as before');
            Modules::force(Module::Cooking, true);
            $this->assertNotContains('potion_test', $names());

            // A recipe of another race is not found
            $other = (int) $this->link->fetchOne("SELECT id FROM races WHERE kind = 'character' AND name <> ? LIMIT 1", [$cook->data->race]);
            $this->link->insert('race_recipes', ['race_id' => $other, 'recipe_id' => $recipeId]);
            $this->assertSame('Plat à effet', $kitchen->outcome($catalog->ingredientsNamed(['test_menthe', 'test_coco', 'test_menthe']), $cook->data->race)['by']);
        } finally {
            foreach (['craft_recipes_ingredients', 'craft_recipes_results', 'race_recipes'] as $table) {
                $this->link->delete($table, ['recipe_id' => $recipeId]);
            }
            $this->link->delete('craft_recipes', ['id' => $recipeId]);
        }
    }

    public function testARuleChangedByTheAdminChangesTheDish(): void
    {
        $catalog = new CookingCatalog($this->link);
        $rules = $catalog->lines('cooking_rules');
        $spoiled = [['id' => 0, 'name' => '', 'label' => '', 'kind' => 'monstre', 'food' => 0, 'flavour' => null, 'strength' => 1, 'base' => null],
            ['id' => 0, 'name' => '', 'label' => '', 'kind' => 'aliment', 'food' => 2, 'flavour' => null, 'strength' => 0, 'base' => null]];
        $this->assertSame('rate', (new CookingService($this->link))->ruleFor($spoiled)?->dishKind);

        $lines = array_map(static fn (array $rule): array => array_map(strval(...), $rule), $rules);
        foreach ($lines as &$line) {
            $line['dish_kind'] = $line['name'] === 'Viande gâchée' ? 'plat' : $line['dish_kind'];
        }
        unset($line);
        (new CookingEditor($this->link))->saveList('cooking_rules', $lines);
        try {
            $this->assertSame('plat', (new CookingService($this->link))->ruleFor($spoiled)->dishKind);
        } finally {
            (new CookingEditor($this->link))->saveList('cooking_rules', array_map(static fn (array $rule): array => array_map(strval(...), $rule), $rules));
        }
        $this->assertEquals($rules, $catalog->lines('cooking_rules'));
    }

    public function testAFlavourStillInUseCannotGo(): void
    {
        $catalog = new CookingCatalog($this->link);
        $before = $catalog->flavourHints();
        try {
            (new CookingEditor($this->link))->saveList('cooking_flavours', []);
            $this->fail('A flavour in use was removed.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Une liste utilise des codes qui n\'existent pas', $e->getMessage());
        }
        $this->assertSame($before, $catalog->flavourHints());
    }

    public function testEveryMixHasItsDish(): void
    {
        $this->assertSame([], (new CookingCatalog($this->link))->missingDishes());
    }

    protected function tearDown(): void
    {
        Modules::reset();
        parent::tearDown();
    }
}
