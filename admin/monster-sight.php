<?php
/** How monsters notice players (admin → Le monde → Monstres → Repérage): the chances by distance, and how far they perceive. */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/monster-helpers.php';

use App\Monster\MonsterCatalog;
use App\Monster\MonsterRepository;
use App\Monster\MonsterRules;
use App\Service\CsrfProtectionService;

saveMonsterRules('monster-sight.php');
if (isset($_POST['chances_save'])) {
    handleAdminPost('monster-sight.php', static function (): string {
        (new MonsterCatalog())->saveNoticeChances(postedLines());

        return 'Chances enregistrées.';
    });
}

$token = (new CsrfProtectionService())->renderTokenField();
$number = static fn (string $name, string $value): string => formInput($name, $value, 'type="number" min="0" style="width:6rem"');
$chances = [];
foreach ((new MonsterRepository())->noticeChances()->lines as $distance => [$awake, $asleep]) {
    $chances[] = ['distance' => $distance, 'awake' => $awake, 'asleep' => $asleep];
}
$chanceCard = formCard('Chances de repérer un joueur', '<form method="post">' . $token
    . '<p class="text-muted">Le jeu fait un tirage à chaque pas et à chaque action d\'un joueur que le monstre peut voir. Pour une distance absente de la liste, il calcule une valeur intermédiaire.</p>'
    . renderLineEditor(['distance' => ['Distance (cases)', $number], 'awake' => ['Monstre éveillé (%)', $number], 'asleep' => ['Monstre endormi (%)', $number]], $chances)
    . '<button class="btn btn-primary" name="chances_save" value="1">Enregistrer</button></form>');

echo admin_layout('Repérage des joueurs', monsterModuleNotice() . $chanceCard . monsterRuleCards([
    'Perception' => [
        MonsterRules::SIGHT_MAX => ['Vue maximale (cases)', 'Un monstre ne voit pas plus loin, même avec une Perception élevée. C\'est aussi la portée des indices. Attention : une grande valeur ralentit les déplacements des joueurs.'],
        MonsterRules::SCENT => ['Flair (cases)', 'Un monstre attaqué retrouve son agresseur jusqu\'à cette distance, même sans le voir.'],
        MonsterRules::SIGN_ONE_IN => ['Un indice tous les … pas', 'En moyenne, quand un joueur marche à proximité d\'un monstre qu\'il ne voit pas.'],
    ],
]));
