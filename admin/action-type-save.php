<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\Action\ActionSaveService;
use App\Service\AdminMenuAccessService;

(new AdminMenuAccessService())->enforce('actions.type-defaults');

$typeKey = (string) ($_POST['type_key'] ?? '');

handleAdminPost('/admin/action-type-defaults.php?type=' . urlencode($typeKey), function () use ($typeKey): string {
    (new ActionSaveService())->saveTypeOutcomes(
        $typeKey,
        is_array($_POST['inst'] ?? null) ? $_POST['inst'] : [],
        is_array($_POST['inst_raw'] ?? null) ? $_POST['inst_raw'] : [],
        is_array($_POST['outcome_apply_to'] ?? null) ? $_POST['outcome_apply_to'] : [],
    );

    return 'Défauts du type enregistrés.';
});
