<?php

require_once dirname(__DIR__, 2).'/config.php';

use App\Factory\PlayerFactory;
use App\Service\CsrfProtectionService;
use App\Service\DivineChantService;
use App\View\ActionResultsView;

header('Cache-Control: no-store, private');
header('Content-Type: application/json; charset=utf-8');
$player = PlayerFactory::activeId();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !empty($_SESSION['banned'])
    || filter_var($_POST['player'] ?? null, FILTER_VALIDATE_INT) !== $player
    || !is_string($_POST['csrf_token'] ?? null)
    || !(new CsrfProtectionService())->validateToken($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['error' => 'Session expirée. Rechargez la page.']);
    exit;
}

try {
    if (isset($_POST['ticket'])) {
        $ticket = $_POST['ticket'];
        $preview = is_string($ticket) ? ($_SESSION['chant_previews'][$ticket] ?? null) : null;
        if (!$preview || $preview['player'] !== $player) {
            throw new DomainException('Ce chant a déjà été traité ou son aperçu a expiré.');
        }
        unset($_SESSION['chant_previews'][$ticket]);
        $result = DivineChantService::perform($player, $preview['god'], $preview['favorite'], $preview);
        // An older preview must never spend a second time, even if a chant grants A.
        unset($_SESSION['chant_previews']);
        $html = ActionResultsView::SUCCESS_HEADER . $result['message'];
        if (PlayerFactory::active()->have_option('showActionDetails')) {
            $html .= $result['details'];
        }
        echo json_encode(['html' => $html, 'pf' => $result['pf']], JSON_THROW_ON_ERROR);
    } else {
        $god = filter_var($_POST['god'] ?? null, FILTER_VALIDATE_INT);
        $source = $_POST['source'] ?? '';
        if (!$god || !in_array($source, ['favorite', 'portrait'], true)) {
            throw new DomainException('Divinité invalide.');
        }
        $preview = DivineChantService::perform($player, $god, $source === 'favorite');
        $ticket = bin2hex(random_bytes(16));
        $_SESSION['chant_previews'][$ticket] = $preview;
        $_SESSION['chant_previews'] = array_slice($_SESSION['chant_previews'], -8, null, true);
        echo json_encode($preview + ['ticket' => $ticket], JSON_THROW_ON_ERROR);
    }
} catch (DomainException $e) {
    http_response_code(409);
    echo json_encode(['error' => $e->getMessage()]);
}
