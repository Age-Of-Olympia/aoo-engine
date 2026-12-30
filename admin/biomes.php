<?php
/** Biomes: the types ("forêt") and the zones of each plan ("Forêt du Nord"). */
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Module\Module;
use App\Module\Modules;
use App\Service\CsrfProtectionService;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeAutoRulesService;
use App\Service\Map\BiomeCellService;
use App\Service\Map\BiomeGrowthService;
use App\Service\Map\MaterialService;
use App\Service\Map\WeatherService;

$service = new BiomeAdminService();
$token = '<input type="hidden" name="csrf_token" value="' . e((new CsrfProtectionService())->generateToken()) . '">';
$plan = (string) ($_GET['plan'] ?? '');
$types = $service->types();
$typeChoices = array_column($types, 'label', 'id');
$effects = [];
foreach ((new \App\Service\EffectService())->getAllEffects() as $catalogEffect) {
    $effects[$catalogEffect->getName()] = $catalogEffect->getLabel() !== ''
        ? $catalogEffect->getLabel() . ' (' . $catalogEffect->getName() . ')'
        : $catalogEffect->getName();
}
asort($effects);
$crossingHelp = '<p class="text-muted small">Le message s\'affiche au joueur après son pas, et reste dans ses évènements.'
    . ' L\'effet se pose à l\'entrée ; à la sortie, le jeu le retire, ou le laisse jusqu\'au bout de sa durée.'
    . ' Là où des biomes se chevauchent, le joueur n\'a que l\'effet du biome le plus haut parmi ceux qui en règlent un ;'
    . ' "Aucun effet" bloque aussi ceux des biomes en dessous.</p>';

/**
 * A POST form to biomes-save.php with its action and hidden fields.
 *
 * @param array<string, int|string> $hidden
 */
function biome_form(string $token, string $action, string $body, array $hidden = [], string $attrs = ''): string
{
    $fields = '';
    foreach ($hidden + ['action' => $action] as $name => $value) {
        $fields .= '<input type="hidden" name="' . e($name) . '" value="' . e((string) $value) . '">';
    }

    return '<form method="post" action="/admin/biomes-save.php"' . ($attrs !== '' ? ' ' . $attrs : '') . '>'
        . $token . $fields . $body . '</form>';
}

/**
 * The fields of what entering and leaving does, for a type or one biome.
 *
 * @param array<string, mixed> $values as stored (BiomeAdminService::crossing)
 * @param array<string, string> $effects name => label
 */
function crossing_fields(array $values, array $effects, bool $forBiome): string
{
    $effect = $values['enter_effect'] ?? null;
    $effectChoices = [BiomeAdminService::NOT_SET => $forBiome ? 'Comme le type' : 'Non réglé (celui du biome en dessous)', '' => 'Aucun effet'] + $effects;
    $inherited = $forBiome ? 'placeholder="Vide : celui du type"' : 'placeholder="Vide : aucun message"';

    $weatherChoices = [BiomeAdminService::NOT_SET => $forBiome ? 'Comme le type' : 'Non réglée (celle du biome en dessous, sinon du plan)', '' => 'Aucune météo']
        + array_map(static fn (array $weather): string => $weather['label'] . ' (' . $weather['code'] . ')', (new WeatherService())->all());

    return '<div class="form-row">'
        . formField('Météo', formSelect('weather', $weatherChoices, $values['weather'] ?? BiomeAdminService::NOT_SET), 'form-group col-md-6',
            'Remplace celle du plan, sauf sous terre. Une marque <code>meteo_</code> sur la case reste prioritaire.')
        . '</div><div class="form-row">'
        . formField('Message à l\'entrée', formTextarea('enter_message', (string) ($values['enter_message'] ?? ''), 2, $inherited), 'form-group col-md-6')
        . formField('Message à la sortie', formTextarea('exit_message', (string) ($values['exit_message'] ?? ''), 2, $inherited), 'form-group col-md-6')
        . '</div><div class="form-row align-items-end">'
        . formField('Effet à l\'entrée', formSelect('enter_effect', $effectChoices, $effect ?? BiomeAdminService::NOT_SET), 'form-group col-md-4')
        . formField('Durée (tours)', formInput('enter_effect_turns', isset($values['enter_effect_turns']) ? (string) $values['enter_effect_turns'] : '', 'type="number" min="0" placeholder="sans fin"'), 'form-group col-md-2')
        . formField('Intensité', formInput('enter_effect_value', (string) ($values['enter_effect_value'] ?? 1), 'type="number" min="1"'), 'form-group col-md-2')
        . '<div class="form-group col-md-4">' . formCheckbox('enter_effect_ends_on_exit', (bool) ($values['enter_effect_ends_on_exit'] ?? true), 'Effet retiré à la sortie') . '</div>'
        . '</div>';
}

