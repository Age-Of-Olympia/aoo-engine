<?php
require_once __DIR__.'/config.php';

use App\Factory\PlayerFactory;
use App\Service\CsrfProtectionService;
use App\Service\PantheonService;
use App\Service\PantheonSettingsService;
use App\View\PantheonView;

$player=PlayerFactory::active();
$player->get_data();
$csrf=new CsrfProtectionService();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!$csrf->validateToken($_POST['csrf_token']??null) || (int)($_POST['player']??0)!==$player->id) {
        http_response_code(403);
        exit;
    }
    try {
        PantheonService::favorite($player->id,(int)($_POST['favorite']??0));
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        exit($e->getMessage());
    }
    exit;
}
new Classes\Ui('Panthéon');
PantheonView::render($player,PantheonService::cards($player->id),PantheonSettingsService::all(),$csrf->generateToken());
