<?php

namespace App\View\Merchant;

use App\Service\CharonService;
use App\View\ExchangePanesView;
use Classes\Player;

/**
 * Charon's counter, at his pavilion: what the player holds on one side,
 * what Charon keeps for them on the other. Entrusting costs the next price,
 * taking back is free.
 */
final class CharonView
{
    public static function render(Player $player, Player $target): void
    {
        $charon = new CharonService();
        $pledged = $charon->pledgedExemplars((int) $player->id);
        [$kept, $held] = [[], []];
        foreach ($charon->heldExemplars((int) $player->id) as $row) {
            in_array((int) $row['entity_id'], $pledged, true) ? $kept[] = $row : $held[] = $row;
        }
        $full = count($pledged) >= CharonService::MAX_PLEDGES;
        $price = $charon->nextPrice(count($pledged));

        echo '<h1>Pavillon de Charon</h1>';
        echo '<p>Charon garde jusqu\'à ' . CharonService::MAX_PLEDGES . ' objets : ils ne tombent pas et ne s\'usent pas à votre mort. '
            . ($full ? 'Il en garde déjà ' . CharonService::MAX_PLEDGES . '.' : 'Le prochain vous coûtera ' . $price['n'] . ' × ' . htmlspecialchars($price['label'], ENT_QUOTES) . '.')
            . ' Les reprendre ne coûte rien.</p>';

        ExchangePanesView::openPanes();
        ExchangePanesView::pane('Vos objets', ['stacks' => [], 'exemplars' => $held], $full ? '' : 'pledge', 'Confier →');
        ExchangePanesView::pane('Gardés par Charon (' . count($kept) . '/' . CharonService::MAX_PLEDGES . ')', ['stacks' => [], 'exemplars' => $kept], 'release', '← Reprendre');
        ExchangePanesView::closePanes();

        echo ExchangePanesView::script(
            'api/charon/pledge.php',
            ['targetId' => (int) $target->id],
            'merchant.php?targetId=' . (int) $target->id . '&charon',
            'Charon'
        );
    }
}