$content = '';
if (!Modules::used(Module::Biomes)) {
    $content .= '<div class="alert alert-warning">Le module Biomes est désactivé : les biomes n\'ont aucun effet en jeu.'
        . ' On l\'active dans <a href="/admin/modules.php">Administration › Modules</a>.</div>';
}

// Types
$terrains = $service->groundTerrains();
$paletteLink = static fn (int $typeId): string => '?' . e(http_build_query(array_filter(['plan' => $plan, 'palette' => $typeId]))) . '#palette';
$paletteSummary = static fn (array $type): string => '<div class="small text-muted mt-1">Sols : '
    . ($type['grounds'] === []
        ? 'tout sol'
        : e(implode(' · ', array_map(static fn (string $terrain, int $share): string => $terrain . ' ' . $share . ' %', array_keys($type['grounds']), $type['grounds']))))
    . ' — <a href="' . $paletteLink($type['id']) . '">Palette</a>'
    . ' — <a href="?' . e(http_build_query(array_filter(['plan' => $plan, 'crossing' => $type['id']]))) . '#crossing">Météo, entrée et sortie</a>'
    . ' — <a href="?' . e(http_build_query(array_filter(['plan' => $plan, 'levels' => $type['id']]))) . '#levels">Niveaux et pousse</a>'
    . ' — <a href="?' . e(http_build_query(array_filter(['plan' => $plan, 'rules' => $type['id']]))) . '#rules">Matière, construction, déplacements, creusage et actions</a></div>';
$rows = [];
$deletes = '';
foreach ($types as $type) {
    $n = static fn (string $field): string => 'type[' . $type['id'] . '][' . $field . ']';
    $rows[] = '<tr><td><div class="d-flex gap-2">'
        . formInput($n('name'), $type['name'], 'class="form-control form-control-sm" pattern="' . BiomeAdminService::TYPE_NAME_PATTERN . '" required')
        . formInput($n('label'), $type['label'], 'class="form-control form-control-sm" required')
        . formInput($n('color'), $type['color'], 'type="color" class="form-control form-control-sm" style="width:4em"')
        . formInput($n('patch_scale'), (string) $type['patch_scale'], 'type="number" min="1" max="' . BiomeAdminService::MAX_PATCH_SCALE
            . '" class="form-control form-control-sm" style="width:5em" title="Taille des plaques du pinceau, en cases"')
        . formInput($n('edge_width'), (string) $type['edge_width'], 'type="number" min="0" max="' . BiomeAdminService::MAX_EDGE_WIDTH
            . '" class="form-control form-control-sm" style="width:5em" title="Lisière du pinceau, en cases (0 : bord droit)"')
        . '</div>' . $paletteSummary($type)
        . '</td><td>' . $type['biomes'] . '</td><td>'
        // The button belongs to its own form, after the table: forms do not nest
        . ($type['biomes'] === 0
            ? '<button class="btn btn-sm btn-outline-danger" type="submit" form="type-delete-' . $type['id'] . '" data-confirm="' . e('Supprimer le type ' . $type['label'] . ' ?') . '">Supprimer</button>'
            : '')
        . '</td></tr>';
    if ($type['biomes'] === 0) {
        $deletes .= biome_form($token, 'delete_type', '', ['id' => $type['id']], 'id="type-delete-' . $type['id'] . '"');
    }
}
$addType = biome_form($token, 'save_type', '<div class="d-flex flex-wrap gap-2 align-items-end">'
    . formField('Nom technique', formInput('name', '', 'placeholder="foret" required'), 'mb-0')
    . formField('Libellé', formInput('label', '', 'placeholder="Forêt" required'), 'mb-0')
    . formField('Couleur', formInput('color', '#3f6b4f', 'type="color" style="width:4em"'), 'mb-0')
    . '<button class="btn btn-primary" type="submit">Ajouter le type</button></div>', ['id' => 0]);
$content .= formCard('Types de biome', ($types === []
        ? '<p class="text-muted">Aucun type pour l\'instant.</p>'
        : biome_form($token, 'save_types', renderTable(['Nom technique, libellé, couleur, taille des plaques, lisière et sols', 'Biomes', ''], $rows)
            . '<div class="admin-save-bar"><button type="submit" class="btn btn-primary">Enregistrer</button></div>', [], 'class="admin-batch"') . $deletes)
    . '<p class="text-muted small">Les deux cases à côté de la couleur règlent le pinceau de biome, en cases : la taille des plaques,'
    . ' puis la lisière (jusqu\'où le sol d\'à côté entre dans le biome ; 0 : bord droit).</p>'
    . '<hr>' . $addType);

