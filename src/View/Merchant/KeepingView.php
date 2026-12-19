<?php

namespace App\View\Merchant;

use App\Service\ItemKeepingService;
use App\View\ExchangePanesView;
use Classes\Player;

/**
 * The keeping counter of a building: what the player holds on one side,
 * what the counter keeps for them on the other. Entrusting costs the next
 * price, taking back is free. Its words come from the building type's
 * keeping rules.
 */
final class KeepingView
{
    public static function render(Player $player, Player $target): void
    {
        $keeping = new ItemKeepingService();
        $target->get_data();
        $rules = $keeping->rulesFor((string) ($target->data->race ?? ''));
        if ($rules === null) {
            echo '<p>On ne confie rien ici.</p>';

            return;
        }
        $keptIds = $keeping->keptExemplars((int) $player->id);
        [$kept, $held] = [[], []];
        foreach ($keeping->heldExemplars((int) $player->id) as $row) {
            in_array((int) $row['entity_id'], $keptIds, true) ? $kept[] = $row : $held[] = $row;
        }
        $full = count($keptIds) >= $rules['slots'];
        $price = $keeping->nextPrice($rules, count($keptIds));

        echo '<h1>' . htmlspecialchars((string) $target->data->name, ENT_QUOTES) . '</h1>';
        echo '<p>Jusqu\'à ' . $rules['slots'] . ' objets confiés ici ne tombent pas et ne s\'usent pas à votre mort. '
            . ($full ? 'Vous en avez déjà confié ' . $rules['slots'] . '.' : 'Le prochain vous coûtera ' . $price['n'] . ' × ' . htmlspecialchars($price['label'], ENT_QUOTES) . '.')
            . ' Les reprendre ne coûte rien.</p>';

        ExchangePanesView::openPanes();
        ExchangePanesView::pane('Vos objets', ['stacks' => [], 'exemplars' => $held], $full ? '' : 'keep', 'Confier →');
        ExchangePanesView::pane(htmlspecialchars($rules['label'], ENT_QUOTES) . ' (' . count($kept) . '/' . $rules['slots'] . ')', ['stacks' => [], 'exemplars' => $kept], 'release', '← Reprendre');
        ExchangePanesView::closePanes();

        echo ExchangePanesView::script(
            'api/keeping/flows.php',
            ['targetId' => (int) $target->id],
            'merchant.php?targetId=' . (int) $target->id . '&keep',
            (string) $target->data->name
        );
    }
}
