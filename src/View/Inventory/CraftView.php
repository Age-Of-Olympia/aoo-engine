<?php

namespace App\View\Inventory;

use App\ReadModel\Crafting;
use App\Factory\PlayerFactory;
use Classes\Item;
use App\Service\RecipeService;
use Classes\Ui;
use Classes\Str;

class CraftView
{

    public static function renderCraft(): void
    {

        $player = PlayerFactory::active();
        $player->get_data();
        $recipeService = new RecipeService();
        ob_start();




        if (!isset($_GET['itemId'])) {

            $itemList = Crafting::ingredients($player);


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


                    $('.inventory-preview').html((window.hudOpenPanel ? '' : '<h1>Artisanat</h1> ') + 'Voici les objets dans votre inventaire susceptibles d\'être utilisés dans l\'Artisanat.<br />Cliquez sur l\'un d\'eux pour voir les recettes associées.<br />' + <?php echo json_encode(Crafting::ADVANCED_NOTICE) ?>).fadeIn();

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


        $data = Crafting::recipes($player, (int) $_GET['itemId']);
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

            echo '<br />' . Crafting::notes($data['own']['notes']);


            echo 'Coût des matériaux ~' . $data['own']['cost'] . 'Po<br />';

            echo 'Revendu ~' . $data['own']['resale'] . 'Po<br />';
            echo 'Acheté ~' . $data['own']['price'] . 'Po';

            echo '
    </div>
    ';
        }


        echo '
<p>Voici la liste des objets que vous pouvez créer avec cet objet.<br />' . Crafting::ADVANCED_NOTICE . '</p>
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
                ' . Crafting::notes($recipe['notes']) . '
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

}
