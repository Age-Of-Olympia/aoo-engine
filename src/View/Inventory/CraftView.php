<?php

namespace App\View\Inventory;

use App\Factory\PlayerFactory;
use Classes\Item;
use App\Entity\Recipe;
use App\Service\RecipeService;
use Classes\Ui;
use Classes\Str;

class CraftView
{
    public const ADVANCED_NOTICE = 'Pour fabriquer une recette avancée, il faut être à côté d\'un atelier ouvert.';

    public static function renderCraft(): void
    {

        $player = PlayerFactory::active();
        $player->get_data();
        $recipeService = new RecipeService();
        ob_start();




        if (!isset($_GET['itemId'])) {

            $itemList = self::ingredients($player);


            $data = Ui::print_inventory($itemList);


            echo $data;

?>
            <style>
                .inventory-preview {
                    display: none;
                }
            </style>
            <script src="js/progressive_loader.js?v=20260716"></script>
            <script>
                $(document).ready(function() {


                    $('.inventory-preview').html((window.hudOpenPanel ? '' : '<h1>Artisanat</h1> ') + 'Voici les objets dans votre inventaire susceptibles d\'être utilisés dans l\'Artisanat.<br />Cliquez sur l\'un d\'eux pour voir les recettes associées.<br />' + <?php echo json_encode(self::ADVANCED_NOTICE) ?>).fadeIn();

                    $('.item-case').click(function(e) {

                        e.preventDefault();

                        /* HUD : rester dans le panneau Artisanat ;
                         * habillage hérité : pleine page. */
                        if(window.hudOpenPanel){

                            window.hudOpenPanel('load_inventory.php?craft&itemId=' + $(this).data('id'), 'Artisanat');
                            return;
                        }

                        document.location = 'inventory.php?craft&itemId=' + $(this).data('id');
                    });
                });
            </script>
        <?php

            exit();
        }


        $data = self::recipes($player, (int) $_GET['itemId']);
        $sheet = static fn (array $item): string => Item::sheetAttributes($item['data']);

        echo '
<div id="craft-wrapper">

<h1>Artisanat: ' . $data['item']['name'] . '</h1>
<br/>

 <a href="item.php?itemId=' . $data['item']['id'] . '" class="source-link">
        <img src="' . $data['item']['img'] . '"' . $sheet($data['item']) . ' />
    </a>
   ';

        // The item's own recipe, if the player's race knows one (race_recipes).
        if ($data['own'] !== null) {
            echo '
    <div id="item-recipe">
        ';

            foreach ($data['own']['ingredients'] as $ingredient) {

                echo '
            <img src="' . $ingredient['mini'] . '"' . $sheet($ingredient) . ' /> x' . $ingredient['count'] . '
            ';
            }

            echo '<br />' . self::notes($data['own']['notes']);


            echo 'Coût des matériaux ~' . $data['own']['cost'] . 'Po<br />';

            echo 'Revendu ~' . $data['own']['resale'] . 'Po<br />';
            echo 'Acheté ~' . $data['own']['price'] . 'Po';

            echo '
    </div>
    ';
        }


        echo '
<p>Voici la liste des objets que vous pouvez créer avec cet objet.<br />' . self::ADVANCED_NOTICE . '</p>
';

        echo '
<div class="item-filter-bar">
    <input type="search" class="item-filter" id="craft-recipe-filter" data-item-filter="#craft-wrapper tr.recipe-row" placeholder="Filtrer…" autocomplete="off">
</div>
<table border="1" class="marbre">
    <tr>
        <th></th>
        <th>Objet</th>
        <th>Ingrédients</th>
        <th></th>
    </tr>
    ';

        foreach ($data['recipes'] as $recipe) {

            $result = $recipe['result'];

            // print
            echo '
        <tr class="recipe-row" data-filter-text="' . htmlspecialchars($recipe['filterText'], ENT_QUOTES) . '" data-item-type="' . htmlspecialchars($result['type'], ENT_QUOTES) . '">
            <td width="50">

              <a href="item.php?itemId=' . $result['id'] . '"><img src="' . $result['mini'] . '"' . $sheet($result) . ' /></a>

            </td>
            <td>
                ' . $result['name'] . '<br />
                ' . self::notes($recipe['notes']) . '
                ';



            echo '
            </td>
            <td align="left">
                ';

            foreach ($recipe['ingredients'] as $ingredient) {

                echo '
                    <a href="item.php?itemId=' . $ingredient['id'] . '"><img src="' . $ingredient['mini'] . '"' . $sheet($ingredient) . ' /></a>
                    <font color="' . $ingredient['tone'] . '">x' . $ingredient['count'] . '</font>
                    ';
            }

            echo '
            </td>
            ';

            if ($recipe['state'] === 'ready') {

                echo '
                <td valign="top">
                    <input type="button" value="Créer" itemId="' . $recipe['id'] . '" data-item-name="' . $recipe['name'] . '" style="width: 100%; height: 50px;" />
                </td>
                ';
            } elseif ($recipe['state'] === 'workshop') {
                echo '
                <td valign="top"><small>' . $recipe['workshop'] . '</small></td>
                ';
            } else {
                echo '
                <td></td>
                ';
            }

            echo '
        </tr>
        ';
        }


        // no recipies
        if (!count($data['recipes'])) {
            echo '<tr><td colspan="4" align="center">Vous ne connaissez aucun artisanat en lien avec cet objet.</td></tr>';
        }


        echo '
</table> 
</div>
';

        echo Str::minify(ob_get_clean());

        ?>
        <script src="js/progressive_loader.js?v=20260716"></script>
        <script src="js/item-filter.js?v=20261210"></script>
        <script>
            $('input[type="button"]').click(function(e) {

                var recipeId = $(this).attr('itemId');

                $(this).attr('disabled', true);

                /* Notify tutorial of craft action before page reload */
                if (typeof window.notifyTutorial === 'function') {
                    window.notifyTutorial('craft', { item_id: recipeId }, true);
                }

                /* Crafting goes through the action engine: the generic
                 * `fabriquer` action receives the recipe via recipeId —
                 * rules and consumption stay in RecipeService, the event
                 * is logged like any action. */
                var request = { action: 'fabriquer', recipeId: recipeId };

                $.post('action.php', request, function(data){

                    if(window.hudShowActionResult){

                        /* sent again by « Refaire la même action » (js/hud.js) */
                        window.hudLastAction = { url: 'action.php', data: request };
                        window.hudShowActionResult(data, true);
                        /* the inventory panel reloads under the modal:
                         * the ingredient counts are up to date */
                        if(window.hudReloadPanels){
                            window.hudReloadPanels();
                        }
                        return;
                    }

                    var text = $('<div></div>').html(data).text().trim();
                    aooAlert(text || 'Fabriqué.').then(aooReload);
                });
            });
        </script>
<?php
    }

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
    private static function notes(array $notes): string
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
