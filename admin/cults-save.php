<?php
/** Cult admin mutations (POST only). */
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\AdminMenuAccessService;
use App\Service\CultAdminService;

(new AdminMenuAccessService())->enforce('faith.cults');

$action = (string) ($_POST['action'] ?? '');
if ($action !== 'affinity') {
    \App\Service\AdminAuthorizationService::DoSuperAdminCheck();
}
$id = (int) ($_POST['id'] ?? 0);
$redirect = match ($action) {
    'affinity' => '/admin/cults.php?action=view&id=' . $id,
    'edit' => '/admin/cults.php?action=edit&id=' . $id,
    'configure' => '/admin/cults.php?action=configure&id=' . $id,
    default => '/admin/cults.php',
};

handleAdminPost($redirect, static function () use ($action, $id): string {
    $service = new CultAdminService();
    if ($action === 'affinity') {
        $player = filter_var($_POST['player_id'] ?? '', FILTER_VALIDATE_INT);
        $amount = filter_var($_POST['amount'] ?? '', FILTER_VALIDATE_INT);
        if (!$player || !$amount || !is_string($_POST['message'] ?? null)) {
            throw new InvalidArgumentException('Choisissez un personnage, un montant entier non nul et un message.');
        }
        $result = $service->awardAffinity($id, $player, $amount, $_POST['message']);
        (new \App\Service\AuditService())->addAuditLog("Affinité du culte #$id pour #$player ($amount demandé). $result");
        return $result;
    }
    if ($action === 'configure') {
        $temple = (string) ($_POST['temenos'] ?? '');
        if (isset($_POST['chant']) && !is_array($_POST['chant'])) {
            throw new InvalidArgumentException('Paramètres du chant invalides.');
        }
        \App\Service\CultService::configure($id, $temple === '' ? null : (int)$temple,
            (string)($_POST['color'] ?? ''), $_POST['chant'] ?? null);
        return 'Culte configuré.';
    }
    if ($action === 'remove') {
        if ($id === 0) {
            throw new InvalidArgumentException('Matricule du dieu manquant.');
        }
        $removed = $service->remove($id);
        return "Culte retiré. {$removed['followers']} fidèle(s) conservent leurs PF ; {$removed['altars']} autel(s) désaffilié(s).";
    }

    if ($action === 'add') {
        $pnjId = (int) ($_POST['pnj_id'] ?? 0);
        if ($pnjId === 0) {
            throw new InvalidArgumentException('Veuillez sélectionner un PNJ.');
        }
        $service->addCult($pnjId);
        return "Le PNJ #{$pnjId} peut désormais être prié.";
    }

    foreach (['x', 'y', 'z'] as $coordinate) {
        if (!isset($_POST[$coordinate]) || !is_numeric($_POST[$coordinate])) {
            throw new InvalidArgumentException('Les coordonnées X, Y et Z sont obligatoires.');
        }
    }
    $x = (int) $_POST['x'];
    $y = (int) $_POST['y'];
    $z = (int) $_POST['z'];
    $plan = trim((string) ($_POST['plan'] ?? ''));

    if ($action === 'edit') {
        if ($id === 0) {
            throw new InvalidArgumentException('Matricule du dieu manquant.');
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $service->update($id, $name, $x, $y, $z, $plan);
        return "Divinité #{$id} enregistrée.";
    }

    throw new InvalidArgumentException('Action inconnue.');
});
