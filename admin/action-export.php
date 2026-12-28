<?php
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Factory\EntityManagerFactory;
use App\Entity\Faction;
use App\Entity\Race;
use App\Service\Action\ActionCatalogService;
use App\Service\Action\ActionPassiveCatalogService;
use App\Service\AdminMenuAccessService;
use App\Service\ImportExport\BundleDownload;
use App\Service\ImportExport\BundleEnvelope;
use App\Service\DialogService;
use App\Service\ImportExport\DialogExporter;
use App\Service\ImportExport\ExporterRegistry;
use App\Service\ImportExport\PlanExporter;
use App\Service\TiledMapService;

/*
 * Read-only JSON download. Deliberately does NOT include admin/layout.php: the
 * response is a file attachment, not an HTML page. ?type picks the object family
 * (default action); ?id exports a single action; otherwise the whole catalogue.
 * Each family needs the right of the page that edits it; an unknown one, admin.
 */
$type = (string) ($_GET['type'] ?? 'action');
$exportRights = [
    'action' => 'actions.list',
    'passive' => 'actions.passives',
    'action-type' => 'actions.type-defaults',
    'race' => 'races.edit',
    'faction' => 'factions.edit',
    'plan' => 'maps.plans',
    'dialog' => 'dialogs.edit',
    'item' => 'items.edit',
    'recipe' => 'items.recipes',
    'effect' => 'effects.edit',
    'cooking' => 'items.recipes',
    'monster' => 'maps.monsters',
    'biome' => 'maps.biomes',
];
(new AdminMenuAccessService())->enforce($exportRights[$type] ?? 'dashboard.view');
$exporter = (new ExporterRegistry())->exporterFor($type);
if ($exporter === null) {
    setFlash('warning', "Type d'export inconnu : « {$type} ».");
    redirectTo('/admin/action-workbench.php');
}

$id = (int) ($_GET['id'] ?? 0);

// Les plans sont à clé naturelle chaîne (pas d'entité, pas d'id entier) :
// l'export unitaire passe par ?plan=<id> et PlanExporter::exportOne().
$planId = trim((string) ($_GET['plan'] ?? ''));

// Les dialogues aussi (table dialogs, clé `name`) : ?dialog=<name>.
$dialogName = trim((string) ($_GET['dialog'] ?? ''));

// Objets et recettes : clé naturelle `name` aussi — ?name=<name>.
$naturalName = trim((string) ($_GET['name'] ?? ''));

if (($type === 'item' || $type === 'recipe') && $naturalName !== '') {
    try {
        /** @var \App\Service\ImportExport\ItemExporter|\App\Service\ImportExport\RecipeExporter $exporter */
        $objects = [$exporter->exportOne($naturalName)];
    } catch (\InvalidArgumentException $e) {
        setFlash('warning', $e->getMessage());
        redirectTo('/admin/' . ($type === 'item' ? 'items' : 'recipes') . '.php');
    }
    $filename = BundleDownload::filename($type, $naturalName);
    $json = BundleEnvelope::encode(BundleEnvelope::build($type, $objects));
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($json));
    echo $json;
    exit;
}

if ($type === 'plan' && $planId !== '') {
    if (!preg_match(TiledMapService::PLAN_NAME_PATTERN, $planId)) {
        setFlash('warning', 'Nom de plan invalide.');
        redirectTo('/admin/plans.php');
    }
    /** @var PlanExporter $exporter */
    $objects = [$exporter->exportOne($planId)];
    $filename = BundleDownload::filename($type, $planId);
} elseif ($type === 'dialog' && $dialogName !== '') {
    if (!preg_match(DialogService::DIALOG_NAME_PATTERN, $dialogName)
        || !(new DialogService())->gameDialogExists($dialogName)
    ) {
        setFlash('warning', 'Dialogue introuvable.');
        redirectTo('/admin/dialogs.php');
    }
    /** @var DialogExporter $exporter */
    $objects = [$exporter->exportOne($dialogName)];
    $filename = BundleDownload::filename($type, $dialogName);
} elseif ($id > 0) {
    // Single-object export. The generic exporter has no by-id lookup, so we resolve
    // the one entity per family here, then hand it to the matching exporter.
    $object = match ($type) {
        'action' => (new ActionCatalogService())->getActionById($id),
        'passive' => (new ActionPassiveCatalogService())->getById($id),
        'race' => EntityManagerFactory::getEntityManager()->find(Race::class, $id),
        'faction' => EntityManagerFactory::getEntityManager()->find(Faction::class, $id),
        'effect' => EntityManagerFactory::getEntityManager()->find(\App\Entity\Effect::class, $id),
        default => null,
    };
    if ($object === null) {
        setFlash('warning', 'Objet introuvable.');
        redirectTo('/admin/action-workbench.php');
    }
    $objects = [$exporter->toArray($object)];
    // Factions: filename from the stable code, not the display name (accents, &…).
    $filename = BundleDownload::filename(
        $type,
        $object instanceof Faction ? $object->getCode() : $object->getName()
    );
} else {
    $objects = $exporter->exportAll();
    $filename = BundleDownload::filename($type);
}

$json = BundleEnvelope::encode(BundleEnvelope::build($type, $objects));

header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($json));
echo $json;
exit;
