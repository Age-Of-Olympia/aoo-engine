<?php

require_once dirname(__DIR__, 2).'/config.php';

use App\Factory\PlayerFactory;
use App\Service\CsrfProtectionService;
use App\Service\RevelationService;

header('Cache-Control: no-store, private');
$player = PlayerFactory::activeId();
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = filter_var($_GET['image'] ?? null, FILTER_VALIDATE_INT);
    $owner = filter_var($_GET['player'] ?? null, FILTER_VALIDATE_INT);
    RevelationService::sendImage($id && $owner === $player ? RevelationService::illustration($player, $id) : false);
}

header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || filter_var($_POST['player'] ?? null, FILTER_VALIDATE_INT) !== $player
    || !is_string($_POST['csrf_token'] ?? null)
    || !(new CsrfProtectionService())->validateToken($_POST['csrf_token'])) {
    http_response_code(403);
    exit;
}
try {
    $god = (int) filter_var($_POST['god'] ?? null, FILTER_VALIDATE_INT);
    echo json_encode(RevelationService::read($player, $god), JSON_THROW_ON_ERROR);
} catch (DomainException $e) {
    http_response_code(403);
    echo json_encode(['error'=>$e->getMessage()]);
}
