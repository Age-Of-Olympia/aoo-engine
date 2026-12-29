<?php

namespace App\View\Inventory;

use App\Factory\PlayerFactory;
use App\ReadModel\Inventory;
use App\Service\ContainerService;
use App\Service\EquipmentSlotService;
use App\Tutorial\TutorialHelper;
use App\View\AssetTableView;
use Classes\Item;
use Classes\Ui;

class InventoryView
{
    private const VERSION = '20261230b';

    /** A bag this small shows its free lines, one empty square each. */
    private const SHOWS_FREE_LINES_UP_TO = 12;

    /**
     * @param bool $grid the player's own inventory: a grid of pictures. The counters
     *                   (bank, market) keep the list, with their own buttons.
     */
    public static function renderInventory(bool $grid = false): void
    {
        $player = PlayerFactory::legacy(TutorialHelper::getActivePlayerId());
        $itemList = Item::get_item_list($player->id);
        $sections = Inventory::sections((int) $player->id, $itemList);

        /* Compteurs d'Actions d'Équipement et de Consommable : ces caracs
         * n'apparaissent pas dans le nouveau HUD (pilules et page
         * d'amélioration les ignorent), on les affiche là où elles
         * servent — équiper/déséquiper, consommer un objet. */
        $caracsMax = $player->get_caracsJson();
        $poolInfo = '';
        foreach (['ae' => 'Actions d\'équipement', 'ac' => 'Actions de consommable'] as $pool => $label) {
            $poolInfo .= '<span class="inventory-' . $pool . '" style="float: left; line-height: 28px; margin-right: 12px;"'
                . ' flow="right" tooltip="' . CARACS_TXT_LONG[$pool] . '">'
                . $label . ' : ' . $player->getRemaining($pool) . '/' . ($caracsMax->$pool ?? 0)
                . '</span>';
        }

        echo $grid ? self::gridHtml($itemList, $sections, $poolInfo) : self::listHtml($itemList, $sections, $poolInfo);
        echo '
<script>
window.freeEmp = ' . Item::get_free_emplacement($player) . ';
window.aeLeft = ' . $player->getRemaining('ae') . ';
window.aLeft = ' . $player->getRemaining('a') . ';
window.acLeft = ' . $player->getRemaining('ac') . ';
window.hasFaction = ' . ((string) ($player->get_data(false)->faction ?? '') !== '' ? 'true' : 'false') . ';
</script>
';
        echo self::ownAssetsHtml((int) $player->id);
        echo '<script src="js/progressive_loader.js?v=20260716"></script>'
            . '<script src="js/inventory.js?v=20261229"></script>'
            . ($grid ? '<script src="js/inventory-grid.js?v=' . self::VERSION . '"></script>' : '');
    }

    /**
     * @param array<object> $itemList
     * @param list<array{worn: bool, title: string, purpose: string, icon: string, used: int, lines: int|null, rows: array<object>}> $sections
     */
    private static function listHtml(array $itemList, array $sections, string $poolInfo): string
    {
        $titled = [];
        foreach ($sections as $section) {
            if ($section['worn'] && $section['rows'] === []) {
                continue;
            }
            $gauge = $section['worn'] ? '' : ' (' . $section['used'] . ($section['lines'] === null ? '' : '/' . $section['lines']) . ' lignes)';
            $title = htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8') . $gauge;
            $titled[$title] = ($titled[$title] ?? []) + $section['rows'];
        }

        return Ui::print_inventory($itemList, $poolInfo, $titled);
    }

    /**
     * One block per bag, one square per item; the card shows the picked one and
     * its buttons (js/inventUi.js fills it, js/inventory.js acts, js/inventory-grid.js picks).
     *
     * @param array<object> $itemList
     * @param list<array{worn: bool, title: string, purpose: string, icon: string, used: int, lines: int|null, rows: array<object>}> $sections
     */
    private static function gridHtml(array $itemList, array $sections, string $poolInfo): string
    {
        $items = Ui::itemLines($itemList);
        $html = '<link rel="stylesheet" href="css/inventory.css?v=' . self::VERSION . '" />
            <div class="inventory-grid"><div class="inventory-bar">' . $poolInfo . '<div class="item-filter-bar">
                <input type="search" class="item-filter" id="inventory-filter" data-item-filter=".inventory-grid .item-case"
                    placeholder="Filtrer…" autocomplete="off"></div></div>
            <div class="inventory-columns"><div class="inventory-bags">';

        foreach ($sections as $section) {
            $full = $section['lines'] !== null && $section['used'] >= $section['lines'];
            $html .= '<section class="inventory-bag"><h2>'
                . ($section['icon'] === '' ? '' : '<img src="' . htmlspecialchars($section['icon'], ENT_QUOTES, 'UTF-8') . '" alt="" />')
                . htmlspecialchars($section['title'], ENT_QUOTES, 'UTF-8')
                . ($section['purpose'] === '' ? '' : ' <small>' . htmlspecialchars($section['purpose'], ENT_QUOTES, 'UTF-8') . '</small>')
                . ($section['lines'] === null ? '' : '<b' . ($full ? ' class="is-full"' : '') . ' title="' . ($section['worn'] ? 'Objets équipés. Les bagues, les munitions, les trophées et certains sacs ne comptent pas.' : 'Lignes occupées') . '">' . $section['used'] . '/' . $section['lines'] . '</b>')
                . '</h2><div class="inventory-cells">'
                . implode('', array_map(static fn (int|string $key): string => self::cellHtml($items[$key]), array_keys($section['rows'])));
            if (!$section['worn'] && $section['lines'] !== null && $section['lines'] <= self::SHOWS_FREE_LINES_UP_TO) {
                $html .= str_repeat('<div class="inventory-free"></div>', max(0, $section['lines'] - $section['used']));
            }
            $html .= '</div>' . ($section['worn'] ? self::freeSlotsHtml(array_intersect_key($items, $section['rows'])) : '') . '</section>';
        }

        return $html . '</div>
            <aside class="inventory-card" aria-live="polite">
                <div class="preview-img"><img src="img/ui/fillers/150.png" data-filler="img/ui/fillers/150.png" alt="" /></div>
                <h3 class="inventory-card-name"></h3>
                <div class="preview-n"></div>
                <div class="inventory-card-stats"></div>
                <div class="preview-text"></div>
                <div class="preview-action"></div>
            </aside></div></div>
            <script src="js/inventUi.js?v=20261229"></script>
            <script src="js/item-filter.js?v=20261210"></script>';
    }