// The palette of one type: any number of terrains, shares adding up to 100 %
$paletteType = null;
foreach ($types as $type) {
    if ($type['id'] === (int) ($_GET['palette'] ?? 0)) {
        $paletteType = $type;
    }
}
if ($paletteType !== null) {
    $choices = array_combine($terrains, $terrains);
    $lines = array_pad(array_map(null, array_keys($paletteType['grounds']), $paletteType['grounds']), BiomeAdminService::DEFAULT_GROUNDS, [null, null]);
    $paletteRows = '';
    foreach ($lines as [$terrain, $share]) {
        $paletteRows .= '<div class="form-row align-items-end mb-2">'
            . formField('Terrain', formSelect('terrain[]', $choices, $terrain, '— aucun —'), 'form-group col-md-5 mb-0')
            . formField('Part', formInput('share[]', $share === null ? '' : (string) $share, 'type="number" min="1" max="' . BiomeAdminService::FULL_PALETTE . '" placeholder="%"'), 'form-group col-md-2 mb-0')
            . '</div>';
    }
    $content .= '<div id="palette">' . formCard('Palette de ' . $paletteType['label'], $terrains === []
        ? '<p class="text-muted">Aucun terrain classé sur ce serveur. Classez les sols d\'un plan dans'
            . ' <a href="/admin/terrain-transitions.php">Transitions de terrain</a> : chaque terrain apparaît ensuite dans cette liste.</p>'
        : '<p class="text-muted small">Dans les biomes de ce type, les plantes ne poussent que sur ces terrains, leurs tuiles et les transitions'
            . ' entre eux ; le pinceau de biome les peint selon leurs parts, qui font ' . BiomeAdminService::FULL_PALETTE . ' % tout juste.'
            . ' L\'enregistrement génère les transitions qui manquent entre ces terrains : 14 tuiles pour deux sols, 78 pour trois,'
            . ' 252 pour quatre, 620 pour cinq.'
            . ' Sans aucun terrain, les plantes poussent sur tout sol.</p>'
            . biome_form($token, 'save_palette', '<div id="palette-rows">' . $paletteRows . '</div>'
                . '<button class="btn btn-sm btn-outline-secondary mb-2" type="button" id="palette-add">Ajouter un sol</button>'
                . '<p id="palette-total" class="small"></p>'
                . '<button class="btn btn-primary" type="submit">Enregistrer la palette</button>'
                . ' <a class="btn btn-outline-secondary" href="?' . e(http_build_query(array_filter(['plan' => $plan]))) . '">Fermer</a>',
                ['id' => $paletteType['id'], 'plan_filter' => $plan, 'palette' => $paletteType['id']], 'id="palette-form"')
            . '<script>
                /* Live total of the shares whose terrain is chosen */
                (function () {
                    var form = document.getElementById("palette-form");
                    var total = document.getElementById("palette-total");
                    function refresh() {
                        var sum = 0;
                        form.querySelectorAll(".form-row").forEach(function (row) {
                            if (row.querySelector("select").value !== "") {
                                sum += parseInt(row.querySelector("input").value, 10) || 0;
                            }
                        });
                        total.textContent = "Total : " + sum + " %";
                        total.style.color = sum === ' . BiomeAdminService::FULL_PALETTE . ' || sum === 0 ? "" : "var(--danger, #c0392b)";
                    }
                    document.getElementById("palette-add").addEventListener("click", function () {
                        var rows = document.getElementById("palette-rows");
                        var row = rows.lastElementChild.cloneNode(true);
                        row.querySelector("select").value = "";
                        row.querySelector("input").value = "";
                        rows.appendChild(row);
                    });
                    form.addEventListener("input", refresh);
                    form.addEventListener("change", refresh);
                    refresh();
                })();
            </script>'
    ) . '</div>';
}

// What entering and leaving a biome of one type does
foreach ($types as $type) {
    if ($type['id'] !== (int) ($_GET['crossing'] ?? 0)) {
        continue;
    }
    $content .= '<div id="crossing">' . formCard('Météo, entrée et sortie : ' . $type['label'], $crossingHelp
        . biome_form($token, 'save_type_crossing',
            crossing_fields($service->crossing('biome_types', $type['id']), $effects, false)
            . '<button class="btn btn-primary" type="submit">Enregistrer</button>'
            . ' <a class="btn btn-outline-secondary" href="?' . e(http_build_query(array_filter(['plan' => $plan]))) . '">Fermer</a>',
            ['id' => $type['id'], 'plan_filter' => $plan, 'crossing' => $type['id']])
    ) . '</div>';
}

/**
 * The actions a type allows: all, or only the actions and types picked.
 *
 * @param array{actions: list<string>, types: list<string>}|null $allowed
 */
