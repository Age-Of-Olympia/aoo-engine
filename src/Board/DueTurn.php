<?php

namespace App\Board;

use App\Service\TurnProcessingService;
use App\View\DeathView;
use Classes\Player;

/**
 * The turn that starts with what the player just did, when one fell due:
 * one may play for hours without loading the page. Only a gesture starts it;
 * the board's polls never do, so that no turn starts unseen.
 */
final class DueTurn
{
    /**
     * @return array{died: bool, next: string, lines: list<string>}|null the turn started, for the board to announce;
     *                                                                   `died`: the losses of the turn before killed the character
     */
    public static function start(int $playerId, TurnProcessingService $turns = new TurnProcessingService()): ?array
    {
        // Read anew: the gesture changed the character
        $player = new Player($playerId);
        try {
            $died = DeathView::isPending($player);
            $recap = $died ? null : $turns->processIfDue($player);
        } catch (\Throwable $e) {
            // The gesture is done, and must not be told as failed: the turn waits for the next one
            error_log('[turn] ' . $e);

            return null;
        }
        if ($died || !empty($recap->death)) {
            return ['died' => true, 'next' => '', 'lines' => []];
        }
        if ($recap === null) {
            return null;
        }

        $lines = [];
        foreach ($recap->rows as [, $label, $gain]) {
            $lines[] = $label . ' : ' . $gain;
        }
        array_push($lines, ...$recap->wearRecap);

        return ['died' => false, 'next' => date('d/m/Y à H:i', $recap->nextTurnTime), 'lines' => array_map(self::text(...), $lines)];
    }

    /** The recap is written in light HTML; an icon leaves a space behind it. */
    private static function text(string $html): string
    {
        return str_replace('( ', '(', html_entity_decode(strip_tags($html)));
    }
}
