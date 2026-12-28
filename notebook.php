<?php

use Classes\Ui;

require_once('config.php');

$ui = new Ui('Carnet');

echo '<div><a href="index.php"><button><span class="ra ra-sideswipe"> Retour</button></a></div>';

include('scripts/notebook/body.php');