function allowed_actions_fields(?array $allowed): string
{
    $types = '';
    foreach ((new \App\Service\Action\ActionTypeRegistry())->assignableTypes() as $key => $label) {
        $checked = in_array($key, $allowed['types'] ?? [], true) ? ' checked' : '';
        $types .= '<label class="mr-3"><input type="checkbox" name="allowed_types[]" value="' . e($key) . '"' . $checked . '> ' . e($label) . '</label>';
    }
    $actions = '';
    foreach ((new \App\Action\Schema\OptionCatalog())->actions() as $name) {
        $selected = in_array($name, $allowed['actions'] ?? [], true) ? ' selected' : '';
        $actions .= '<option value="' . e($name) . '"' . $selected . '>' . e($name) . '</option>';
    }

    return formField('Actions permises', formSelect('actions_limited', ['0' => 'Toutes', '1' => 'Seulement celles choisies ci-dessous'], $allowed === null ? '0' : '1'), 'form-group',
            'Sur toutes les cases du biome, à tous les niveaux où ce type est présent. Là où plusieurs biomes se superposent, une action doit être permise par chacun.'
            . ' Une action est permise si elle est choisie, ou si l\'un de ses types l\'est.')
        . formField('Types d\'action permis', '<div>' . $types . '</div>', 'form-group', 'Un type couvre aussi ses sous-types : « Attaque » permet le corps à corps et le tir.')
        . formField('Actions permises une à une', '<select class="form-control" name="allowed_actions[]" multiple size="10">' . $actions . '</select>', 'form-group',
            'Ctrl + clic pour en choisir plusieurs.');
}

// What fills the underground of one type, and what it forbids
foreach ($types as $type) {
    if ($type['id'] !== (int) ($_GET['rules'] ?? 0)) {
        continue;
    }
    $rules = $service->rules($type['id']);
    $content .= '<div id="rules">' . formCard('Matière, construction, déplacements, creusage et actions : ' . $type['label'],
        biome_form($token, 'save_rules', formField('Matière par défaut sous terre',
            formSelect('material', array_column((new MaterialService())->all(), 'label', 'code'), $rules['material'], 'Non réglée (biome en dessous, sinon roche noire)'), 'form-group',
            'Elle remplit les cases sans sol. Une matière peinte dans Tiled la remplace. Pour la matière sous une forêt, réglez le type présent sous elle (Caverne).'
            . ' Liste et creusage : page <a href="/admin/materials.php">Matières</a>.')
            . '<div class="form-row">'
            . formField('Construire', formSelect('can_build',
                [BiomeAdminService::NOT_SET => 'Non réglé (biome en dessous, sinon autorisé)', '1' => 'Autorisé', '0' => 'Interdit'],
                isset($rules['can_build']) ? (string) $rules['can_build'] : BiomeAdminService::NOT_SET), 'form-group col-md-4')
            . formField('Message du refus', formInput('build_refusal', (string) $rules['build_refusal'], 'maxlength="255" placeholder="On ne peut pas construire ici."'), 'form-group col-md-8')
            . '</div>'
            . formField('Déplacements', formSelect('free_moves',
                [BiomeAdminService::NOT_SET => 'Non réglés (biome en dessous, sinon ceux du plan)', '1' => 'Gratuits', '0' => 'Payants'],
                isset($rules['free_moves']) ? (string) $rules['free_moves'] : BiomeAdminService::NOT_SET), 'form-group',
                'Gratuits : un pas qui part du biome ne coûte aucun mouvement. Payants : un pas coûte un mouvement, même si le plan les rend gratuits.')
            . formField('Boussole', formSelect('compass',
                [BiomeAdminService::NOT_SET => 'Non réglée (biome en dessous, sinon aucune)', '1' => 'Affichée', '0' => 'Masquée'],
                isset($rules['compass']) ? (string) $rules['compass'] : BiomeAdminService::NOT_SET), 'form-group',
                'Affichée : la fiche de la case indique à quelle distance et dans quelle direction se trouve le passage le plus proche qui monte au niveau du dessus. Un passage qui descend n\'apparaît jamais.')
            . formField('Part maximum creusée par les joueurs (%)', formInput('dig_share_max', (string) $rules['dig_share_max'], 'type="number" min="0" max="100" placeholder="sans limite"'), 'form-group',
                'Sur chaque niveau, la part des cases d\'un biome que les joueurs peuvent creuser. Vide : le biome en dessous décide, sinon pas de limite.'
                . ' Le message du refus se règle sur la matière, page <a href="/admin/materials.php">Matières</a>.')
            . allowed_actions_fields($service->allowedActions($type['id']))
            . '<button class="btn btn-primary" type="submit">Enregistrer</button>'
            . ' <a class="btn btn-outline-secondary" href="?' . e(http_build_query(array_filter(['plan' => $plan]))) . '">Fermer</a>',
            ['id' => $type['id'], 'plan_filter' => $plan, 'rules' => $type['id']])
    ) . '</div>';
}

