<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\Action\ActionTypeEditService;
use App\Service\AdminMenuAccessService;

(new AdminMenuAccessService())->enforce('actions.type-defaults');

$typeKey = (string) ($_POST['type_key'] ?? '');

handleAdminPost('/admin/action-type-defaults.php?type=' . urlencode($typeKey), function () use ($typeKey): string {
    $parentKey = (string) ($_POST['parent_key'] ?? '');
    (new ActionTypeEditService())->save(
        $typeKey,
        (string) ($_POST['label'] ?? ''),
        $parentKey === '' ? null : $parentKey,
        isset($_POST['is_abstract']),
        isset($_POST['anti_berserk']),
        isset($_POST['hide_on_success']),
    );

    return 'Type enregistré.';
});
