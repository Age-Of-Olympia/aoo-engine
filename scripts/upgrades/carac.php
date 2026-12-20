<?php
use App\Exception\RefusalException;
use App\Service\PlayerCaracsService;

try {
    exit((new PlayerCaracsService())->buyRank($player, (string) $_POST['carac']));
} catch (RefusalException $e) {
    exit($e->getMessage());
}