// The types found on the levels of one type
const EMPTY_LINES = 2;
foreach ($types as $type) {
    if ($type['id'] !== (int) ($_GET['levels'] ?? 0)) {
        continue;
    }
    $levelTypes = array_column(array_filter($types, static fn (array $other): bool => $other['id'] !== $type['id']), 'label', 'id');
    $levelRows = '';
    foreach ([...$service->levels($type['id']), ...array_fill(0, EMPTY_LINES, ['z_min' => null, 'z_max' => null, 'type_id' => null])] as $level) {
        $levelRows .= '<div class="form-row align-items-end mb-2">'
            . formField('Du niveau z', formInput('level_min[]', (string) $level['z_min'], 'type="number" placeholder="sans limite"'), 'form-group col-md-2 mb-0')
            . formField('au niveau z', formInput('level_max[]', (string) $level['z_max'], 'type="number" placeholder="sans limite"'), 'form-group col-md-2 mb-0')
            . formField('Type', formSelect('level_type[]', $levelTypes, $level['type_id'] === null ? null : (string) $level['type_id'], '— aucun —'), 'form-group col-md-5 mb-0')
            . '</div>';
    }
    $content .= '<div id="levels">' . formCard('Niveaux : ' . $type['label'],
        '<p class="text-muted small">Le type de biome présent par défaut à certains niveaux, sous ou au-dessus de chaque biome de ce type,'
        . ' sans rien dessiner. Exemple : sous une forêt, une caverne "sans limite" au niveau -1.'
        . ' Pour une exception à un endroit précis, dessinez un biome limité à ses niveaux.</p>'
        . biome_form($token, 'save_levels', $levelRows
            . '<button class="btn btn-primary" type="submit">Enregistrer</button>'
            . ' <a class="btn btn-outline-secondary" href="?' . e(http_build_query(array_filter(['plan' => $plan]))) . '">Fermer</a>',
            ['id' => $type['id'], 'plan_filter' => $plan, 'levels' => $type['id']])
    );

    $growable = $service->growableTypes();
    $growthRows = '';
    $growthLine = static fn (?int $raceId, ?int $chance, ?float $density): string => '<div class="form-row align-items-end mb-2">'
        . formField('Type', formSelect('race_id[]', $growable, $raceId === null ? null : (string) $raceId, '— aucun —'), 'form-group col-md-5 mb-0')
        . formField('Chance : 1 sur', formInput('chance[]', (string) ($chance ?? 20), 'type="number" min="1"'), 'form-group col-md-2 mb-0')
        . formField('Pour 100 cases', formInput('density[]', (string) ($density ?? 5), 'type="number" min="0.01" max="100" step="0.01"'), 'form-group col-md-2 mb-0')
        . '</div>';
    foreach ($service->typePopulations($type['id']) as $raceId => $population) {
        $growthRows .= $growthLine($raceId, $population['chance'], $population['density']);
    }
    $content .= formCard('Pousse par défaut : ' . $type['label'],
        '<p class="text-muted small">Ce qui pousse là où ce type est présent par défaut sous un autre : des champignons réglés une fois'
        . ' sur la caverne poussent sous toutes les forêts. La densité se calcule sous chaque forêt.'
        . ' Un biome dessiné de ce type garde ses propres réglages.</p>'
        . biome_form($token, 'save_type_populations', $growthRows . str_repeat($growthLine(null, null, null), EMPTY_LINES)
            . '<button class="btn btn-primary" type="submit">Enregistrer</button>',
            ['id' => $type['id'], 'plan_filter' => $plan, 'levels' => $type['id']])
    ) . '</div>';
}

// Biomes
$editId = (int) ($_GET['edit'] ?? 0);
$biomes = $service->biomes($plan);
$edited = null;
$rows = [];
foreach ($biomes as $biome) {
    if ($biome['id'] === $editId) {
        $edited = $biome;
    }
    $rows[] = '<tr><td><span class="badge" style="background:' . e($biome['color']) . '">&nbsp;</span> '
        . e($biome['name']) . ($biome['is_default'] ? ' <small class="text-muted">(par défaut)</small>' : '') . ($biome['is_transition'] ? ' <small class="text-muted">(transition)</small>' : '') . '</td><td>' . e($biome['type']) . '</td><td>' . e($biome['plan']) . '</td>'
        . '<td>' . $biome['cells'] . '</td>'
        . '<td>' . $biome['stack_order'] . '</td><td class="text-nowrap">'
        . '<a class="btn btn-sm btn-outline-primary" href="?' . e(http_build_query(['plan' => $plan, 'edit' => $biome['id']])) . '#biome-form">Modifier</a> '
        . biome_form($token, 'delete_biome', '<button class="btn btn-sm btn-outline-danger" type="submit">Supprimer</button>',
            ['id' => $biome['id'], 'plan_filter' => $plan],
            'class="d-inline" data-confirm="' . e('Supprimer le biome ' . $biome['name'] . ' ?') . '"')
        . '</td></tr>';
}

// Transition tiles a single biome covers, per plan on the list
const LONE_TRANSITIONS_SHOWN = 5;
$loneWarnings = '';
$biomeCells = new BiomeCellService();
foreach (array_unique(array_column($biomes, 'plan')) as $biomePlan) {
    $lone = $biomeCells->loneTransitions($biomePlan);
    if ($lone === []) {
        continue;
    }
    $examples = implode(', ', array_map(
        static fn (array $cell): string => '(' . $cell[0] . ', ' . $cell[1] . ')',
        array_slice($lone, 0, LONE_TRANSITIONS_SHOWN)
    ));
    $loneWarnings .= '<div class="alert alert-warning">Plan ' . e($biomePlan) . ' : ' . count($lone)
        . ' tuile(s) de transition dans un seul biome, par exemple ' . $examples . (count($lone) > LONE_TRANSITIONS_SHOWN ? '…' : '') . '.'
        . ' Le sol y marque la rencontre de deux biomes, mais un seul contour couvre la case :'
        . ' en général, il manque une rangée au contour du biome voisin.'
        . ' Le calque Biomes de Tiled les affiche sans contour pointillé.</div>';
}