    /**
     * The slots with nothing on, by their picture.
     *
     * @param array<array{wornSlots: list<string>}> $worn
     */
    private static function freeSlotsHtml(array $worn): string
    {
        $free = array_diff(ITEM_EMPLACEMENT_FORMAT, ['deuxmains'], ...array_column($worn, 'wornSlots'));

        return $free === [] ? '' : '<div class="inventory-slots"><span>Libres :</span> '
            . implode('', array_map(self::slotIconHtml(...), $free)) . '</div>';
    }

    private static function slotLabel(string $slot): string
    {
        return htmlspecialchars(EquipmentSlotService::LABELS[$slot] ?? ucfirst($slot), ENT_QUOTES, 'UTF-8');
    }

    private static function slotIconHtml(string $slot): string
    {
        return '<span class="slot-icon" role="img" aria-label="' . self::slotLabel($slot) . '" title="' . self::slotLabel($slot)
            . '" style="background-image: url(img/ui/inventory/' . rawurlencode($slot) . '.jpeg)"></span>';
    }

    /** @param array{attributes: string, name: string, img: string, stats: string, state: string, slot: string, wornSlots: list<string>, n: int, row: object} $item */
    private static function cellHtml(array $item): string
    {
        $row = $item['row'];
        $max = (int) ($row->durability_max ?? 0);
        $wear = isset($row->instance_id) && $max > 0 && (int) $row->durability < $max
            ? '<span class="item-cell-wear" style="--left: ' . max(0, (int) round(100 * (int) $row->durability / $max)) . '%"></span>' : '';

        return '<button type="button" class="item-case item-cell" aria-pressed="false" ' . $item['attributes'] . '>' . $wear
            . ($item['wornSlots'] === [] ? '' : '<span class="item-cell-slot">' . implode('', array_map(self::slotIconHtml(...), $item['wornSlots']))
                . '<b>' . self::slotLabel(count($item['wornSlots']) > 1 ? 'deuxmains' : $item['wornSlots'][0]) . '</b></span>')
            . '<span class="item-cell-img"><img src="img/ui/fillers/50.png" data-src="' . htmlspecialchars($item['img'], ENT_QUOTES, 'UTF-8') . '" alt="" />'
            . ($item['n'] > 1 ? '<span class="item-cell-n">' . ($item['n'] < 10000 ? $item['n'] : intdiv($item['n'], 1000) . 'k') . '</span>' : '') . '</span>'
            . '<span class="item-cell-name">' . str_replace('_', ' ', $item['name']) . '</span>'
            . '<span class="item-cell-stats" hidden>' . $item['stats'] . '</span></button>';
    }

    /** The chests, doors and buildings section, alone (load_inventory.php?assets). */
    public static function renderOwnAssets(): void
    {
        echo self::ownAssetsHtml((int) TutorialHelper::getActivePlayerId());
    }

    /**
     * What the player owns in person, standing on the board: chests,
     * doors, buildings — one section each, only when there is one.
     */
    private static function ownAssetsHtml(int $playerId): string
    {
        $chests = (new ContainerService())->chestsOwnedBy($playerId);
        $doors = (new \App\Service\FactionService())->doorsOwnedBy($playerId);
        $buildings = (new \App\Service\FactionService())->buildingsOwnedBy($playerId);
        if ($chests === [] && $doors === [] && $buildings === []) {
            return '';
        }

        $html = '<div class="inventory-own-assets" data-reload="load_inventory.php|Inventaire">';

        if ($chests !== []) {
            $chestService = new \App\Service\FactionChestService();
            $rows = [];
            foreach ($chests as $chest) {
                $rows[] = [
                    AssetTableView::entityLinkHtml($chest['id'], $chest['name']),
                    AssetTableView::contentsCellHtml($chest['id'], $playerId),
                    AssetTableView::stateHtml($chest['id'], $chest['isOpen'], 'Ouvert', 'Fermé')
                        . AssetTableView::lockCellHtml($chest['id'], $playerId),
                    AssetTableView::territoryHtml($chest['plan'], $chest['x'], $chest['y'], $chest['z']),
                    $chestService->mayEntrust($chest['id'], $playerId) ? AssetTableView::entrustCellHtml($chest['id']) : '',
                ];
            }
            $html .= '<h3>Mes coffres</h3>' . AssetTableView::table(['Nom', 'Contenu', 'État', 'Territoire', ''], $rows);
        }

        if ($doors !== []) {
            $html .= '<h3>Mes portes</h3>'
                . AssetTableView::table(AssetTableView::DOOR_HEADERS, AssetTableView::doorRows($doors, $playerId));
        }

        if ($buildings !== []) {
            // No upkeep column: decay is announced to factions only.
            $html .= '<h3>Mes bâtiments</h3>'
                . AssetTableView::buildingsTable($buildings, true, $playerId, withUpkeep: false);
        }

        return $html . '</div>'
            . AssetTableView::script()
            . ($buildings !== [] ? AssetTableView::driveScript() : '');
    }
}
