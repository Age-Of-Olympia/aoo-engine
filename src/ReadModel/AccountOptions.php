<?php

namespace App\ReadModel;

use App\Service\TurnScheduleService;
use App\Tutorial\TutorialFeatureFlag;
use App\Tutorial\TutorialSessionManager;
use Classes\Db;
use Classes\Player;

/** The options of the profile and what each row says. */
final class AccountOptions
{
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

    /**
     * Construit la liste des options affichables/basculables du profil.
     *
     * @return array<string, string> clé d'option => libellé HTML
     */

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
            'hideReachRadar' => "Masquer le radar de portée<br /><sup>Avant de confirmer un tir, un sort ou un saut, le radar colore les cases jusqu'à la cible : vert si vos dés atteignent toujours le seuil, orange si cela dépend du jet, rouge s'ils ne l'atteignent jamais. La défense de la cible n'est pas prise en compte.</sup>",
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
}
