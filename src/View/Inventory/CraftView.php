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
    private const ADVANCED_NOTICE = 'Pour fabriquer une recette avancée, il faut être à côté d\'un atelier ouvert.';

    public static function renderCraft(): void
    {

        $player = PlayerFactory::active();
        $player->get_data();
        $recipeService = new RecipeService();
        ob_start();




        if (!isset($_GET['itemId'])) {

            $recipeList = $recipeService->getRecipes($player);
            $ingredientList = array();

            foreach ($recipeList as $e) {

                foreach ($e->GetRecipeIngredients() as $i) {

                    $ingredientList[$i->GetItem()->GetId()] = true;
                }
            }

            $itemList = Item::get_item_list($player->id);


            foreach ($itemList as $k => $item) {


                if (!empty($ingredientList[$item->id])) {

                    continue;
                }


                unset($itemList[$k]);
            }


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


        $item = new Item($_GET['itemId'], false);

        $item->get_data();

        echo '
<div id="craft-wrapper">

<h1>Artisanat: ' . $item->data->name . '</h1>
<br/>

 <a href="item.php?itemId=' . $item->id . '" class="source-link">
        <img src="' . $item->data->img . '"' . Item::sheetAttributes($item->data) . ' />
    </a>
   ';


        // The item's own recipe, if the player's race knows one (race_recipes).
        $recipeList = $recipeService->getRecipes($player, fromItemId: null, forItemId: $item->id);

        // recette exists
        if (count($recipeList)) {
            echo '
    <div id="item-recipe">
        ';

            foreach ($recipeList[0]->getRecipeIngredients() as $ingredientItem) {

                $ingredient = self::itemReadModel($ingredientItem->GetItem());

                echo '
            <img src="' . $ingredient->data->mini . '"' . Item::sheetAttributes($ingredient->data) . ' /> x' . $ingredientItem->getCount() . '
            ';
            }

            echo '<br />' . self::recipeNotes($recipeList[0], $recipeService);


            echo 'Coût des matériaux ~' . $recipeList[0]->get_cost() . 'Po<br />';

            echo 'Revendu ~' . floor($item->data->price * 2 / 3) . 'Po<br />';
            echo 'Acheté ~' . $item->data->price . 'Po';

            echo '
    </div>
    ';
        }


        echo '
<p>Voici la liste des objets que vous pouvez créer avec cet objet.<br />' . self::ADVANCED_NOTICE . '</p>
';


        // list all item in Inventory and number

        $itemList = Item::get_item_list($player->id);

        foreach ($itemList as $playerItem) {
            /* Lignes d'instances et ligne « or » : l'id catalogue fait foi
             * (les instances comptent chacune pour 1 exemplaire). */
            $catalogId = $playerItem->item_id ?? $playerItem->id;
            $playerItemN[$catalogId] = ($playerItemN[$catalogId] ?? 0) + (int) $playerItem->n;
        }

        $recipeList = $recipeService->getRecipes($player, fromItemId: $item->id);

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




        foreach ($recipeList as $recipe) {

            // artComplete
            $hasAllIngredients = true;

            $recipeName = $recipe->GetName();
            $recipeId = $recipe->getId();
            $artItem = self::itemReadModel($recipe->getRecipeResults()[0]->GetItem());

            /* Advanced level: the recipe names its workshop. The server
             * decides again at craft time (TryCraftRecipe) — this only
             * spares a click that would be refused. */
            $workshopMessage = '';
            $workshopReady = $recipeService->workshopReached($recipe, $player, $workshopMessage);

            // Searchable text: the result and every ingredient, by name
            $filterText = $artItem->data->name;
            foreach ($recipe->GetRecipeIngredients() as $ingredient) {
                $filterText .= ' ' . self::itemReadModel($ingredient->GetItem())->data->name;
            }

            // print
            echo '
        <tr class="recipe-row" data-filter-text="' . htmlspecialchars($filterText, ENT_QUOTES) . '" data-item-type="' . htmlspecialchars((string) ($artItem->data->type ?? ''), ENT_QUOTES) . '">
            <td width="50">

              <a href="item.php?itemId=' . $artItem->id . '"><img src="' . $artItem->data->mini . '"' . Item::sheetAttributes($artItem->data) . ' /></a>

            </td>
            <td>
                ' . $artItem->data->name . '<br />
                ' . self::recipeNotes($recipe, $recipeService) . '
                ';



            echo '
            </td>
            <td align="left">
                ';

            // recipe
            foreach ($recipe->GetRecipeIngredients() as $ingredient) {

                $ingredientItemEntity = $ingredient->GetItem();
                $ingredientItem = self::itemReadModel($ingredientItemEntity);
                $ingredentItemId = $ingredientItemEntity->getId();

                // color
                if (!isset($playerItemN[$ingredentItemId])) {
                    $color = 'red';
                    $hasAllIngredients = false;
                } elseif ($playerItemN[$ingredentItemId] >= $ingredient->getCount()) {
                    $color = 'green';
                } else {
                    $color = 'orange';
                    $hasAllIngredients = false;
                }

                echo '
                    <a href="item.php?itemId=' . $ingredientItem->id . '"><img src="' . $ingredientItem->data->mini . '"' . Item::sheetAttributes($ingredientItem->data) . ' /></a>
                    <font color="' . $color . '">x' . $ingredient->getCount() . '</font>
                    ';
            }

            echo '
            </td>
            ';

            if ($hasAllIngredients && $workshopReady) {

                echo '
                <td valign="top">
                    <input type="button" value="Créer" itemId="' . $recipeId . '" data-item-name="' . $recipeName . '" style="width: 100%; height: 50px;" />
                </td>
                ';
            } elseif ($hasAllIngredients) {
                echo '
                <td valign="top"><small>' . $workshopMessage . '</small></td>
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
        if (!count($recipeList)) {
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

    /** Batch size when not 1, and the workshop, shown whatever the ingredients carried. */
    private static function recipeNotes(Recipe $recipe, RecipeService $recipeService): string
    {
        $notes = '';

        $count = $recipe->getRecipeResults()[0]->getCount();
        if ($count !== 1) {
            $notes .= '<small>Lot de ' . $count . '</small><br />';
        }

        $workshop = $recipeService->workshopLabel($recipe);
        if ($workshop !== null) {
            $notes .= '<small>À fabriquer près de : ' . htmlspecialchars($workshop) . '</small><br />';
        }

        return $notes;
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
