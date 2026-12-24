<?php

namespace App\ReadModel;

use App\Entity\Recipe;
use App\Service\RecipeService;
use Classes\Item;

/** What a character can make, and from what. */
final class Crafting
{
    public const ADVANCED_NOTICE = 'Pour fabriquer une recette avancée, il faut être à côté d\'un atelier ouvert.';

    /**
     * The items one carries that some recipe one knows uses: the crafting's first screen.
     *
     * @return array<int|string, object> Item::get_item_list's rows
     */
    public static function ingredients(object $player): array
    {
        $used = [];
        foreach ((new RecipeService())->getRecipes($player) as $recipe) {
            foreach ($recipe->GetRecipeIngredients() as $ingredient) {
                $used[$ingredient->GetItem()->GetId()] = true;
            }
        }

        return array_filter(Item::get_item_list($player->id), static fn (object $item): bool => !empty($used[$item->id]));
    }

    /**
     * What an item makes, and how it is made itself: the item (and its
     * sheet), its own recipe when the player's race knows one (its
     * ingredients, notes, cost, prices), and the recipes it is an
     * ingredient of, each ingredient coloured by what one carries (green
     * enough, orange some, red none) and its state: ready to make, ready
     * but away from its workshop, or missing ingredients.
     *
     * @return array<string, mixed>
     */
    public static function recipes(object $player, int $itemId): array
    {
        $recipeService = new RecipeService();
        $legacy = new Item($itemId, false);
        $legacy->get_data();
        $item = ['id' => (int) $legacy->id, 'name' => (string) $legacy->data->name, 'img' => (string) $legacy->data->img, 'data' => $legacy->data];

        $own = null;
        $ownList = $recipeService->getRecipes($player, fromItemId: null, forItemId: $item['id']);
        if (count($ownList)) {
            $own = [
                'ingredients' => array_map(static fn ($ingredient): array => self::ingredient($ingredient), $ownList[0]->getRecipeIngredients()->toArray()),
                'notes' => self::recipeNotes($ownList[0], $recipeService),
                'cost' => $ownList[0]->get_cost(),
                'resale' => floor($legacy->data->price * 2 / 3),
                'price' => $legacy->data->price,
            ];
        }

        // What one carries, by catalogue item: an exemplar counts for one, the gold line by its catalogue id
        $carried = [];
        foreach (Item::get_item_list($player->id) as $playerItem) {
            $catalogId = $playerItem->item_id ?? $playerItem->id;
            $carried[$catalogId] = ($carried[$catalogId] ?? 0) + (int) $playerItem->n;
        }

        $recipes = [];
        foreach ($recipeService->getRecipes($player, fromItemId: $item['id']) as $recipe) {
            $recipes[] = self::recipe($recipe, $recipeService, $player, $carried);
        }

        return ['item' => $item, 'own' => $own, 'recipes' => $recipes];
    }

    /**
     * @param array<int, int> $carried
     * @return array<string, mixed>
     */
    private static function recipe(Recipe $recipe, RecipeService $recipeService, object $player, array $carried): array
    {
        $result = self::itemReadModel($recipe->getRecipeResults()[0]->GetItem());
        $ingredients = [];
        $complete = true;
        // Searchable text: the result and every ingredient, by name
        $filterText = $result->data->name;
        foreach ($recipe->GetRecipeIngredients() as $ingredient) {
            $row = self::ingredient($ingredient);
            $has = $carried[$row['id']] ?? null;
            $row['tone'] = $has === null ? 'red' : ($has >= $row['count'] ? 'green' : 'orange');
            $complete = $complete && $row['tone'] === 'green';
            $filterText .= ' ' . $row['name'];
            $ingredients[] = $row;
        }
        /* Advanced level: the recipe names its workshop. The server decides
         * again at craft time (TryCraftRecipe): this only spares a click
         * that would be refused */
        $workshop = '';
        $workshopReady = $recipeService->workshopReached($recipe, $player, $workshop);

        return [
            'id' => (int) $recipe->getId(),
            'name' => (string) $recipe->GetName(),
            'result' => ['id' => $result->id, 'name' => (string) $result->data->name, 'mini' => $result->data->mini, 'type' => (string) ($result->data->type ?? ''), 'data' => $result->data],
            'notes' => self::recipeNotes($recipe, $recipeService),
            'ingredients' => $ingredients,
            'filterText' => $filterText,
            'state' => !$complete ? 'missing' : ($workshopReady ? 'ready' : 'workshop'),
            'workshop' => $workshop,
        ];
    }

    /** @return array{id: int, name: string, mini: string, count: int, data: object} */
    private static function ingredient(object $ingredient): array
    {
        $item = self::itemReadModel($ingredient->GetItem());

        return ['id' => $item->id, 'name' => (string) $item->data->name, 'mini' => $item->data->mini, 'count' => (int) $ingredient->getCount(), 'data' => $item->data];
    }

    /**
     * Batch size when not 1, and the workshop, shown whatever the ingredients carried.
     *
     * @return array{batch: ?int, workshop: ?string}
     */
    private static function recipeNotes(Recipe $recipe, RecipeService $recipeService): array
    {
        $count = $recipe->getRecipeResults()[0]->getCount();

        return ['batch' => $count !== 1 ? (int) $count : null, 'workshop' => $recipeService->workshopLabel($recipe)];
    }

    /** @param array{batch: ?int, workshop: ?string} $notes */
    public static function notes(array $notes): string
    {
        return ($notes['batch'] !== null ? '<small>Lot de ' . $notes['batch'] . '</small><br />' : '')
            . ($notes['workshop'] !== null ? '<small>À fabriquer près de : ' . htmlspecialchars($notes['workshop']) . '</small><br />' : '');
    }

    /**
     * Read model d'un objet pour l'artisanat, via la passerelle
     * Item::get_data() — un objet dont les stats sont en base
     * (stats_in_db, ex. les constructibles créés sans fichier JSON) est
     * servi comme les autres ; le repli JSON hérité reste couvert par
     * get_data() elle-même.
     */
    private static function itemReadModel(object $item): object
    {
        $legacy = new Item((int) $item->getId());
        $legacy->get_data();

        $return = (object) array('data' => $legacy->data, 'id' => (int) $item->getId());
        $return->data->mini = 'img/items/' . $item->getName() . '_mini.webp';

        return $return;
    }
}
