<?php
use App\Factory\PlayerFactory;
use App\Service\WarSchool\SkillBuild;
use App\View\WarSchool\SkillTreeView;
use App\View\UpgradesView;
use Classes\Str;

require_once('config.php');

/*
 * Fragments Améliorations / Sorts & Techniques pour les panneaux du
 * HUD (js/hud.js). Mêmes corps qu'upgrades.php sans l'enveloppe Ui ;
 * le tampon externe est requis par scripts/upgrades/spells.php qui le
 * vide lui-même (Str::minify(ob_get_clean())).
 */

ob_start();

$player = PlayerFactory::legacy($_SESSION['playerId']);

$player->get_data();

if (isset($_GET['spells'], $_GET['simulate'])) {
    $choices = $_POST['choices'] ?? [];
    if (!is_array($choices) || count($choices) > 250) {
        http_response_code(400);
        exit;
    }
    $profile = null;
    if (isset($_POST['profile'])) {
        $profiles = require __DIR__ . '/scripts/upgrades/skill-profiles.php';
        $name = $_POST['profile'];
        if (!is_string($name) || !isset($profiles[$name])) {
            http_response_code(400);
            exit;
        }
        $profile = $profiles[$name];
    }
    $build = SkillBuild::forPlayer(
        $player->getId(), (string) $player->data->race, $profile !== null || ($_POST['base'] ?? '') === 'blank',
        array_keys(SkillTreeView::tabs())
    );
    header('Content-Type: application/json; charset=utf-8');
    $result = $profile === null
        ? $build->simulate(array_values($choices))
        : $build->simulateProfile($profile['priorities'], $profile['trees']);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$player->get_row();

$player->get_caracs();

if (isset($_GET['spells'])) {

    include('scripts/upgrades/spells.php');
    exit();
}

/* Progression d'XP au-dessus de la table d'amélioration : la barre du
 * volet de caracs hérité vit désormais ici (l'entrée Caractéristiques
 * du rail ouvre directement ce panneau), avec le portefeuille de Pi
 * que les améliorations dépensent. */
$pct = Str::calculate_xp_percentage($player->data->xp, $player->data->rank);
echo '<div class="hud-xp-progress">'
    . '<div class="progress-bar">'
    . '<div class="bar" style="width: ' . $pct . '%;">&nbsp;</div>'
    . '<div class="text">Xp : ' . $player->data->xp . ' / ' . Str::get_next_xp($player->data->rank) . '</div>'
    . '</div>'
    . '<div class="hud-xp-pi">Rang ' . $player->data->rank . ' · Pi : ' . $player->data->pi . '</div>'
    . '</div>';

UpgradesView::render($player, hudPanel: true);

echo Str::minify(ob_get_clean());
