<?php

use App\Factory\PlayerFactory;
use App\Service\CookingService;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

/* Cook at a campfire: {targetId, ingredients: {itemId: count}}; with smell, only say how the mix smells. */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ExitError('Invalid request');
}

$input = json_decode((string) file_get_contents('php://input'), true) ?: [];
$ingredients = is_array($input['ingredients'] ?? null) ? array_map('intval', $input['ingredients']) : [];

$cooking = new CookingService();
$player = PlayerFactory::active();
// What the pot smells like, nothing cooked
if (!empty($input['smell'])) {
    ExitSuccess($cooking->smell($player, $ingredients));
}

try {
    ExitSuccess($cooking->cook($player, (int) ($input['targetId'] ?? 0), $ingredients));
} catch (\InvalidArgumentException $e) {
    ExitError($e->getMessage());
}
