<?php

namespace App\View\Inventory;

use App\Factory\PlayerFactory;
use Classes\Market;
use Classes\Player;

class BankView
{
    public static function renderBank(?Market $market=null, ?Player $target=null): void
    {
        $player = PlayerFactory::active();

        /* L'écran du coffre en banque : le MÊME motif à deux volets que
         * le contenant (ExchangePanesView) — sac d'un côté, coffre de
         * l'autre, chaque ligne se déplace. Au guichet ($target), les
         * gestes postent sur api/bank/flows.php ; à distance
         * (inventory.php?bank), consultation seule. */
        $container = new \App\Service\ContainerService();
        $bank = new \App\Service\BankService();

        echo '<h1>Banque</h1>';
        echo '<sup>Votre Or en Banque augmente de ' . BANK_PCT . '% chaque jour passé sans combattre.</sup>';

        $atCounter = $target !== null;
        $bagGauge = ' (' . $container->lineCountOf((int) $player->id)
            . (($capacity = $container->capacityOf((int) $player->id)) !== null ? '/' . $capacity : '') . ')';

        $bagContents = $container->contentsOf((int) $player->id);
        $bankContents = $bank->contentsOf((int) $player->id);

        /* Filtre d'objets au-dessus des volets, seulement s'il y a de quoi
         * filtrer. Id stable : la valeur saisie survit au rechargement du
         * panneau après chaque geste (AooItemFilter.values). */
        if ($bagContents['stacks'] !== [] || $bagContents['exemplars'] !== []
            || $bankContents['stacks'] !== [] || $bankContents['exemplars'] !== []
        ) {
            echo '<div class="item-filter-bar">'
                . '<input type="search" class="item-filter" id="bank-filter"'
                . ' data-item-filter=".exchange-panes .exchange-pane tr[data-filter-text]"'
                . ' placeholder="Filtrer…" autocomplete="off"></div>'
                . '<script src="js/item-filter.js?v=20261225"></script>';
        }

        \App\View\ExchangePanesView::openPanes();
        \App\View\ExchangePanesView::pane(
            'Sac' . $bagGauge,
            $bagContents,
            $atCounter ? 'deposit' : '',
            'Déposer →'
        );
        \App\View\ExchangePanesView::pane(
            'Coffre en banque',
            $bankContents,
            $atCounter ? 'withdraw' : '',
            '← Retirer'
        );
        \App\View\ExchangePanesView::closePanes();

        if ($atCounter) {
            echo \App\View\ExchangePanesView::script(
                'api/bank/flows.php',
                ['targetId' => (int) $target->id],
                'load_merchant.php?targetId=' . (int) $target->id . '&bank',
                'Marchand'
            );
        } else {
            echo '<p><sup>Allez au guichet d\'une banque pour déposer ou retirer.</sup></p>';
        }
    }
}
