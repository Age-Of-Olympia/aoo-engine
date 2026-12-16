<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Enum\OutcomeTrigger;
use App\Service\Action\ActionOutcomeEditService;
use App\Service\AdminMenuAccessService;

(new AdminMenuAccessService())->enforce('actions.edit');

$actionId = (int) ($_POST['action_id'] ?? 0);

handleAdminPost('/admin/action-workbench.php?id=' . $actionId . '&tab=config', function () use ($actionId): string {
    (new ActionOutcomeEditService())->addOutcome($actionId, OutcomeTrigger::from((string) ($_POST['runs_on'] ?? '')));

    return 'Outcome ajouté.';
});
