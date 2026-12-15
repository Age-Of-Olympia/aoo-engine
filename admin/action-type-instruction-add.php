<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\Action\ActionOutcomeEditService;
use App\Service\AdminMenuAccessService;

(new AdminMenuAccessService())->enforce('actions.type-defaults');

$typeKey = (string) ($_POST['type_key'] ?? '');

handleAdminPost('/admin/action-type-defaults.php?type=' . urlencode($typeKey), function () use ($typeKey): string {
    $outcomeId = (int) ($_POST['outcome_id'] ?? 0);
    (new ActionOutcomeEditService())->addInstruction($outcomeId, (string) ($_POST['instruction_type_' . $outcomeId] ?? ''), $typeKey);

    return 'Instruction ajoutée au type.';
});
