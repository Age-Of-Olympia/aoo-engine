<?php

use App\Factory\PlayerFactory;
use App\View\CookingView;

/* The cooking pot (?targetId=), shared by the full page (cooking.php) and the HUD panel (load_cooking.php). */

echo CookingView::render(PlayerFactory::active(), (int) ($_GET['targetId'] ?? 0));
