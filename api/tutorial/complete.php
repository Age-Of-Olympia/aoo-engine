<?php
/**
 * API Endpoint: leave a finished tutorial
 * POST /api/tutorial/complete.php
 *
 * advance.php completes the session and pays the reward on the last step;
 * this call takes the player out of tutorial mode and cleans up.
 */

use Classes\Db;
use App\Tutorial\TutorialSessionManager;
use App\Tutorial\TutorialHelper;
use App\Tutorial\TutorialResourceManager;

define('NO_LOGIN', true);
require_once(__DIR__ . '/../../config.php');

header('Content-Type: application/json; charset=utf-8');

// Check authentication
if (!isset($_SESSION['playerId'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

try {
    // Get request data
    $input = json_decode(file_get_contents('php://input'), true);
    $sessionId = $input['session_id'] ?? null;

    if (!$sessionId) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Session ID required']);
        exit;
    }

    $playerId = $_SESSION['playerId'];
    $db = new Db();
    $sessionManager = new TutorialSessionManager($db);

    // Get session details (loadSession is the public API; getSession was a rename that broke this endpoint)
    $session = $sessionManager->loadSession($sessionId);
    if (!$session || $session['player_id'] != $playerId) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Tutorial session not found']);
        exit;
    }
    if (!$session['completed']) {
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'Tutorial not finished']);
        exit;
    }

    // Exit tutorial mode (switch back to main player)
    TutorialHelper::exitTutorialMode();

    // Full resource cleanup — parity with cancel.php. The bare
    // UPDATE tutorial_players SET is_active=0 that used to live here
    // left behind:
    //   - the tutorial enemy NPC (players row with negative id)
    //   - that enemy's coords row
    //   - the tutorial `players` row itself (positive-id tutorial avatar)
    //   - the instance's coords
    // One completion per player per replay accumulated three to five
    // orphan rows with no cleanup job to reclaim them.
    //
    // Routing through TutorialResourceManager::deleteTutorialPlayerAsEntity
    // removes all of the above in the correct FK-safe order, soft-deletes
    // the tutorial_players row (preserving the audit trail), and matches
    // the cancel.php flow one-to-one.
    $resourceManager = new TutorialResourceManager();
    $tutorialPlayer = $resourceManager->getTutorialPlayerAsEntity($sessionId);
    if ($tutorialPlayer !== null) {
        $resourceManager->deleteTutorialPlayerAsEntity($tutorialPlayer, $sessionId);
    }

    echo json_encode([
        'success' => true,
        'message' => 'Tutorial left, you can now play!'
    ]);

} catch (Exception $e) {
    error_log("[Complete] Error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to complete tutorial',
        'debug' => $e->getMessage()
    ]);
}
