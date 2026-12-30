<?php
/** Dishes (admin → Catalogues → Cuisine → Plats): what comes out of the pot. What a dish does when eaten is set on the item itself. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/cooking-helpers.php';

use App\Cooking\CookingCatalog;

saveCookingList('cooking.php');
['number' => $number, 'text' => $text, 'shown' => $shown, 'named' => $named, 'choice' => $choice, 'itemLink' => $itemLink] = cookingControls();
$dishKinds = cookingKinds('cooking_dish_kinds');
$flavours = cookingFlavours();
$missing = (new CookingCatalog())->missingDishes();

echo admin_layout('Plats', cookingModuleNotice()
    . ($missing === [] ? '' : '<div class="alert alert-warning">Aucun plat ne correspond à ces mélanges : ' . e(implode(', ', $missing)) . '.</div>')
    . cookingListCards([
        'cooking_dishes' => ['Plats', 'Le joueur obtient le plat qui a la plus grande force minimale, sans dépasser la force du mélange. La nourriture minimale compte seulement quand la force du plat est la somme des forces. Pour modifier l\'effet d\'un plat : page <a href="/admin/items.php">Objets</a>.', [
            'name' => ['Code de l\'objet', $named('cooking-items')], 'label' => ['Nom', $shown], 'kind' => ['Type', $choice($dishKinds, '—')], 'flavour' => ['Goût', $choice($flavours, 'aucun')],
            'strength' => ['Force minimale', $number], 'food_needed' => ['Nourriture minimale', $number], 'item_id' => ['', $itemLink],
        ]],
        'cooking_dish_kinds' => ['Types de plats', '', ['position' => ['Ordre', $number], 'code' => ['Code', $text], 'label' => ['Nom', $text]]],
    ]) . cookingItemsDatalist(), ['intro' => COOKING_LIST_INTRO, 'actions' => bundleButtons('cooking')]);
