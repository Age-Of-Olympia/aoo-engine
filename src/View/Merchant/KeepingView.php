<?php

namespace App\View\Merchant;

use App\Service\ItemKeepingService;
use App\View\ExchangePanesView;
use Classes\Player;

/**
 * The keeping counter of a building: what the player may hand over on one
 * side, what is registered or deposited on the other, at the prices and in
 * the mode of the building type's keeping rules.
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
        $deposit = $rules['mode'] === ItemKeepingService::DEPOSIT;
        $playerId = (int) $player->id;
        if ($deposit) {
            $kept = $keeping->depositedRows($playerId, (int) $target->id);
            $held = $keeping->heldExemplars($playerId, $rules);
        } else {
            $kept = $keeping->registeredRows($playerId);
            $keptIds = array_map(fn (array $row): int => (int) $row['entity_id'], $kept);
            $held = array_values(array_filter($keeping->heldExemplars($playerId, $rules), fn (array $row): bool => !in_array((int) $row['entity_id'], $keptIds, true)));
        }
        $full = count($kept) >= $rules['slots'];
        $price = $keeping->nextPrice($rules, count($kept));
        $release = $keeping->releasePrice($rules);
        $cost = static fn (array $p): string => $p['n'] . ' × ' . htmlspecialchars($p['label'], ENT_QUOTES);

        echo '<h1>' . htmlspecialchars((string) $target->data->name, ENT_QUOTES) . '</h1>';
        echo '<p>' . ($deposit
                ? 'Ce bâtiment garde jusqu\'à ' . $rules['slots'] . ' objets pour vous. '
                : 'Jusqu\'à ' . $rules['slots'] . ' objets enregistrés ici ne tombent pas et ne s\'usent pas à votre mort. ')
            . ($rules['equipment_only'] ? 'Seul l\'équipement est accepté. ' : '')
            . ($full ? 'Vous en avez déjà ' . ($deposit ? 'déposé ' : 'enregistré ') . $rules['slots'] . '.' : 'Le prochain vous coûtera ' . $cost($price) . '.')
            . ' ' . ($deposit ? 'Reprendre' : 'Désenregistrer') . ' un objet '
            . ($release['n'] > 0 ? 'coûte ' . $cost($release) . '.' : 'ne coûte rien.')
            . '</p>';

        ExchangePanesView::openPanes();
        ExchangePanesView::pane($deposit ? 'Votre sac' : 'Vos objets', ['stacks' => [], 'exemplars' => $held], $full ? '' : 'keep', $deposit ? 'Confier →' : 'Enregistrer →');
        ExchangePanesView::pane(htmlspecialchars($rules['label'], ENT_QUOTES) . ' (' . count($kept) . '/' . $rules['slots'] . ')', ['stacks' => [], 'exemplars' => $kept], 'release', $deposit ? '← Reprendre' : '← Désenregistrer');
        ExchangePanesView::closePanes();

        echo ExchangePanesView::script(
            'api/keeping/flows.php',
            ['targetId' => (int) $target->id],
            'merchant.php?targetId=' . (int) $target->id . '&keep',
            (string) $target->data->name
        );
    }
}
