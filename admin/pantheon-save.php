<?php
require_once $_SERVER['DOCUMENT_ROOT'].'/config.php';
require_once $_SERVER['DOCUMENT_ROOT'].'/admin/helpers.php';

use App\Service\PantheonSettingsService as Settings;
use App\Service\AdminAuthorizationService;

AdminAuthorizationService::DoSuperAdminCheck();
handleAdminPost('/admin/pantheon.php',static function(): string {
    $values=array_intersect_key($_POST,Settings::DEFAULTS);
    $confirm=isset($_POST['confirm']) && ($_SESSION['pantheon_settings_review']??null)===$values;
    try {
        Settings::save($values,$confirm);
    } catch (InvalidArgumentException $e) {
        $_SESSION['pantheon_settings_pending']=$_SESSION['pantheon_settings_review']=$values;
        throw $e;
    }
    unset($_SESSION['pantheon_settings_review']);
    return 'Règles du Panthéon enregistrées.';
});
