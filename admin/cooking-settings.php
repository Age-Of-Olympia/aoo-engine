<?php
/** Cooking settings (admin → Catalogues → Cuisine → Réglages): the limits, and where one cooks. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/cooking-helpers.php';

use App\Cooking\CookingCatalog;
use App\Cooking\CookingEditor;
use App\Factory\EntityManagerFactory;
use App\Service\CsrfProtectionService;

if (isset($_POST['settings_save'])) {
    handleAdminPost('cooking-settings.php', static function (): string {
        (new CookingEditor())->saveSettings((int) ($_POST['max_ingredients'] ?? 0), (int) ($_POST['mixes_kept'] ?? 0), trim((string) ($_POST['intro'] ?? '')));

        return 'Réglages enregistrés.';
    });
}
saveCookingList('cooking-settings.php');
['number' => $number, 'shown' => $shown, 'named' => $named, 'yesNo' => $yesNo] = cookingControls();
$catalog = new CookingCatalog();
$token = (new CsrfProtectionService())->renderTokenField();
$settings = '<form method="post">' . $token . '<div class="form-row">'
    . formField('Nombre maximum d\'ingrédients', formInput('max_ingredients', (string) $catalog->setting(CookingCatalog::MAX_INGREDIENTS), 'type="number" min="1"'), 'form-group col-md-3')
    . formField('Mélanges affichés par plat', formInput('mixes_kept', (string) $catalog->setting(CookingCatalog::MIXES_KEPT), 'type="number" min="1"'), 'form-group col-md-3', 'Nombre maximum dans le livre de cuisine du joueur.')
    . '</div>' . formField('Conseils affichés au-dessus de la marmite', formTextarea('intro', $catalog->intro(), 2))
    . '<button class="btn btn-primary" name="settings_save" value="1">Enregistrer</button></form>';

echo admin_layout('Réglages de la cuisine', cookingModuleNotice() . formCard('Réglages', $settings) . cookingListCards([
    'cooking_places' => ['Où cuisiner', 'Les bâtiments où les joueurs peuvent cuisiner. Pour choisir ceux qui éloignent les monstres : page <a href="/admin/monster-fires.php">Feux</a> des monstres.', [
        'name' => ['Code du bâtiment', $named('cooking-buildings')], 'label' => ['Nom', $shown], 'reach' => ['Portée (cases)', $number],
        'any_biome' => ['Constructible dans tous les biomes', $yesNo],
    ]],
]) . renderDatalist('cooking-buildings', EntityManagerFactory::getEntityManager()->getConnection()
    ->fetchAllKeyValue("SELECT name, label FROM races WHERE type_kind = 'building' ORDER BY name")));
