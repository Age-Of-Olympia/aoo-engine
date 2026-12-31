<?php
/** Ingredients (admin → Catalogues → Cuisine → Ingrédients): what goes into the pot, their families and their flavours. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/cooking-helpers.php';

saveCookingList('cooking-ingredients.php');
['number' => $number, 'text' => $text, 'shown' => $shown, 'named' => $named, 'choice' => $choice] = cookingControls();
$kinds = cookingKinds('cooking_ingredient_kinds');
$flavours = cookingFlavours();
$bases = cookingKinds('cooking_bases');

echo admin_layout('Ingrédients', cookingModuleNotice() . cookingListCards([
    'cooking_ingredients' => ['Ingrédients', 'Les objets que le joueur peut mettre dans la marmite.', [
        'name' => ['Code de l\'objet', $named('cooking-items')], 'label' => ['Nom', $shown], 'kind' => ['Famille', $choice($kinds, '—')], 'flavour' => ['Vertu', $choice($flavours, 'aucune')],
        'strength' => ['Puissance', $number], 'food' => ['Nourriture', $number], 'base' => ['Base', $choice($bases, 'aucune')],
    ]],
    'cooking_ingredient_kinds' => ['Familles d\'ingrédients', '', [
        'position' => ['Ordre', $number], 'code' => ['Code', $text], 'label' => ['Nom', $text], 'hint' => ['Indice si l\'ingrédient n\'a pas de vertu', $text], 'strong_hint' => ['Texte ajouté si la puissance dépasse 1', $text],
    ]],
    'cooking_bases' => ['Bases', 'La base détermine le plat obtenu : une grillade avec de la viande, des fruits grillés avec des fruits. Si le mélange contient plusieurs bases, le jeu prend la première dans cet ordre.', [
        'position' => ['Ordre', $number], 'code' => ['Code', $text], 'label' => ['Nom', $text],
    ]],
    'cooking_flavours' => ['Vertus', '', ['code' => ['Code', $text], 'hint' => ['Texte affiché au joueur', $text]]],
]) . cookingItemsDatalist(), ['intro' => COOKING_LIST_INTRO]);
