<?php

namespace App\View;

use App\Factory\PlayerFactory;
use Classes\Exchange;
use Classes\Player;

/** Tells a player, once, that someone offered them an exchange, on either board's page. */
final class ExchangePromptView
{
    /** Offers told, kept in the session */
    private const REMEMBERED = 100;

    public static function render(Player $player): void
    {
        $seen = $_SESSION['playerExchangePromptSeen'] ?? [];
        $seen = is_array($seen) ? array_map('intval', $seen) : [];
        foreach (Exchange::get_open_exchanges((int) $player->id) as $offer) {
            if ($offer->exchangeType !== 'player' || (int) $offer->targetId !== (int) $player->id
                || (int) $offer->targetOk === 1 || in_array((int) $offer->id, $seen, true)) {
                continue;
            }
            $_SESSION['playerExchangePromptSeen'] = array_slice([...$seen, (int) $offer->id], -self::REMEMBERED);
            $sender = PlayerFactory::legacy((int) $offer->playerId);
            $sender->get_data();
            echo self::prompt((string) $sender->data->name, 'give.php?targetId=' . (int) $sender->id . '&exchangeId=' . (int) $offer->id);

            // One at a time: the next at the next visit
            return;
        }
    }

    private static function prompt(string $sender, string $url): string
    {
        return '<div id="player-exchange-prompt" role="dialog" aria-modal="true" class="tx-overlay">'
            . '<div class="tx-overlay-box">'
            . '<p>' . htmlspecialchars($sender, ENT_QUOTES, 'UTF-8') . ' vous a proposé un échange.</p>'
            . '<button type="button" id="player-exchange-prompt-dismiss">Plus tard</button> '
            . '<button type="button" id="player-exchange-prompt-open">Voyons voir ça</button>'
            . '</div></div>'
            . '<script>(function(){var prompt=document.getElementById("player-exchange-prompt");'
            . 'document.getElementById("player-exchange-prompt-dismiss").addEventListener("click",function(){prompt.remove();});'
            . 'document.getElementById("player-exchange-prompt-open").addEventListener("click",function(){var url=' . json_encode($url, JSON_THROW_ON_ERROR) . ';'
            . 'prompt.remove();if(typeof window.hudNavigate==="function"){window.hudNavigate(url);}else{window.location.href=url;}});})();</script>';
    }
}
