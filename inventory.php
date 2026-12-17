<?php
use App\Action\Condition\ItemPickCondition;
use App\Exception\RefusalException;
use App\Factory\PlayerFactory;
use App\Service\InventoryService;
use Classes\Item;
use Classes\Ui;
use Classes\Market;
use App\View\Inventory\InventoryView;
use App\View\Inventory\BankView;
use App\View\Inventory\CraftView;

require_once('config.php');


// js/inventory.js reads the refusal in #data
if (($_POST['action'] ?? '') === 'drop') {
    $player = PlayerFactory::active();
    $player->get_data();
    $item = new Item($_POST['itemId'] ?? 0);
    $item->get_data();

    try {
        InventoryService::dropItem(
            $player,
            $item,
            (int) ($_POST['n'] ?? 0),
            ItemPickCondition::numericId($_POST['instanceId'] ?? null)
        );
    } catch (RefusalException $e) {
        echo '<div id="data">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
    }
    exit();
}


$ui = new Ui('Inventaire');

$craftTab = '<a href="inventory.php?craft"><button><span class="ra ra-forging"></span> Artisanat</button></a>';

echo '<div><a href="index.php"><button id="back"><span class="ra ra-sideswipe"></span> Retour</button></a><a href="inventory.php"><button><span class="ra ra-key"></span> Inventaire</button></a>'. $craftTab .'<a href="inventory.php?bank"><button><span class="ra ra-gold-bar"></span></span> Banque</button></a></div>';


if(isset($_GET['bank'])){

    $market = new Market(null);

    BankView::renderBank($market);

    exit();
}

if(isset($_GET['craft'])){


    CraftView::renderCraft();

    exit();
}
InventoryView::renderInventory(itemsFromBank:false);