$filter = '<form method="get" class="d-flex gap-2 align-items-center mb-2">'
    . formSelect('plan', plan_choices(), $plan !== '' ? $plan : null, 'Plan : tous', 'class="form-control form-control-sm w-auto" data-autosubmit')
    . '<small class="text-muted">' . count($biomes) . ' biome(s)</small></form>';

// Of the edited biome only: it reads every level of the map under it
$galleries = '';
if ($edited) {
    $dug = (new \App\Service\Map\DigLimitService())->countedByLevel($edited['id'], $edited['plan']);
    $galleries = $dug === [] ? '' : '<p class="text-muted small">Galeries (creusées ou dessinées) : '
        . implode(', ', array_map(static fn (int $z, int $cells): string => 'z ' . $z . ' : ' . $cells, array_keys($dug), $dug)) . '.</p>';
}

$form = $types === []
    ? '<p class="text-muted">Créez d\'abord un type de biome.</p>'
    : biome_form($token, 'save_biome',
        '<div class="form-row">'
        . formField('Nom', formInput('name', $edited['name'] ?? '', 'placeholder="Forêt du Nord" required'), 'form-group col-md-4')
        . formField('Type', formSelect('type_id', $typeChoices, isset($edited) ? (string) array_search($edited['type'], $typeChoices, true) : null), 'form-group col-md-3')
        . formField('Plan', formSelect('plan', plan_choices(), $edited['plan'] ?? ($plan !== '' ? $plan : null)), 'form-group col-md-3')
        . formField('Empilement', formInput('stack_order', (string) ($edited['stack_order'] ?? 0), 'type="number"'), 'form-group col-md-2',
            'Là où des biomes se chevauchent, la case est dans chacun d\'eux. Pour chaque réglage (effet, pousse),'
            . ' le jeu prend le biome le plus haut parmi ceux qui le définissent.')
        . '</div>'
        . '<div class="form-row">'
        . formField('Du niveau z', formInput('z_min', (string) ($edited['z_min'] ?? ''), 'type="number" placeholder="sans limite"'), 'form-group col-md-2')
        . formField('au niveau z', formInput('z_max', (string) ($edited['z_max'] ?? ''), 'type="number" placeholder="sans limite"'), 'form-group col-md-2')
        . '<div class="form-group col-md-8 text-muted small align-self-end">Vide : le biome vaut à tous les niveaux.'
        . ' Un lac se limite en général à la surface (de 0 à 0).</div></div>'
        . formField('Graine du pinceau', formInput('seed', isset($edited) ? (string) $edited['seed'] : '', 'type="number" min="1" placeholder="tirée au hasard"'), 'form-group',
            'Le pinceau de biome tire ses plaques de sol à partir de cette graine : une autre graine donne un autre tirage.')
        . formCheckbox('is_default', $edited['is_default'] ?? false, 'Biome par défaut du plan : partout où aucune zone n\'est dessinée')
        . '<p class="text-muted small">Il va avec l\'image de fond du plan, celle des cases sans sol. Il n\'a pas de zone : le jeu ignore les coins ci-dessous.</p>'
        . formField('Coins de la zone', formTextarea('zone', $edited['zone'] ?? '', 2, 'placeholder="0,0  10,0  10,8  0,8"'), 'form-group',
            'Les coins du contour au format x,y, séparés par des espaces, dans l\'ordre où on en fait le tour.'
            . ' Les coordonnées désignent les angles des cases : la case (x, y) va de l\'angle x,y à l\'angle x+1,y+1.'
            . ' Ainsi, <code>0,0 10,0 10,8 0,8</code> couvre les cases de (0, 0) à (9, 7).'
            . '<br>Une case fait partie du biome quand son centre est dans le contour ou sur un de ses côtés.'
            . ' La page accepte toutes les formes (en L, en couloir, en spirale, avec des côtés en diagonale), tant que le contour ne se croise pas.'
            . '<br>Pour une clairière dans une forêt, entrez dans la clairière par un côté, faites-en le tour, puis ressortez par le même chemin :'
            . ' <code>0,0 10,0 10,10 0,10 0,4 4,4 4,6 6,6 6,4 4,4 0,4</code> laisse un trou de (4, 4) à (5, 5).'
            . ' Pour deux morceaux séparés, créez deux biomes du même type.')
        . '<button class="btn btn-primary" type="submit">' . ($edited ? 'Enregistrer' : 'Ajouter le biome') . '</button>'
        . ($edited ? ' <a class="btn btn-outline-secondary" href="?' . e(http_build_query(['plan' => $plan])) . '">Annuler</a>' : ''),
        ['id' => $edited['id'] ?? 0, 'plan_filter' => $plan], 'id="biome-form"');

