<?php
/**
 * Cooking (admin → Catalogues → Objets → Cuisine): everything the pot goes by,
 * list by list, and a test pot that uses nothing up. What a dish does when
 * eaten is set on the item itself.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';

use App\Cooking\CookingCatalog;
use App\Cooking\CookingEditor;
use App\Cooking\FlavourCount;
use App\Cooking\StrengthSource;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\CookingService;
use App\Service\CsrfProtectionService;

$catalog = new CookingCatalog();

if (isset($_POST['settings_save'])) {
    handleAdminPost('cooking.php', static function (): string {
        (new CookingEditor())->saveSettings((int) ($_POST['max_ingredients'] ?? 0), (int) ($_POST['mixes_kept'] ?? 0), trim((string) ($_POST['intro'] ?? '')));

        return 'Réglages enregistrés.';
    });
}
if (isset($_POST['list_save'])) {
    handleAdminPost('cooking.php', static function (): string {
        (new CookingEditor())->saveList((string) $_POST['list_save'], postedLines());

        return 'Liste enregistrée.';
    });
}

$token = (new CsrfProtectionService())->renderTokenField();
$conn = EntityManagerFactory::getEntityManager()->getConnection();
$itemLabels = $conn->fetchAllKeyValue("SELECT id, IF(label <> '', label, name) FROM items");
$number = static fn (string $name, string $value): string => formInput($name, $value, 'type="number" min="0" style="width:5rem"');
$text = static fn (string $name, string $value): string => formInput($name, $value, 'maxlength="255" style="min-width:11rem"');
$named = static fn (string $list): \Closure => static fn (string $name, string $value): string => formInput($name, $value, 'list="' . $list . '" autocomplete="off"');
$choice = static fn (array $options, string $none): \Closure => static fn (string $name, string $value): string => formSelect($name, $options, $value === '' ? null : $value, $none, 'class="form-control" style="min-width:9rem"');
$yesNo = static fn (string $name, string $value): string => formSelect($name, ['1' => 'oui', '0' => 'non'], $value === '' ? '0' : $value);

$itemLink = static fn (string $name, string $value): string => $value === '' ? '' : '<a class="btn btn-sm btn-outline-secondary" href="/admin/items.php?action=edit&id=' . (int) $value . '">Régler son effet</a>';

$kinds = array_column($catalog->lines('cooking_ingredient_kinds'), 'label', 'code');
$dishKinds = array_column($catalog->lines('cooking_dish_kinds'), 'label', 'code');
$flavours = array_combine(array_keys($catalog->flavourHints()), array_keys($catalog->flavourHints()));
$sources = [];
foreach (StrengthSource::cases() as $source) {
    $sources[$source->value] = $source->label();
}
$flavourCounts = array_combine(array_column(FlavourCount::cases(), 'value'), array_column(FlavourCount::cases(), 'value'));

/** list => title, help, and for each column its heading and its control */
$lists = [
    'cooking_ingredients' => ['Ingrédients', 'Ce que chaque objet apporte à la marmite.', [
        'name' => ['Objet', $named('cooking-items')], 'kind' => ['Famille', $choice($kinds, '—')], 'flavour' => ['Goût', $choice($flavours, 'aucun')],
        'strength' => ['Force', $number], 'food' => ['Nourriture', $number],
    ]],
    'cooking_dishes' => ['Plats', 'Le plat obtenu est le plus fort dont la force est atteinte. Ce qu\'il fait une fois mangé se règle sur l\'objet, page <a href="/admin/items.php">Objets</a>.', [
        'name' => ['Objet', $named('cooking-items')], 'kind' => ['Sorte', $choice($dishKinds, '—')], 'flavour' => ['Goût', $choice($flavours, 'aucun')],
        'strength' => ['Force nécessaire', $number], 'item_id' => ['', $itemLink],
    ]],
    'cooking_rules' => ['Règles de mélange', 'Lues dans l\'ordre : la première qui correspond décide. Familles par leur code, séparées par des virgules ;'
        . ' « Au moins » compte les ingrédients de la première famille nécessaire. Avec un seul goût, le plat prend ce goût. Sans sorte de plat, le mélange est refusé et la note dit pourquoi.', [
        'position' => ['Ordre', $number], 'name' => ['Règle', $text], 'needs' => ['Nécessaires', $text], 'refuses' => ['Interdites', $text],
        'at_least' => ['Au moins', $number], 'flavours' => ['Goûts', $choice($flavourCounts, 'peu importe')], 'dish_kind' => ['Donne', $choice($dishKinds, 'refusé')],
        'strength_from' => ['Force du plat', $choice($sources, '—')], 'strength' => ['Chiffre fixé', $number],
        'perfect_chance' => ['Parfait (%)', $number], 'note' => ['Note lue par le cuisinier', $text],
    ]],
    'cooking_flavours' => ['Goûts', '', ['code' => ['Code', $text], 'hint' => ['Ce que le cuisinier en lit', $text]]],
    'cooking_ingredient_kinds' => ['Familles d\'ingrédients', '', [
        'position' => ['Ordre', $number], 'code' => ['Code', $text], 'label' => ['Nom', $text], 'hint' => ['Indice, sans goût', $text], 'strong_hint' => ['Ajouté si la force dépasse 1', $text],
    ]],
    'cooking_dish_kinds' => ['Sortes de plats', '', ['position' => ['Ordre', $number], 'code' => ['Code', $text], 'label' => ['Nom', $text]]],
    'cooking_places' => ['Où cuisiner', 'Les bâtiments sur lesquels on cuisine. Ceux qui éloignent les monstres se règlent page <a href="/admin/monsters.php">Monstres</a>.', [
        'name' => ['Bâtiment', $named('cooking-buildings')], 'reach' => ['Portée (cases)', $number],
        'any_biome' => ['Se pose dans tout biome', $yesNo],
    ]],
];

