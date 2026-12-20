<?php
/**
 * An action for the new board (module BoardV2): the same checks and run as
 * action.php (ActionRunService), the outcome as JSON. The body is JSON:
 * {action, targetId, seenAt: {x, y, z}} (seenAt: where the panel showed the
 * target, on the character's plan), plus what the action reads (text…).
 * The report (rolls, damage) is still the game's HTML (ActionResultsView).
 */

use App\Module\Module;
use App\Module\Modules;
use App\Service\Action\ActionRunResult;
use App\Service\Action\ActionRunService;
use App\Tutorial\TutorialHelper;
use App\View\ActionResultsView;
use App\View\DeathReportView;
use Classes\Player;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
// The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

// JSON only: a cross-site form cannot post it without a preflight
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    http_response_code(400);
    ExitError('Invalid request');
}

$player = new Player(TutorialHelper::getActivePlayerId());
$plan = (string) $player->getCoords()->plan;
if (!Modules::on(Module::BoardV2, (int) $player->id, $plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

$body = json_decode((string) file_get_contents('php://input'), true);
$seen = $body['seenAt'] ?? null;
if (!is_array($body) || !is_string($body['action'] ?? null)
    || !(is_int($body['targetId'] ?? null) && is_int($seen['x'] ?? null) && is_int($seen['y'] ?? null) && is_int($seen['z'] ?? null))
) {
    http_response_code(400);
    ExitError('Invalid request');
}

// The actions read their input as action.php posted it: the target's cell among it
$input = $body + ['coordsX' => $seen['x'], 'coordsY' => $seen['y'], 'coordsZ' => $seen['z'], 'coordsPlan' => $plan];
$run = (new ActionRunService())->run($player, $body['action'], $body['targetId'], (object) ($seen + ['plan' => $plan]), $input);

$report = '';
if ($run->status === ActionRunResult::RAN) {
    ob_start();
    (new ActionResultsView($run->results))->displayActionResults();
    $report = (string) ob_get_clean();
}
$maxPv = (int) ($run->target?->caracs->pv ?? 0);

echo json_encode([
    'status' => $run->status,
    'message' => $run->message,
    'report' => $report,
    'deathReport' => $run->status === ActionRunResult::RAN ? DeathReportView::render($run->deathReports, $player) : '',
    'targetPvPct' => $maxPv > 0 ? (int) floor($run->targetPvAfter / $maxPv * 100) : null,
    'redraw' => $run->redraw,
], JSON_UNESCAPED_UNICODE);