// What grows in the biome being edited
$populationsCard = '';
if ($edited) {
    $hidden = ['id' => $edited['id'], 'edit' => $edited['id'], 'plan_filter' => $plan];
    $numbers = static fn (array $p): string =>
        formField('Chance : 1 sur', formInput('chance', (string) ($p['chance'] ?? 20), 'type="number" min="1" required'), 'form-group col-md-2 mb-0')
        . formField('Pour 100 cases', formInput('density', (string) ($p['density'] ?? 5), 'type="number" min="0.01" max="100" step="0.01" required'), 'form-group col-md-2 mb-0')
        . formField('z min', formInput('z_min', (string) ($p['z_min'] ?? 0), 'type="number" required'), 'form-group col-md-1 mb-0')
        . formField('z max', formInput('z_max', (string) ($p['z_max'] ?? 0), 'type="number" required'), 'form-group col-md-1 mb-0');
    $populationRows = [];
    $growth = new BiomeGrowthService();
    foreach ($service->populations($edited['id']) as $population) {
        $cap = $growth->cap(['biome_id' => $edited['id']] + $population);
        $populationRows[] = '<tr><td>' . e($population['label'])
            . '<br><small class="text-muted">≈ ' . $cap . ' aujourd\'hui</small></td><td>'
            . biome_form($token, 'save_population', '<div class="form-row align-items-end">' . $numbers($population)
                . '<div class="col-md-2"><button class="btn btn-sm btn-primary" type="submit">Enregistrer</button></div></div>',
                $hidden + ['race_id' => $population['race_id']])
            . '</td><td>'
            . biome_form($token, 'delete_population', '<button class="btn btn-sm btn-outline-danger" type="submit">Retirer</button>',
                $hidden + ['population_id' => $population['id']])
            . '</td></tr>';
    }
    $populationsCard = '<div id="populations">' . formCard('Ce qui vit dans ' . $edited['name'],
        '<p class="text-muted">Chaque nuit, chaque case libre du biome (sol posé ou image de fond du plan, rien dessus) a une chance sur N'
        . ' de voir pousser ce type, tant que le biome en compte moins que sa densité :'
        . ' 5 pour 100 cases, sur un biome de 300 cases avec du sol, arrête la pousse à 15, plantations des joueurs comprises.'
        . ' Les cases sous une route ou un bâtiment ne comptent pas.</p>'
        . '<p class="text-muted">Les monstres apparaissent de la même façon, mais jamais à côté d\'un joueur (distance à régler dans Monstres › Réglages). Ils ne comptent pas dans la densité des plantes.</p>'
        . '<p class="text-muted">Là où des biomes se chevauchent, seul pousse ce que règle le biome le plus haut.'
        . ' Un biome sans aucun type dans cette liste laisse pousser ceux du biome en dessous, sauf si on coche la case.</p>'
        . biome_form($token, 'save_nothing_grows', formCheckbox('nothing_grows', $edited['nothing_grows'], 'Rien ne pousse dans ce biome')
            . '<button class="btn btn-sm btn-primary mb-3" type="submit">Enregistrer</button>', $hidden)
        . ($populationRows === [] ? '<p class="text-muted">Rien ne pousse encore ici.</p>' : renderTable(['Type', 'Réglages', ''], $populationRows))
        . '<hr>' . biome_form($token, 'save_population', '<div class="form-row align-items-end">'
            . formField('Type', formSelect('race_id', $service->growableTypes(), null, '— Choisir —', 'required'), 'form-group col-md-4 mb-0')
            . $numbers([])
            . '<div class="col-md-2"><button class="btn btn-primary" type="submit">Ajouter</button></div></div>', $hidden)
    ) . '</div>';
}

$content .= formCard('Biomes', $loneWarnings . $filter
    . ($biomes === [] ? '<p class="text-muted">Aucun biome.</p>' : renderTable(['Biome', 'Type', 'Plan', 'Cases', 'Empilement', ''], $rows))
    . '<hr><h5>' . ($edited ? 'Modifier ' . e($edited['name']) : 'Nouveau biome') . '</h5>' . $galleries . $form
    . ($edited ? biome_form($token, 'reseed_biome', '<button class="btn btn-sm btn-outline-secondary mt-2" type="submit" title="Tire une nouvelle graine : le prochain coup de pinceau de biome dessine d\'autres plaques">Nouveau tirage du pinceau</button>', ['id' => $edited['id'], 'plan_filter' => $plan, 'edit' => $edited['id']]) : ''))
    . $populationsCard
    . ($edited ? '<div id="biome-crossing">' . formCard('Météo, entrée et sortie : ' . $edited['name'], $crossingHelp
        . '<p class="text-muted small">Ce qui reste vide ou « Comme le type » reprend le réglage du type.</p>'
        . biome_form($token, 'save_biome_crossing',
            crossing_fields($service->crossing('biomes', $edited['id']), $effects, true)
            . '<button class="btn btn-primary" type="submit">Enregistrer</button>',
            ['id' => $edited['id'], 'plan_filter' => $plan, 'edit' => $edited['id']])
    ) . '</div>' : '');

