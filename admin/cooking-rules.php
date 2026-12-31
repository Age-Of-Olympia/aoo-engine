<?php
/** Mix rules (admin → Catalogues → Cuisine → Règles de mélange): a test pot that uses nothing up, the rules and the exact recipes. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/cooking-helpers.php';

use App\Cooking\CookingCatalog;
use App\Cooking\FlavourCount;
use App\Cooking\StrengthSource;
use App\Factory\EntityManagerFactory;
use App\Service\CookingService;

saveCookingList('cooking-rules.php');
['number' => $number, 'text' => $text, 'choice' => $choice, 'itemLink' => $itemLink] = cookingControls();
$catalog = new CookingCatalog();
$dishKinds = cookingKinds('cooking_dish_kinds');
$sources = [];
foreach (StrengthSource::cases() as $source) {
    $sources[$source->value] = $source->label();
}
$flavourCounts = array_combine(array_column(FlavourCount::cases(), 'value'), array_column(FlavourCount::cases(), 'value'));

$most = $catalog->setting(CookingCatalog::MAX_INGREDIENTS);
$tried = array_values(array_filter(array_map(strval(...), (array) ($_GET['pot'] ?? []))));
$inputs = '';
for ($slot = 0; $slot < $most; $slot++) {
    $inputs .= '<div class="form-group col-md-2">' . formInput('pot[]', $tried[$slot] ?? '', 'list="cooking-ingredients" autocomplete="off"') . '</div>';
}
$result = '';
if ($tried !== []) {
    try {
        ['by' => $by, 'dish' => $dish, 'count' => $made, 'better' => $better, 'chance' => $chance, 'note' => $note] = (new CookingService())->outcome($catalog->ingredientsNamed($tried));
        $result = '<div class="alert alert-info mb-0">« ' . e($by) . ' » donne : <strong>' . ($made > 1 ? $made . ' × ' : '') . e($dish['label']) . '</strong>'
            . ($better !== null && $chance > 0 ? ', ou ' . $chance . ' % de chances : <strong>' . e($better['label']) . '</strong>' : '')
            . '.' . ($note === '' ? '' : '<br>« ' . e($note) . ' »') . '</div>';
    } catch (InvalidArgumentException $e) {
        $result = '<div class="alert alert-warning mb-0">' . e($e->getMessage()) . '</div>';
    }
}
$testPot = '<form method="get"><div class="form-row">' . $inputs . '</div><button class="btn btn-outline-primary mb-2">Essayer</button></form>' . $result;

$itemLabels = EntityManagerFactory::getEntityManager()->getConnection()->fetchAllKeyValue("SELECT id, IF(label <> '', label, name) FROM items");
$recipeRows = array_map(static fn (array $recipe): string => '<tr><td>' . e($recipe['recipe']) . '</td><td>' . e(implode(', ', array_map(
    static fn (int $itemId, int $n): string => $n . ' × ' . ($itemLabels[$itemId] ?? '?'),
    array_keys($recipe['ingredients']),
    $recipe['ingredients']
))) . '</td><td>' . ($recipe['count'] > 1 ? $recipe['count'] . ' × ' : '') . e($recipe['dish']['label']) . '</td><td>' . $itemLink('', (string) $recipe['dish']['id']) . '</td></tr>', $catalog->cookedRecipes());
$recipeCard = formCard('Recettes exactes', '<p class="text-muted">Le jeu cherche d\'abord une recette qui contient exactement ces ingrédients. Sinon, il applique les règles de mélange.'
    . ' Pour ajouter une recette : page <a href="/admin/recipes.php">Recettes</a>, puis cocher « Se cuisine ».</p>'
    . renderTable(['Recette', 'Ingrédients', 'Donne', ''], $recipeRows));

$impossible = $catalog->impossibleRecipes();

echo admin_layout('Règles de mélange', cookingModuleNotice()
    . ($impossible === [] ? '' : '<div class="alert alert-warning">Recettes impossibles à cuisiner, car un ingrédient n\'est pas dans la liste ou car elles en demandent trop : ' . e(implode(', ', $impossible)) . '.</div>')
    . formCard('Marmite d\'essai', $testPot) . cookingListCards([
        'cooking_rules' => ['Règles de mélange', 'Le jeu lit les règles dans l\'ordre et applique la première qui correspond au mélange.'
            . '<br>Familles : on écrit leur code, avec une virgule entre deux codes. « Au moins » est le nombre minimum d\'ingrédients de la première famille obligatoire.'
            . '<br>Si les ingrédients n\'ont qu\'une seule vertu, le plat prend cette vertu. Si aucun type de plat n\'est choisi, le jeu refuse le mélange et affiche la note au joueur.', [
            'position' => ['Ordre', $number], 'name' => ['Règle', $text], 'needs' => ['Familles obligatoires', $text], 'refuses' => ['Familles interdites', $text],
            'at_least' => ['Au moins', $number], 'flavours' => ['Vertus', $choice($flavourCounts, 'peu importe')], 'dish_kind' => ['Type de plat obtenu', $choice($dishKinds, 'refusé')],
            'strength_from' => ['Puissance du plat', $choice($sources, '—')], 'strength' => ['Puissance fixe', $number],
            'perfect_chance' => ['Chance de plat parfait (%)', $number], 'note' => ['Note affichée au joueur', $text],
        ]],
    ]) . $recipeCard
    . renderDatalist('cooking-ingredients', array_column($catalog->lines('cooking_ingredients'), 'label', 'name')), ['intro' => COOKING_LIST_INTRO]);
