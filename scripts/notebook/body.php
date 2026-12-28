<?php

use App\Factory\PlayerFactory;
use App\View\NotebookView;

/* The notebook (?chapter=&page=), shared by the full page (notebook.php) and the HUD panel (load_notebook.php). */

echo NotebookView::render(PlayerFactory::active(), (string) ($_GET['chapter'] ?? ''), (int) ($_GET['page'] ?? 1));
