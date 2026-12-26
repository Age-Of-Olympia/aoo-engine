<?php
require_once dirname(__DIR__,2).'/config.php';
use App\Factory\PlayerFactory;
use App\Service\ChoirService;
use App\Service\CsrfProtectionService;

header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD']!=='POST' || !(new CsrfProtectionService())->validateToken($_POST['csrf_token']??null)
    || (int)($_POST['player']??0)!==PlayerFactory::activeId()) {
    http_response_code(403);
    exit;
}
try {
    echo json_encode(ChoirService::exchange(PlayerFactory::activeId(),(int)($_POST['god']??0),
        max(0,(int)($_POST['after']??0)),isset($_POST['body'])?(string)$_POST['body']:null), JSON_THROW_ON_ERROR);
} catch (DomainException|InvalidArgumentException $e) {
    http_response_code($e instanceof DomainException?403:422);
    echo json_encode(['error'=>$e->getMessage()]);
}
