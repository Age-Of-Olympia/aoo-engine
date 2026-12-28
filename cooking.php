<?php

use Classes\Ui;

require_once('config.php');

if (empty($_GET['targetId'])) {
    exit('error cooking');
}

$ui = new Ui('Feu de camp');

echo '<div><a href="index.php"><button><span class="ra ra-sideswipe"> Retour</button></a></div>';

include('scripts/cooking/body.php');
