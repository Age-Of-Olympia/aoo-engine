<?php

use App\Factory\PlayerFactory;
use App\Service\Counter\CounterAccessService;
use App\Service\Counter\CounterCatalog;
use App\Service\ItemKeepingService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

/* The keeping counter: `exemplar-keep` entrusts an object, at its price;
 * `exemplar-release` takes it back, for free. The counter's own access
 * check first: building open, player beside it, dialogue serving the tab. */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ExitError('Invalid request');
}

$POST_DATA = json_decode(file_get_contents('php://input'), true) ?: $_POST;

$player = PlayerFactory::active();
$player->get_data();
$target = PlayerFactory::legacy((int) ($POST_DATA['targetId'] ?? 0));

$refusal = (new CounterAccessService())->check($player, $target, CounterCatalog::MERCHANT, 'keep');
if ($refusal !== null) {
    ExitError($refusal);
}

$keeping = new ItemKeepingService();
$exemplarId = $keeping->exemplarOfInstance((int) ($POST_DATA['instanceId'] ?? 0));

try {
    $message = match ((string) ($POST_DATA['action'] ?? '')) {
        'exemplar-keep' => $keeping->keep($player, $target, $exemplarId),
        'exemplar-release' => $keeping->release($player, $target, $exemplarId),
        default => throw new \InvalidArgumentException('Geste inconnu.'),
    };
    ExitSuccess(['message' => $message]);
} catch (\InvalidArgumentException $e) {
    ExitError($e->getMessage());
}
