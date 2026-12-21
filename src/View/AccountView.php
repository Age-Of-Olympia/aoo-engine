<?php

namespace App\View;

use App\Tutorial\TutorialFeatureFlag;
use App\Tutorial\TutorialSessionManager;
use App\Service\TurnScheduleService;
use Classes\Db;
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
     * Construit la liste des options affichables/basculables du profil.
     *
     * @return array<string, string> clé d'option => libellé HTML
     */
    /**
     * Fenêtre de décalage du prochain tour — calculée ici pour que le
     * libellé de l'option, le champ de saisie de la page pleine et
     * celui du panneau HUD annoncent tous les trois les mêmes bornes.
     *
     * @return array{min: int, max: int}
     */
    public static function nextTurnWindow(Player $player): array
    {
        $player->get_caracs();

        return TurnScheduleService::rescheduleWindow(
            $player->data->nextTurnTime,
            $player->caracs->spd
        );
    }

    public static function buildOptions(Player $player): array
    {
        $nextTurnWindow = self::nextTurnWindow($player);

        $options = array(
            'changeMail' => "Changer Mail<br /><sup>" .
                (!empty($player->data->plain_mail) ? htmlspecialchars($player->data->plain_mail) : "") . "</sup>",
            'changePortrait' => "Changer de Portrait<br /><sup>Vous pouvez faire une demande de Portrait sur le <a href='https://age-of-olympia.net/forum.php?topic=1725177169' target='_blank'>forum</a></sup>",
            'changeAvatar' => "Changer d'Avatar<br /><sup>Vous pouvez faire une demande d'Avatar sur le <a href='https://age-of-olympia.net/forum.php?topic=1725177169' target='_blank'>forum</a></sup>",
            'changeMdj' => "",
            'changeStory' => "",
            'raceHint' => "Indice de Race<br /><sup>Affiche une bordure de couleur autour du personnage</sup>",
            'raceHintMax' => "Indice de Race maximale<br /><sup>Colore également l'arrière plan du personnage</sup>",
            'showBlockedTiles' => "Marquer les cases infranchissables<br /><sup>Affiche un ⛔ sur les cases (murs, joueurs, cases interdites) où vous ne pouvez pas vous déplacer</sup>",
            // 'noPrompt'=>"Désactiver le système anti-misslick<br /><sup>Vous n'aurez plus d'alertes pour confirmer vos Actions</sup>",
            'hideGrid' => "Cacher le damier de la Vue<br /><sup>La grille ne s'affichera plus</sup>",
            'noMask' => "Désactiver les masques<br /><sup>Les effets de brumes et de pluie ne s'afficheront plus</sup>",
            'hideBoardCoords' => "Masquer les coordonnées du bord<br /><sup>La bordure graduée du plateau disparaît</sup>",
            /* Proposée par le popover de calques du HUD : sans elle
             * dans cette liste, le serveur refusait la bascule et le
             * bouton ne faisait rien. */
            'hideBuildingsLayer' => "Masquer les bâtiments sur les cartes<br /><sup>Le calque des bâtiments disparaît des cartes</sup>",
            'hideStructureBorders' => "Masquer la bordure de race des décors<br /><sup>Murs, coffres et objets uniques perdent leur liseré ; les personnages gardent le leur</sup>",
            'showActionDetails' => "Afficher les détails des Actions<br /><sup>Affiche les calculs et les jets</sup>",
            'noTrain' => "Interdire les entraînements<br />",
            /* Remplace l'ancienne « DLA glissante » : le joueur choisit
             * l'heure de son prochain tour dans une fenêtre bornée. Ce
             * n'est pas une bascule — le rendu lui donne un champ de
             * date, et le handler POST la refuse explicitement. */
            'nextTurn' => "Décaler le prochain tour<br /><sup>Actuellement le "
                . date('d/m à H:i', $player->data->nextTurnTime)
                . (!empty($player->data->nextTurnRescheduled)
                    ? " — déjà décalé pour ce cycle"
                    : " — déplaçable jusqu'au " . date('d/m à H:i', $nextTurnWindow['max'])) . "</sup>",
            'deleteAccount' => "Demander la suppression du compte<br /><sup>Votre compte sera supprimé sous 7 jours</sup>",
            'reloadView' => "Rafraichir la Vue<br /><sup>Si cette dernière est buguée</sup>",
            'incognitoMode' => "Mode Incognito (PNJ)<br /><sup>Invisible sur la carte et dans les évènements</sup>",
            'anonymeMode' => "Mode Incognito/Anonyme (PNJ)<br /><sup>Non trouvable dans les recherches de destinataires</sup>",
        );

        $db = new Db();
        $sessionManager = new TutorialSessionManager($db);
        $hasCompletedTutorial = $sessionManager->hasCompletedBefore($player->id);

        // Replay is for a player who finished it, while the tutorial is open to them.
        // NPCs (negative ids) never get it: isEnabledForPlayer() refuses them.
        if ($hasCompletedTutorial && TutorialFeatureFlag::isEnabledForPlayer($player->id)) {
            $options['showTuto'] = "Rejouer le tutoriel";
        }

        return $options;
    }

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
     * The profile's rows as data, in their order: each option's key, its
     * label (the game's markup), what its second cell holds (`kind`) and
     * what that needs: a toggle and whether it is on, a picture, the
     * next turn's window, whether the character is an NPC. In the HUD
     * panel the message of the day and the story go (edited elsewhere),
     * and the board's animations follow « noMask ». A player never sees
     * the NPCs' incognito options.
     *
     * @param array<string, string> $options buildOptions()
     * @return list<array{key: string, kind: string, label: string, checked?: bool, image?: string, npc?: bool,
     *     nextTurn?: array{moved: bool, min: string, max: string}}>
     */
    public static function rows(Player $player, array $options, bool $hudPanel = false): array
    {
        if ($hudPanel) {
            unset($options['changeMdj'], $options['changeStory']);
        }
        $on = array_flip($player->get_options());
        $window = self::nextTurnWindow($player);
        $kinds = ['changePortrait' => 'portrait', 'changeAvatar' => 'avatar', 'changeMdj' => 'mdj', 'changeStory' => 'story',
            'nextTurn' => 'nextTurn', 'showTuto' => 'tutorial', 'changeMail' => 'mail'];
        $rows = [];
        foreach ($options as $k => $label) {
            if (($k == 'incognitoMode' || $k == 'anonymeMode') && $player->id >= 0) {
                continue;
            }
            $row = ['key' => $k, 'kind' => $kinds[$k] ?? 'toggle', 'label' => $label];
            $rows[] = array_replace($row, match ($row['kind']) {
                'toggle' => ['checked' => isset($on[$k])],
                'portrait' => ['image' => (string) $player->data->mini],
                'avatar' => ['image' => (string) $player->data->avatar],
                'mail' => ['npc' => $player->id <= 0],
                'nextTurn' => ['nextTurn' => [
                    'moved' => !empty($player->data->nextTurnRescheduled),
                    'min' => date('Y-m-d\TH:i', $window['min']),
                    'max' => date('Y-m-d\TH:i', $window['max']),
                ]],
                'mdj' => ['label' => 'Modifier son MDJ<br /><sup>' . explode("\n", $player->data->text)[0] . ' [...]</sup>'],
                'story' => ['label' => 'Modifier son Histoire<br /><sup>' . explode("\n", $player->data->story)[0] . ' [...]</sup>'],
                default => [],
            });
            if ($k == 'noMask' && $hudPanel) {
                $rows[] = ['key' => 'animation', 'kind' => 'animation', 'label' => 'Animations du plateau<br /><sup>Eau, lave et météo, pour ce navigateur</sup>'];
            }
        }

        return $rows;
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


        foreach (self::rows($player, $options, $hudPanel) as $row) {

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
