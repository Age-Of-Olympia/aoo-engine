<?php
require_once $_SERVER['DOCUMENT_ROOT'].'/admin/layout.php';
require_once $_SERVER['DOCUMENT_ROOT'].'/admin/helpers.php';

use App\Service\PantheonSettingsService as Settings;
use App\Service\AdminAuthorizationService;
use App\Service\CsrfProtectionService;

AdminAuthorizationService::DoSuperAdminCheck();
$values=Settings::all();
$pending=$_SESSION['pantheon_settings_pending']??[];
unset($_SESSION['pantheon_settings_pending']);
ob_start();
?>
<h2 class="h4 mb-3">Paramétrage des valeurs liées au Panthéon</h2>
<form method="post" action="/admin/pantheon-save.php" class="card card-body">
    <?= (new CsrfProtectionService())->renderTokenField() ?>
    <p>Les gains sont exprimés en points d’affinité. Une valeur négative retire des points. Une valeur de zéro laisse l’affinité inchangée.</p>
    <p>Pour chaque chant réussi, le chanteur reçoit uniquement les variations prévues pour lui. Les autres personnages touchés gagnent de l’affinité même si le chant est maléfique ou d’intensité nulle. Si la divinité leur est inconnue, ce gain est conservé jusqu’à sa découverte.</p>
    <div class="row g-3 align-items-end">
    <?php foreach (Settings::LABELS as $field=>$label): ?>
        <label class="col-12 col-md-6"><?= e($label) ?>
            <input class="form-control" type="number" required name="<?= $field ?>" value="<?= (int)($pending[$field]??$values[$field]) ?>">
        </label>
    <?php endforeach ?>
    </div>
    <p class="mt-3">Les seuils sont inclusifs et doivent respecter cet ordre (consécration ≤ chant divin ≤ récompenses ≤ Chœur). Le seuil du chant est visible dans le Panthéon des joueurs. Sur la carte, le chant proposé est celui de la divinité favorite.</p>
    <p>La consécration concerne uniquement la divinité favorite. Un seuil de 0 autorise une affinité nulle. L’action coûte aussi des points d’action et de foi. Si vous modifiez les limites, les scores qui les dépassent seront ramenés à la limite la plus proche.</p>
    <?php if ($pending): ?>
        <label><input type="checkbox" name="confirm" value="1"> Confirmer l’ajustement des scores hors limites</label>
    <?php endif ?>
    <button class="btn btn-primary mt-2">Enregistrer</button>
</form>
<?php
echo admin_layout('Panthéon',ob_get_clean(),['intro'=>'Règles communes à tous les cultes.']);
