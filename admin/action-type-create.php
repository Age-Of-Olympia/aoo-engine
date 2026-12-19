<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\Action\ActionTypeEditService;
use App\Service\AdminMenuAccessService;

(new AdminMenuAccessService())->enforce('actions.type-defaults');

$typeKey = trim((string) ($_POST['type_key'] ?? ''));
$parentKey = (string) ($_POST['parent_key'] ?? '');

// Lands on the new type; a refused key lands on the first type, with the reason.
handleAdminPost('/admin/action-type-defaults.php?type=' . urlencode($typeKey), function () use ($typeKey, $parentKey): string {
    (new ActionTypeEditService())->create($typeKey, (string) ($_POST['label'] ?? ''), $parentKey === '' ? null : $parentKey);

    return 'Type ' . $typeKey . ' créé.';
});
