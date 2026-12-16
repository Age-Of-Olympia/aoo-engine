<?php
use App\Service\ForumCookieService;
use App\Service\PlayerService;
use Classes\Forum;

require_once($_SERVER['DOCUMENT_ROOT'].'/config.php');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ExitError('Méthode invalide');
}

$data = json_decode(file_get_contents('php://input'), true) ?? [];

// File names are millisecond timestamps: digits only, never a path
$name = (string) ($data['post-name'] ?? '');
$postJson = ctype_digit($name) ? json()->decode('forum', 'posts/' . $name) : null;
$topJson = $postJson ? json()->decode('forum', 'topics/' . $postJson->top_id) : null;
if (!$topJson) {
    ExitError('Message introuvable');
}

// The giver is the character of the session, never one named by the browser
$player = (new PlayerService($_SESSION['playerId']))->GetPlayer($_SESSION['playerId']);
$player->get_data(false);
Forum::check_topic_access($player, json()->decode('forum', 'forums/' . $topJson->forum_id), $topJson);

try {
    (new ForumCookieService())->giveCookie($player, $postJson, $topJson);
    exit(json_encode(['message' => 'Cookie donné !']));
} catch (InvalidArgumentException $e) {
    ExitError($e->getMessage());
} catch (Throwable $e) {
    error_log('forum cookie: ' . $e->getMessage());
    ExitError('Erreur lors du don du cookie');
}
