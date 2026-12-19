<?php

use App\Factory\PlayerFactory;
use App\Service\CharonService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

/* Charon's counter: `exemplar-pledge` entrusts an object, at its price;
 * `exemplar-release` takes it back, for free. */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ExitError('Invalid request');
}

$POST_DATA = json_decode(file_get_contents('php://input'), true) ?: $_POST;

$player = PlayerFactory::active();
$player->get_data();

$charon = new CharonService();
$exemplarId = $charon->exemplarOfInstance((int) ($POST_DATA['instanceId'] ?? 0));

try {
    $message = match ((string) ($POST_DATA['action'] ?? '')) {
        'exemplar-pledge' => $charon->offer($player, $exemplarId),
        'exemplar-release' => $charon->release($player, $exemplarId),
        default => throw new \InvalidArgumentException('Geste inconnu.'),
    };
    ExitSuccess(['message' => $message]);
} catch (\InvalidArgumentException $e) {
    ExitError($e->getMessage());
}
