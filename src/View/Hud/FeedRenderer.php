<?php

namespace App\View\Hud;

use App\Service\PlayerService;
use Classes\Log;
use Classes\Player;
use App\View\HtmlTree;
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
    /**
     * The messages of the day as data, newest first: the player's current
     * one can be edited (its id and raw text come along), the text is a
     * rich text tree (Str::richTextTree).
     *
     * @return list<array{logId: int, own: bool, author: array{id: int, name: string}, text: list<mixed>, raw: string, when: string}>
     */
    public static function mdjData(Player $player): array
    {
        $player->getCoords();
        $playerService = new PlayerService($player->id);
        $items = [];
        $currentFound = false;
        foreach (Log::get($player, THREE_DAYS, 'mdj') ?: [] as $e) {
            $own = !$currentFound && (int) $e->player_id === (int) $player->id;
            $currentFound = $currentFound || $own;
            $raw = self::mdjRaw((string) $e->hiddenText);
            $items[] = [
                'logId' => (int) $e->id,
                'own' => $own,
                'author' => self::author($playerService, (int) $e->player_id),
                'text' => Str::richTextTree($raw),
                'raw' => $own ? $raw : '',
                'when' => self::humanDate((int) $e->time),
            ];
        }

        return $items;
    }

    /**
     * The events seen as data, newest first, with the last log id the feed
     * is current to: each its stored text as a tree (HtmlTree), and the
     * action's detail when the reader shows them.
     *
     * @return array{lastLogId: int, items: list<array{time: int, own: bool, outcome: ?string, type: string, text: list<mixed>, detail: ?list<mixed>, author: array{id: int, name: string}, when: string, plan: string}>}
     */
    public static function eventsData(Player $player): array
    {
        $player->getCoords();
        $playerService = new PlayerService($player->id);
        $showDetails = (bool) $player->have_option('showActionDetails');
        $items = [];
        foreach (Log::get($player, THREE_DAYS, 'light') ?: [] as $e) {
            $hidden = (string) $e->hiddenText;
            $planJson = plans()->read($e->plan);
            $items[] = [
                'time' => (int) $e->time,
                'own' => (int) $e->player_id === (int) $player->id,
                'outcome' => $showDetails ? self::outcome($hidden) : null,
                'type' => (string) $e->type,
                'text' => HtmlTree::of((string) $e->text),
                'detail' => $showDetails && $hidden !== '' ? HtmlTree::of(self::detailBody($hidden)) : null,
                'author' => self::author($playerService, (int) $e->player_id),
                'when' => self::humanDate((int) $e->time),
                'plan' => is_object($planJson) ? (string) $planJson->name : '?',
            ];
        }

        return ['lastLogId' => Log::lastId(), 'items' => $items];
    }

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
                ? ' data-log-id="' . (int) $e->id . '" data-text="' . htmlspecialchars(self::mdjRaw((string) $e->hiddenText), ENT_QUOTES) . '"'
                : '';
            $editBtn = $own
                ? '<button type="button" class="hud-mdj-edit" title="Modifier"><span class="ra ra-quill-ink"></span></button>'
                : '';

            echo '<div class="hud-feed-item hud-feed-item--mdj"' . $editAttrs . '>'
                . '<strong>' . self::authorName($playerService, (int) $e->player_id) . '</strong>' . $editBtn
                . '<div class="hud-mdj-text">' . self::mdjBody((string) $e->hiddenText) . '</div>'
                . '<div class="hud-feed-meta">' . self::humanDate((int) $e->time) . '</div>'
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
            . ' · ' . self::humanDate((int) $e->time)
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
        return Str::richText(self::mdjRaw($hiddenText));
    }

    /** The player's text without our envelope; unexpected markup is stripped. */
    private static function mdjRaw(string $hiddenText): string
    {
        if (preg_match('#^<div class="action-details">(.*)</div>$#s', $hiddenText, $m) === 1) {
            return $m[1];
        }

        return strip_tags($hiddenText);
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
            . self::detailBody($hiddenText)
            . '</details>';
    }

    /**
     * An action's stored result, for the feed: the embedded <style> hid
     * .action-details wherever the text is put back, so it goes and the
     * class is renamed, as renderMdj() does. The scripts go too: the
     * result as it was shown (ObstacleCondition draws the line of fire)
     * would run again on every load.
     */
    private static function detailBody(string $hiddenText): string
    {
        $body = str_replace(
            ['<style>.action-details{display: none;}</style>', 'class="action-details"'],
            ['', 'class="hud-feed-detail-body"'],
            $hiddenText
        );

        return preg_replace('#<script\b.*?</script>#is', '', $body) ?? $body;
    }

    /**
     * Teinte réussite / échec : le détail d'action (hiddenText)
     * commence par le verdict — l'entrée du flux prend un lavis aux
     * couleurs de l'affichage historique (bleu réussite, rouge échec,
     * orangé impossible).
     */
    private static function outcomeClass(string $hiddenText): string
    {
        $outcome = self::outcome($hiddenText);

        return $outcome === null ? '' : ' hud-feed-item--' . $outcome;
    }

    /** ok, ko, na (impossible) from the verdict the stored result starts with, or null */
    private static function outcome(string $hiddenText): ?string
    {
        return match (true) {
            $hiddenText === '' => null,
            str_contains($hiddenText, 'Réussite') => 'ok',
            str_contains($hiddenText, 'Echec') || str_contains($hiddenText, 'Échec') => 'ko',
            str_contains($hiddenText, 'Impossible') => 'na',
            default => null,
        };
    }

    /** @return array{id: int, name: string} */
    private static function author(PlayerService $playerService, int $playerId): array
    {
        $author = $playerService->GetPlayer($playerId);
        $author->get_data(false);

        return ['id' => (int) $author->id, 'name' => (string) $author->data->name];
    }

    private static function authorName(PlayerService $playerService, int $playerId): string
    {
        $author = self::author($playerService, $playerId);

        return '<a href="infos.php?targetId=' . $author['id'] . '">' . $author['name'] . '</a>';
    }

    /** Même humanisation de date que logs.php (Aujourd'hui / Hier / d/m/Y). */
    private static function humanDate(int $time): string
    {
        $date = date('d/m/Y', $time);

        if ($date == date('d/m/Y', time())) {
            $date = 'Aujourd\'hui';
        } elseif ($date == date('d/m/Y', time() - 86400)) {
            $date = 'Hier';
        }

        return $date . ' à ' . date('H:i', $time);
    }
}
