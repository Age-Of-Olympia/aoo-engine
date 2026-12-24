<?php

namespace App\View;

use App\ReadModel\AccountOptions;
use Classes\Player;
use Classes\Str;

/**
 * Options du profil, extraites d'account.php pour être rendues soit en
 * page complète (account.php), soit en fragment dans un panneau du HUD
 * (load_account.php). Contenu déplacé tel quel ; buildOptions() reste
 * partagé avec le handler POST de bascule d'option d'account.php.
 */
final class AccountView
{

    /**
     * Table row with the theme radio group (not a checkbox option: it is
     * stored as oldSchoolTheme / darkMode / greyMode and POSTed as `theme`).
     */
    public static function renderThemeChoice(): string
    {
        $current = \Classes\Ui::theme();
        $choices = [
            'oldschool' => 'Old-school',
            'light' => 'Nouvelle interface (clair)',
            'dark' => 'Nouvelle interface (sombre)',
            'grey' => 'Nouvelle interface (gris)',
        ];

        $html = '<tr><td>Thème<br /><sup>Apparence et disposition du jeu</sup></td><td class="theme-choice">';
        foreach ($choices as $value => $label) {
            $html .= '<label style="display:block"><input type="radio" name="theme" class="theme-radio" value="' . $value . '"'
                . ($value === $current ? ' checked' : '') . ' /> ' . $label . '</label>';
        }

        return $html . '</td></tr>';
    }

    /**
     * @param array<string, string> $options sortie de buildOptions()
     * @param bool $hudPanel rendu en panneau du HUD : mdj et histoire
     *                       disparaissent des options — le mdj s'édite
     *                       dans le panneau latéral et l'histoire
     *                       depuis la fiche de personnage (retours
     *                       joueurs juillet 2026). La page complète
     *                       est inchangée.
     */
    public static function render(Player $player, array $options, bool $hudPanel = false): void
    {
        ob_start();

        echo '<a href="index.php"><button><span class="ra ra-sideswipe"></span> Retour</button></a>';
        echo '<button data-change="name">Changer Nom</button>';
        echo '<a href="account.php?changePsw"><button>Changer Mot de Passe</button></a>';

        echo '
        <table border="1" align="center" class="marbre">';

        echo '<tr><th colspan="2" align="center">Options du Profil</th></tr>';
        echo self::renderThemeChoice();


        foreach (AccountOptions::rows($player, $options, $hudPanel) as $row) {

            $k = $row['key'];

            /* Per browser, not a player option: only the HUD panel loads
             * the script that applies it. */
            if ($row['kind'] === 'animation') {
                echo '<tr><td colspan="2">Animations du plateau<br /><sup>Eau, lave et météo, pour ce navigateur</sup>'
                    . \App\View\Hud\AnimationQualityView::render() . '</td></tr>';
                continue;
            }

            echo '<tr>';
            echo '

                <td>
                    ';

            echo $row['label'];

            echo '
                </td>
                <td>';

            if ($row['kind'] === 'portrait') {

                echo '
                <a href="account.php?portraits"><img src="' . $row['image'] . '" /></a>
                ';
            } elseif ($row['kind'] === 'avatar') {

                echo '
                <a href="account.php?avatars"><img src="' . $row['image'] . '" width="50" /></a>
                ';
            } elseif ($row['kind'] === 'mdj') {

                echo '
                <a href="account.php?mdj"><button>Changer</button></a>
                ';
            } elseif ($row['kind'] === 'story') {

                echo '
                <a href="account.php?story"><button>Changer</button></a>
                ';
            } elseif ($row['kind'] === 'nextTurn') {
                /* Pas une bascule : un créneau à choisir dans la fenêtre
                 * autorisée, appliqué par api/player/set_next_turn.php.
                 * Même contrôle qu'en page pleine (account.php). */
                if ($row['nextTurn']['moved']) {
                    echo '<sup>À nouveau disponible après votre prochain tour</sup>';
                } else {
                    echo '
                    <input type="datetime-local" id="next-turn-input"
                        min="' . $row['nextTurn']['min'] . '"
                        max="' . $row['nextTurn']['max'] . '"
                        value="' . $row['nextTurn']['min'] . '" />
                    <button id="next-turn-apply">Appliquer</button>
                    ';
                }
            } elseif ($row['kind'] === 'tutorial') {
                echo '
                <a href="index.php?replay_tutorial=1"><button style="width: 100%;">Tutoriel</button></a>
                ';
            } elseif ($row['kind'] === 'mail') {
                // Disable email change for PNJs
                if (!$row['npc']) {
                    echo '<a href="account.php?changeMail"><button style="width: 100%;">Changer</button></a>';
                } else {
                    echo '<button style="width: 100%; opacity: 0.5; cursor: not-allowed;" disabled>PNJ - Non disponible</button>';
                }
            } else {

                echo '
                <input type="checkbox" class="option" data-option="' . $k . '" ' . ($row['checked'] ? 'checked' : '') . ' />
                ';
            }

            echo '
                </td>
            </tr>
            ';
        }



        if (\App\Service\AdminAuthorizationService::canElevate()) {


            echo '
            <tr>
                <td>Ouvrir la console (admin)</td>
                <td><input type="button" OnClick="create_console(); document.getElementById(\'input-line\').focus()" value="Ouvrir" style="width: 100%;" /></td>
            </tr>
            ';
        }


        echo '
        </table>
        ';

        echo Str::minify(ob_get_clean());

        echo '<script>'
            . 'window.alreadyChanged = ' . ($player->have_option('alreadyChanged') ? 1 : 0) . ';'
            . 'window.oldName = "' . $player->data->name . '";'
            . '</script>'
            . '<script src="js/account.js?v=20261204a"></script>';
    }
}
