<?php

namespace App\View\Inventory;

use App\Factory\PlayerFactory;
use App\Tutorial\TutorialHelper;
use App\View\AssetTableView;
use Classes\Item;
use Classes\Ui;

class InventoryView
{
    /**
     * @param bool $hudPanel rendu en panneau du HUD : chaque ligne porte
     *                       ses boutons Utiliser/Jeter/Artisanat (même
     *                       esprit que le bouton Améliorer par ligne du
     *                       panneau de caractéristiques). Les pages
     *                       héritées (inventory.php, marchand) sont
     *                       inchangées.
     */
    public static function renderInventory(bool $itemsFromBank, bool $hudPanel = false): void
    {
        $activePlayerId = TutorialHelper::getActivePlayerId();

        $player = PlayerFactory::legacy($activePlayerId);

        $itemList = Item::get_item_list($player->id, bank: $itemsFromBank);

        /* Compteurs d'Actions d'Équipement et de Consommable : ces caracs
         * n'apparaissent pas dans le nouveau HUD (pilules et page
         * d'amélioration les ignorent), on les affiche là où elles
         * servent — équiper/déséquiper, consommer un objet. */
        /* The bag section carries its own gauge (Ui::print_inventory,
         * $bagLabel): the limit reads exactly on what it counts —
         * ContainerService is the one rule that also refuses the line. */
        $capacityService = new \App\Service\ContainerService();
        $bagCapacity = $capacityService->capacityOf((int) $player->id);
        $bagLabel = $itemsFromBank ? null
            : 'Dans votre sac (' . $capacityService->lineCountOf((int) $player->id)
                . ($bagCapacity !== null ? '/' . $bagCapacity : '') . ' lignes'
                . (($pouch = $capacityService->pouchGauge((int) $player->id)) !== null
                    ? ', gibecière ' . $pouch['used'] . '/' . $pouch['lines'] : '') . ')';

        $caracsMax = $player->get_caracsJson();
        $poolInfo = '';
        foreach (['ae' => 'Actions d\'équipement', 'ac' => 'Actions de consommable'] as $pool => $label) {
            $poolInfo .= '<span class="inventory-' . $pool . '" style="float: left; line-height: 28px; margin-right: 12px;"'
                . ' flow="right" tooltip="' . CARACS_TXT_LONG[$pool] . '">'
                . $label . ' : ' . $player->getRemaining($pool) . '/' . ($caracsMax->$pool ?? 0)
                . '</span>';
        }

        $data = Ui::print_inventory(
            $itemList,
            $poolInfo,
            rowActions: $hudPanel,
            aeLeft: $player->getRemaining('ae'),
            aLeft: $player->getRemaining('a'),
            acLeft: $player->getRemaining('ac'),
            bagLabel: $bagLabel
        );
        $data .= '
<script>
window.freeEmp = ' . Item::get_free_emplacement($player) . ';
window.aeLeft = ' . $player->getRemaining('ae') . ';
window.aLeft = ' . $player->getRemaining('a') . ';
window.acLeft = ' . $player->getRemaining('ac') . ';
window.hasFaction = ' . ((string) ($player->get_data(false)->faction ?? '') !== '' ? 'true' : 'false') . ';
</script>
';

        echo $data;

        if (!$itemsFromBank) {
            echo self::ownAssetsHtml((int) $player->id);
        }


?>
        <script src="js/progressive_loader.js?v=20260716"></script>
        <script src="js/inventory.js?v=20261217"></script>
<?php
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
        $chests = (new \App\Service\ContainerService())->chestsOwnedBy($playerId);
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