// Biome auto: what each ground, element, tree and background image stands for
const RULE_IGNORED = '0';
$autoRules = new BiomeAutoRulesService();
$savedRules = $autoRules->savedFor($plan);
$onOnePlan = $plan !== BiomeAutoRulesService::EVERY_PLAN;
$ruleTables = '';
foreach ($autoRules->used($plan) as $kind => $usedNames) {
    $named = $savedRules[$kind] ?? [];
    $ruleRows = [];
    // A name no map shows any more keeps its rule
    foreach ($usedNames + array_fill_keys(array_keys($named), 0) as $name => $count) {
        $rule = $named[$name] ?? null;
        $field = 'rule[' . $kind . '][' . count($ruleRows) . ']';
        $ruleRows[] = '<tr><td><input type="hidden" name="' . e($field) . '[name]" value="' . e((string) $name) . '">' . e((string) $name) . ' <small class="text-muted">' . $count . '</small></td><td>'
            . formSelect($field . '[type]', [RULE_IGNORED => 'À ignorer'] + $typeChoices, $rule === null ? null : (string) ($rule['type'] ?? RULE_IGNORED),
                $onOnePlan ? 'Comme les autres plans' : ($kind === 'background' ? 'Comme le sol du même nom' : 'Pas de règle'), 'class="form-control form-control-sm"')
            . '</td><td>' . (in_array($kind, ['ground', 'background'], true) ? formCheckbox($field . '[trees]', $rule['trees'] ?? false, 'suit les arbres') : '') . '</td></tr>';
    }
    if ($ruleRows !== []) {
        $ruleTables .= '<details><summary>' . e(BiomeAutoRulesService::KINDS[$kind]) . ' (' . count($ruleRows) . ')</summary>' . renderTable(['Nom', 'Type de biome', ''], $ruleRows) . '</details>';
    }
}
$patchFields = '';
if (!$onOnePlan) {
    foreach ($types as $type) {
        $field = 'auto[' . $type['id'] . ']';
        $patchFields .= '<tr><td>' . e($type['label']) . '</td>'
            . '<td>' . formInput($field . '[smallest]', (string) ($type['smallest_patch'] ?? ''), 'type="number" min="1" placeholder="celle de l\'éditeur"') . '</td>'
            . '<td>' . formSelect($field . '[rim_type]', ['' => 'aucune'] + array_diff_key(array_column($types, 'label', 'id'), [$type['id'] => true]), (string) ($type['rim_type_id'] ?? '')) . '</td>'
            . '<td>' . formInput($field . '[rim_cells]', (string) ($type['rim_cells'] ?: ''), 'type="number" min="0" max="' . BiomeAdminService::MAX_RIM_CELLS . '"') . '</td></tr>';
    }
    $patchFields = '<details><summary>Taille et bordure de chaque type</summary>'
        . '<p class="text-muted small">Bordure : les bords du biome prennent un autre type, sur sa propre zone (de la montagne avant la haute montagne). Elle ne se pose ni le long de l\'eau ou de la lave, ni autour de ce que le biome entoure.</p>'
        . renderTable(['Type', 'Plus petite zone (cases)', 'Bordure', 'Largeur (cases)'], [$patchFields]) . '</details>';
}
$content .= '<div id="biome-auto">' . formCard('Biome auto' . ($onOnePlan ? ' : exceptions de ' . $plan : ''),
    '<p class="text-muted small">L\'outil "Biome auto" du Tiled de l\'admin propose les biomes d\'un plan d\'après ce tableau. "Suit les arbres" : sous assez d\'arbres, la case prend le type des arbres.'
    . ($onOnePlan ? ' Ces règles ne valent que pour ce plan ; choisissez "Plan : tous" pour les règles communes.' : ' Pour une exception, choisissez d\'abord un plan dans la liste ci-dessus.') . '</p>'
    . biome_form($token, 'save_auto_rules', $ruleTables . $patchFields . '<input type="hidden" name="whole" value="1"><button class="btn btn-primary mt-2" type="submit">Enregistrer</button>', ['plan_filter' => $plan])
) . '</div>';

echo admin_layout('Biomes', $content, [
    'intro' => 'Un biome est une zone d\'un plan avec ses propres règles, valable à tous les niveaux z ou à certains seulement.'
        . ' À chaque enregistrement, la page recalcule les cases sous l\'ancien et le nouveau contour du biome.',
    'actions' => bundleButtons('biome'),
]);
