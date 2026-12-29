/*
 * The grid of the player's own inventory (InventoryView::gridHtml): picking a square
 * shows it on the card. js/inventUi.js fills the card and names its button, bound first;
 * this adds the name, the stats, and hides the buttons that would do nothing.
 * Direct binding: the script runs again with each panel load.
 */
$(document).ready(function () {
    'use strict';

    var $grid = $('.inventory-grid');
    var $cells = $grid.find('.item-case');
    var $card = $grid.find('.inventory-card');

    if (!$cells.length) {
        $card.hide();
        return;
    }

    function button(action) {
        return $card.find('.action[data-action="' + action + '"]');
    }

    var narrow = window.matchMedia('(max-width: 700px)').matches;

    $cells.click(function () {
        var $cell = $(this);
        /* On a phone the card lies over the bags: a second tap puts it away */
        var closes = narrow && $cell.attr('aria-pressed') === 'true';
        $card.toggle(!closes);
        var worn = window.rowEquipped;

        $cells.attr('aria-pressed', 'false');
        $cell.attr('aria-pressed', closes ? 'false' : 'true');
        window.aooPickedItem = closes ? null : { cell: this.id, item: $cell.data('id') };

        $card.find('.inventory-card-name').html($cell.find('.item-cell-name').html());
        $card.find('.inventory-card-stats').html($cell.find('.item-cell-stats').html());
        if (worn) {
            $card.find('.preview-n').text('Porté : ' + $cell.find('.item-cell-slot').text());
        }
        button('use').toggle(worn || !!window.useKind || window.type === 'constructible');
        /* What is worn comes off first; crafting only takes from a pile */
        button('drop').toggle(!worn);
        button('craft').toggle(!worn && !window.instanceId);
    });

    /* After an action the panel loads again: stay on the same item, even once it has changed bag */
    var last = window.aooPickedItem || {};
    var $again = $cells.filter(function () { return this.id === String(last.cell); });
    if (!$again.length) {
        $again = $cells.filter(function () { return $(this).data('id') === last.item; });
    }
    if ($again.length || !narrow) {
        ($again.length ? $again : $cells).first().trigger('click');
    } else {
        $card.hide();
    }
});
