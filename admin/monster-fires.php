<?php
/** The fires that keep monsters away (admin → Le monde → Monstres → Feux). */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/monster-helpers.php';

use App\Monster\MonsterCatalog;
use App\Service\CsrfProtectionService;

$catalog = new MonsterCatalog();
if (isset($_POST['fires_save'])) {
    handleAdminPost('monster-fires.php', static function () use ($catalog): string {
        $catalog->saveFires(postedLines());

        return 'Feux enregistrés.';
    });
}

$token = (new CsrfProtectionService())->renderTokenField();
$number = static fn (string $name, string $value): string => formInput($name, $value, 'type="number" min="0" style="width:6rem"');
$text = static fn (string $name, string $value): string => formInput($name, $value, 'maxlength="255" style="min-width:9rem"');
$fireCard = formCard('Feux qui éloignent les monstres', '<form method="post">' . $token
    . '<p class="text-muted">Un monstre qui craint le feu n\'attaque pas un joueur qui se trouve près d\'un de ces bâtiments ou qui porte un de ces objets.</p>'
    . renderLineEditor([
        'name' => ['Code du bâtiment ou de l\'objet', $text],
        'kind' => ['Type', static fn (string $name, string $value): string => formSelect($name, [MonsterCatalog::BUILDING => 'bâtiment posé', MonsterCatalog::WORN => 'objet porté'], $value)],
        'reach' => ['Portée en cases (bâtiments seulement)', $number],
    ], $catalog->fires()) . '<button class="btn btn-primary" name="fires_save" value="1">Enregistrer</button></form>');

echo admin_layout('Feux qui éloignent les monstres', monsterModuleNotice() . $fireCard, [
    'intro' => 'Pour ajouter une ligne, on remplit une des lignes vides en bas de la liste. Pour supprimer une ligne, on efface son nom.',
]);
