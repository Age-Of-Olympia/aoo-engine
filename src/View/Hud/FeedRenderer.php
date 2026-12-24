<?php

namespace App\View\Hud;

use App\ReadModel\Feeds;
use App\Service\PlayerService;
use Classes\Log;
use Classes\Player;
use Classes\Str;

/**
 * Rendu des flux du panneau latéral du HUD.
 *
 * Lecture seule, aucune nouvelle donnée — le flux « Général »
 * réutilise les messages du jour (players_logs, type mdj) et le flux
 * « Événements » la perception (type light), exactement comme logs.php.
 * Le vrai chat (saisie, transport) viendra dans une phase ultérieure.
 */
final class FeedRenderer
{

    public static function renderMdj(Player $player): string
    {
        $player->getCoords();
        $logs = Log::get($player, THREE_DAYS, 'mdj');

        if (empty($logs)) {
            return '<p class="hud-feed-empty">Aucun message du jour récent.</p>';
        }

        $playerService = new PlayerService($player->id);

        ob_start();
        $currentFound = false;
        foreach ($logs as $e) {
            /* Only the player's CURRENT message can be edited: the past
             * stays as written. Feed is newest first, so the first own
             * row is it. Raw text travels with it for js/hud.js. */
            $own = !$currentFound && (int) $e->player_id === (int) $player->id;
            $currentFound = $currentFound || $own;
            $editAttrs = $own
                ? ' data-log-id="' . (int) $e->id . '" data-text="' . htmlspecialchars(Feeds::mdjRaw((string) $e->hiddenText), ENT_QUOTES) . '"'
                : '';
            $editBtn = $own
                ? '<button type="button" class="hud-mdj-edit" title="Modifier"><span class="ra ra-quill-ink"></span></button>'
                : '';

            echo '<div class="hud-feed-item hud-feed-item--mdj"' . $editAttrs . '>'
                . '<strong>' . self::authorName($playerService, (int) $e->player_id) . '</strong>' . $editBtn
                . '<div class="hud-mdj-text">' . self::mdjBody((string) $e->hiddenText) . '</div>'
                . '<div class="hud-feed-meta">' . Feeds::humanDate((int) $e->time) . '</div>'
                . '</div>';
        }

        return Str::minify(ob_get_clean());
    }

    /**
     * data-log-id: the feed is current up to that log, a step that finds
     * nothing newer to show leaves it as is (MoveResponseView).
     */
    public static function renderEvents(Player $player): string
    {
        $player->getCoords();
        $mark = ' data-log-id="' . Log::lastId() . '"';
        $logs = Log::get($player, THREE_DAYS, 'light');

        if (empty($logs)) {
            return '<p class="hud-feed-empty"' . $mark . '>Aucun évènement récent.</p>';
        }

        $playerService = new PlayerService($player->id);

        ob_start();
        foreach ($logs as $e) {
            echo self::renderEventItem($playerService, $player, $e);
        }

        /* Le seul accès à la page complète était une icône de livre
         * sans libellé, coincée dans la barre d'onglets : son intitulé
         * ne vivait que dans un title, invisible au tactile. Un pied de
         * flux le dit en toutes lettres. */
        echo '<a class="hud-feed-all" href="logs.php?light"' . $mark . '>Tout voir</a>';

        return Str::minify(ob_get_clean());
    }

    /** One feed item — shared with the death screen, which lists the same rows. */
    public static function renderEventItem(PlayerService $playerService, Player $viewer, object $e): string
    {
        $planJson = plans()->read($e->plan);
        $planName = is_object($planJson) ? $planJson->name : '?';

        /* data-time : js/hud.js s'en sert pour le compteur d'évènements
         * non lus (comparaison au dernier passage, localStorage).
         * data-own : nos propres actions ne comptent pas comme non
         * lues — seul ce que les autres nous font mérite le badge. */
        $isOwn = ((int) $e->player_id === (int) $viewer->id);
        $showActionDetails = (bool) $viewer->have_option('showActionDetails');
        $own = $isOwn ? ' data-own="1"' : '';

        return '<div class="hud-feed-item' . self::outcomeClass($showActionDetails ? (string) $e->hiddenText : '') . '" data-time="' . (int) $e->time . '"' . $own . '>'
            . '<span class="log-' . $e->type . '">' . $e->text . '</span>'
            . self::renderDetail($showActionDetails, (string) $e->hiddenText)
            . '<div class="hud-feed-meta">'
            . self::authorName($playerService, (int) $e->player_id)
            . ' · ' . Feeds::humanDate((int) $e->time)
            . ' · ' . $planName
            . '</div>'
            . '</div>';
    }

    /**
     * Le texte d'un message du jour, sorti de son enveloppe de journal.
     *
     * Il est stocké dans hiddenText, concaténé brut dans un
     * div.action-details au moment de la publication
     * (scripts/account/mdj.php) : c'est de la saisie joueur, elle doit
     * passer par la liste blanche avant d'atteindre l'écran de qui que
     * ce soit. L'enveloppe, elle, est de notre fait — on la retire pour
     * n'assainir que ce que le joueur a écrit, puis on la remplace par
     * la classe visible du flux.
     */
    private static function mdjBody(string $hiddenText): string
    {
        return Str::richText(Feeds::mdjRaw($hiddenText));
    }

    /**
     * Détail d'une action (verdict, jets de dés, coûts), repliable.
     *
     * Le flux simplifié n'en montrait rien : le joueur croyait
     * l'information supprimée et devait ouvrir la page complète pour
     * la retrouver — c'est ce qui lui faisait juger la fenêtre
     * « perfectible ». Le détail revient donc là où il est lu, replié
     * par défaut pour ne pas rendre le flux bavard.
     *
     * Affiché selon la préférence du lecteur : les témoins qui l'activent
     * peuvent consulter les détails des évènements visibles dans leur journal.
     */
    private static function renderDetail(bool $showDetails, string $hiddenText): string
    {
        if (!$showDetails || $hiddenText === '') {
            return '';
        }

        return '<details class="hud-feed-detail">'
            . '<summary>Détails</summary>'
            . Feeds::detailBody($hiddenText)
            . '</details>';
    }

    /**
     * Teinte réussite / échec : le détail d'action (hiddenText)
     * commence par le verdict — l'entrée du flux prend un lavis aux
     * couleurs de l'affichage historique (bleu réussite, rouge échec,
     * orangé impossible).
     */
    private static function outcomeClass(string $hiddenText): string
    {
        $outcome = Feeds::outcome($hiddenText);

        return $outcome === null ? '' : ' hud-feed-item--' . $outcome;
    }

    private static function authorName(PlayerService $playerService, int $playerId): string
    {
        $author = Feeds::author($playerService, $playerId);

        return '<a href="infos.php?targetId=' . $author['id'] . '">' . $author['name'] . '</a>';
    }

}
