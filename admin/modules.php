<?php
/**
 * Modules: turn each game feature on or off on this server, and pick the
 * testers who get it while it is off, and the plans where everyone gets it.
 */
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Module\Module;
use App\Module\Modules;
use App\Service\AuditService;
use App\Service\CsrfProtectionService;
use App\Service\Map\BiomeCrossingService;
use App\Service\Map\BoardChanges;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    handleAdminPost('/admin/modules.php', function (): string {
        $enabledPosted = (array) ($_POST['enabled'] ?? []);
        $playersPosted = (array) ($_POST['players'] ?? []);
        $plansPosted = (array) ($_POST['plans'] ?? []);
        // Every plan read first: an unknown one refuses the whole form, nothing saved
        $plans = [];
        foreach (Module::cases() as $module) {
            $plans[$module->value] = Modules::parsePlans((string) ($plansPosted[$module->value] ?? ''));
        }
        $changed = [];
        // One form for every module: save only the rows that changed
        foreach (Module::cases() as $module) {
            $enabled = isset($enabledPosted[$module->value]);
            $players = $module->hasTesters()
                ? Modules::parsePlayers((string) ($playersPosted[$module->value] ?? ''))
                : Modules::players($module);
            $onPlans = $plans[$module->value];
            if ($enabled === Modules::isEnabled($module) && $players === Modules::players($module) && $onPlans === Modules::plans($module)) {
                continue;
            }
            Modules::save($module, $enabled, $players, $onPlans);
            $changed[] = $module;
            (new AuditService())->addAuditLog(sprintf(
                'module %s %s, testeurs : %s, plans : %s',
                $module->value,
                $enabled ? 'activé' : 'désactivé',
                $players === [] ? 'aucun' : implode(', ', $players),
                $onPlans === [] ? 'aucun' : implode(', ', $onPlans)
            ));
        }
        $touched = static fn (Module ...$modules): bool => array_filter($modules, static fn (Module $m): bool => in_array($m, $changed, true)) !== [];
        if ($touched(Module::Biomes, Module::BiomesWeather, Module::Materials, Module::LevelLowerView)) {
            // The cached boards show the weather, the material and the level below
            BoardChanges::world();
        }
        if ($touched(Module::Biomes, Module::BiomesCrossing)) {
            (new BiomeCrossingService())->endStrandedEffects();
        }

        return $changed === []
            ? 'Aucun changement.'
            : 'Modules enregistrés : ' . implode(', ', array_map(static fn (Module $m): string => $m->label(), $changed)) . '.';
    });
}

$csrf = new CsrfProtectionService();

// Each module under its parent, drawn as a tree: one line segment per level
/** @param list<string> $branch segment classes, from the root down */
$row = static function (Module $module, array $branch): string {
    $parent = $module->parent();
    // Under its parent, "Biomes : météo" reads "Météo"
    $label = $parent !== null && str_starts_with($module->label(), $parent->label() . ' : ')
        ? mb_strtoupper(mb_substr($module->label(), mb_strlen($parent->label()) + 3, 1)) . mb_substr($module->label(), mb_strlen($parent->label()) + 4)
        : $module->label();
    $status = $parent !== null && !Modules::used($parent)
        ? ' <span class="badge badge-warning" title="' . e('Module ' . $parent->label() . ' désactivé partout') . '">sans effet</span>'
        : '';

    return '<tr><td class="text-center"><input type="checkbox" name="enabled[' . e($module->value) . ']" aria-label="' . e($module->label()) . '" ' . checked(Modules::isEnabled($module)) . '></td>'
        . '<td><div class="module-tree">' . implode('', array_map(static fn (string $c): string => '<span class="module-tree-' . $c . '" aria-hidden="true"></span>', $branch)) . '<div>'
        . '<strong>' . e($label) . '</strong>' . $status
        . '<br><small class="text-muted">' . e($module->description()) . '</small></div></div></td>'
        . '<td>' . (!$module->hasTesters() ? '' : formInput('players[' . $module->value . ']', implode(', ', Modules::players($module)), 'class="form-control form-control-sm" placeholder="12, 40"')) . '</td>'
        . '<td>' . formInput('plans[' . $module->value . ']', implode(', ', Modules::plans($module)), 'class="form-control form-control-sm" placeholder="demo_biomes" list="module-plans"') . '</td></tr>';
};
/** @param list<string> $indent */
$tree = static function (?Module $parent, array $indent) use (&$tree, $row): string {
    $children = array_values(array_filter(Module::cases(), static fn (Module $m): bool => $m->parent() === $parent));
    $html = '';
    foreach ($children as $i => $module) {
        $last = $i === count($children) - 1;
        $html .= $row($module, $parent === null ? [] : [...$indent, $last ? 'end' : 'tee'])
            . $tree($module, $parent === null ? [] : [...$indent, $last ? 'space' : 'pipe']);
    }

    return $html;
};
$rows = $tree(null, []);

$content = '<form method="post" class="admin-batch">' . $csrf->renderTokenField()
    . '<table class="table table-sm table-hover"><thead><tr><th class="text-center text-nowrap" style="width:1%">Pour tous</th><th>Module</th>'
    . '<th title="Matricules séparés par des virgules. Les testeurs ont le module même quand il est désactivé, tant que son module parent est activé.">Testeurs</th>'
    . '<th title="Plans séparés par des virgules. Sur ces plans, tout le monde a le module même quand il est désactivé, tant que son module parent est activé sur le même plan." style="min-width:12rem">Plans</th></tr></thead>'
    . '<tbody>' . $rows . '</tbody></table>'
    . '<datalist id="module-plans">' . implode('', array_map(static fn (string $slug): string => '<option value="' . e($slug) . '">', array_keys(plans()->all()))) . '</datalist>'
    . '<div class="admin-save-bar"><button type="submit" class="btn btn-primary">Enregistrer</button></div>'
    . '</form>';

echo admin_layout('Modules', $content, [
    'intro' => 'Un module est une fonctionnalité complète du jeu. Le désactiver ne supprime aucune donnée :'
        . ' le jeu arrête juste de s\'en servir, et tout reprend à la réactivation.',
]);
