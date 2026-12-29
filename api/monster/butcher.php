<?php

use App\Factory\PlayerFactory;
use App\Monster\Carcasses;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ExitError('Invalid request');
}

$POST_DATA = json_decode(file_get_contents('php://input'), true) ?: $_POST;

// The actor is the session, on the level where they stand: only x and y are asked
$player = PlayerFactory::legacy((int) $_SESSION['playerId']);
$from = $player->getCoords();
$cell = (object) ['x' => (int) ($POST_DATA['x'] ?? 0), 'y' => (int) ($POST_DATA['y'] ?? 0), 'z' => $from->z, 'plan' => $from->plan];

try {
    $tookAll = (new Carcasses())->butcher($player, $cell);
    ExitSuccess(['message' => $tookAll ? '' : 'Votre sac est plein : le reste attend dans la carcasse.']);
} catch (\RuntimeException $e) {
    ExitError($e->getMessage());
}
