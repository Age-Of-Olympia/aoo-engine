<?php

namespace App\ReadModel;

use App\ReadModel\HtmlTree;
use App\Service\PlayerService;
use Classes\Log;
use Classes\Player;
use Classes\Str;

/** The messages of the day and the events around a character. */
final class Feeds
{
    /**
     * The messages of the day as data, newest first: the player's current
     * one can be edited (its id and raw text come along), the text is a
     * rich text tree (Str::richTextTree).
     *
     * @return list<array{logId: int, own: bool, author: array{id: int, name: string}, text: list<mixed>, raw: string, when: string}>
     */
    public static function messages(Player $player): array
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
    public static function events(Player $player): array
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

    /** @return array{id: int, name: string} */
    public static function author(PlayerService $playerService, int $playerId): array
    {
        $author = $playerService->GetPlayer($playerId);
        $author->get_data(false);

        return ['id' => (int) $author->id, 'name' => (string) $author->data->name];
    }

    /**
     * An action's stored result, for the feed: the embedded <style> hid
     * .action-details wherever the text is put back, so it goes and the
     * class is renamed, as renderMdj() does. The scripts go too: the
     * result as it was shown (ObstacleCondition draws the line of fire)
     * would run again on every load.
     */
    public static function detailBody(string $hiddenText): string
    {
        $body = str_replace(
            ['<style>.action-details{display: none;}</style>', 'class="action-details"'],
            ['', 'class="hud-feed-detail-body"'],
            $hiddenText
        );

        return preg_replace('#<script\b.*?</script>#is', '', $body) ?? $body;
    }

    /** Même humanisation de date que logs.php (Aujourd'hui / Hier / d/m/Y). */
    public static function humanDate(int $time): string
    {
        $date = date('d/m/Y', $time);

        if ($date == date('d/m/Y', time())) {
            $date = 'Aujourd\'hui';
        } elseif ($date == date('d/m/Y', time() - 86400)) {
            $date = 'Hier';
        }

        return $date . ' à ' . date('H:i', $time);
    }

    /** The player's text without our envelope; unexpected markup is stripped. */
    public static function mdjRaw(string $hiddenText): string
    {
        if (preg_match('#^<div class="action-details">(.*)</div>$#s', $hiddenText, $m) === 1) {
            return $m[1];
        }

        return strip_tags($hiddenText);
    }

    /** ok, ko, na (impossible) from the verdict the stored result starts with, or null */
    public static function outcome(string $hiddenText): ?string
    {
        return match (true) {
            $hiddenText === '' => null,
            str_contains($hiddenText, 'Réussite') => 'ok',
            str_contains($hiddenText, 'Echec') || str_contains($hiddenText, 'Échec') => 'ko',
            str_contains($hiddenText, 'Impossible') => 'na',
            default => null,
        };
    }
}