$cards = '';
foreach ($lists as $list => [$title, $help, $columns]) {
    $cards .= formCard($title, '<form method="post">' . $token . ($help === '' ? '' : '<p class="text-muted">' . $help . '</p>')
        . renderLineEditor($columns, $catalog->lines($list))
        . '<button class="btn btn-primary" name="list_save" value="' . $list . '">Enregistrer</button></form>');
}

$most = $catalog->setting(CookingCatalog::MAX_INGREDIENTS);
$settings = '<form method="post">' . $token . '<div class="form-row">'
    . formField('Ingrédients au plus', formInput('max_ingredients', (string) $most, 'type="number" min="1"'), 'form-group col-md-3')
    . formField('Mélanges retenus par plat', formInput('mixes_kept', (string) $catalog->setting(CookingCatalog::MIXES_KEPT), 'type="number" min="1"'), 'form-group col-md-3', 'Dans le livre de cuisine du joueur.')
    . '</div>' . formField('Conseils lus au-dessus de la marmite', formTextarea('intro', $catalog->intro(), 2))
    . '<button class="btn btn-primary" name="settings_save" value="1">Enregistrer</button></form>';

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

$recipeRows = array_map(static fn (array $recipe): string => '<tr><td>' . e($recipe['recipe']) . '</td><td>' . e(implode(', ', array_map(
    static fn (int $itemId, int $n): string => $n . ' × ' . ($itemLabels[$itemId] ?? '?'),
    array_keys($recipe['ingredients']),
    $recipe['ingredients']
))) . '</td><td>' . ($recipe['count'] > 1 ? $recipe['count'] . ' × ' : '') . e($recipe['dish']['label']) . '</td><td>' . $itemLink('', (string) $recipe['dish']['id']) . '</td></tr>', $catalog->cookedRecipes());
$recipeCard = formCard('Recettes exactes', '<p class="text-muted">Essayées avant les règles : ces ingrédients précis, ni plus ni moins, donnent ce résultat.'
    . ' Elles se créent et se modifient page <a href="/admin/recipes.php">Recettes</a>, case « Se cuisine ».</p>'
    . renderTable(['Recette', 'Ingrédients', 'Donne', ''], $recipeRows));

$missing = $catalog->missingDishes();
$impossible = $catalog->impossibleRecipes();
echo admin_layout('Cuisine', (Modules::used(Module::Cooking) ? '' : '<div class="alert alert-warning">Le module Cuisine est désactivé.'
        . ' On l\'active dans <a href="/admin/modules.php">Administration › Modules</a>.</div>')
    . ($missing === [] ? '' : '<div class="alert alert-warning">Il manque des plats, ces mélanges ne donneront rien : ' . e(implode(', ', $missing)) . '.</div>')
    . ($impossible === [] ? '' : '<div class="alert alert-warning">Recettes impossibles à cuisiner, à cause d\'un ingrédient absent de la liste ou de leur nombre : ' . e(implode(', ', $impossible)) . '.</div>')
    . formCard('Marmite d\'essai', $testPot) . formCard('Réglages', $settings) . $recipeCard . $cards
    . renderDatalist('cooking-items', $conn->fetchAllKeyValue('SELECT name, MAX(label) FROM items GROUP BY name ORDER BY name'))
    . renderDatalist('cooking-ingredients', array_column($catalog->lines('cooking_ingredients'), 'label', 'name'))
    . renderDatalist('cooking-buildings', $conn->fetchAllKeyValue("SELECT name, label FROM races WHERE type_kind = 'building' ORDER BY name")), [
    'intro' => 'Pour retirer une ligne, videz son nom ; deux lignes vides en bas de chaque liste servent à en ajouter.',
    'actions' => bundleButtons('cooking'),
]);
