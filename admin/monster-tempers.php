<?php
/** Tempers (admin → Le monde → Monstres → Tempéraments): when a monster attacks, and when it flees. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/monster-helpers.php';

use App\Monster\MonsterCatalog;
use App\Service\CsrfProtectionService;

$catalog = new MonsterCatalog();
if (isset($_POST['tempers_save'])) {
    handleAdminPost('monster-tempers.php', static function () use ($catalog): string {
        $catalog->saveTempers(postedLines());

        return 'Tempéraments enregistrés.';
    });
}

$token = (new CsrfProtectionService())->renderTokenField();
$number = static fn (string $name, string $value): string => formInput($name, $value, 'type="number" min="0" style="width:5rem"');
$short = static fn (string $name, string $value): string => formInput($name, $value, 'maxlength="64" style="width:7rem"');
$long = static fn (string $name, string $value): string => formTextarea($name, $value, 2, 'maxlength="255" style="min-width:14rem"');
$yesNo = static fn (string $name, string $value): string => formSelect($name, ['1' => 'oui', '0' => 'non'], $value === '' ? '0' : $value, null, 'class="form-control" style="width:5rem"');

echo admin_layout('Tempéraments des monstres', monsterModuleNotice() . formCard('Tempéraments', '<form method="post">' . $token
    . '<ul class="text-muted">'
    . '<li>Attaque et fuite : le monstre compare sa force à celle du joueur. À 100 %, ils sont de force égale. À 200 %, le monstre est deux fois plus fort.</li>'
    . '<li>Reprise : pourcentage du seuil de fuite à partir duquel le monstre arrête de fuir. Avec 130, il attend d\'être nettement au-dessus du seuil.</li>'
    . '<li>Blessé : le monstre fuit toujours quand il lui reste moins que ce pourcentage de ses PV.</li></ul>'
    . renderLineEditor([
        'code' => ['Code', $short], 'label' => ['Nom', $short], 'hint' => ['Description', $long],
        'attacks_from' => ['Attaque dès (%)', $number], 'flees_under' => ['Fuit sous (%)', $number], 'hesitation' => ['Reprise (%)', $number],
        'dying_under' => ['Blessé (% PV)', $number], 'frightening' => ['Effrayant', $yesNo],
    ], array_values($catalog->tempers()), 1) . '<button class="btn btn-primary" name="tempers_save" value="1">Enregistrer</button></form>'), [
    'intro' => 'Un tempérament décide quand un monstre attaque et quand il fuit. Les autres monstres fuient ceux qui sont effrayants.'
        . '<br>Pour ajouter une ligne, on remplit la ligne vide en bas de la liste. Pour supprimer une ligne, on efface son code.',
]);
