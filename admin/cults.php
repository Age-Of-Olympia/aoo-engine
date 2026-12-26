<?php
/** Registered cults, followers and consecrated altars. */
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\AdminAuthorizationService;
use App\Service\CultService;
use App\Service\DivineChantService;
use App\Service\CultAdminService;
use App\Service\CsrfProtectionService;
use App\Service\RaceService;

const CULTS_PER_PAGE = 50;

/** @param list<array{id:int,name:string,race:string}> $candidates */
function cult_render_form(array $candidates, string $csrfToken): string
{
    $options = '<option value="">— Choisir un PNJ —</option>';
    foreach ($candidates as $candidate) {
        $options .= '<option value="' . (int) $candidate['id'] . '" data-race="' . e($candidate['race']) . '">'
            . e($candidate['name']) . ' (#' . (int) $candidate['id'] . ' · ' . e($candidate['race']) . ')</option>';
    }
    $form = '<form method="post" action="/admin/cults-save.php" class="row g-2" id="cult-add-form">'
        . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
        . '<input type="hidden" name="action" value="add">'
        . '<div class="col-md-6"><label class="form-label" for="cult-npc">PNJ</label>'
        . '<select name="pnj_id" id="cult-npc" class="form-control" required>' . $options . '</select></div>'
        . '<div class="col-md-4 d-flex align-items-end"><label class="form-check-label">'
        . '<input type="checkbox" class="form-check-input" id="cult-all-races"> Inclure les autres races</label></div>'
        . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary" type="submit">Ajouter le culte</button></div>'
        . '</form>';

    $script = '<script>(function(){const check=document.getElementById("cult-all-races");const select=document.getElementById("cult-npc");'
        . 'function filter(){let selected=select.value;Array.from(select.options).forEach(function(option){if(!option.value)return;'
        . 'const visible=check.checked||option.dataset.race==="dieu";option.hidden=!visible;option.disabled=!visible;});'
        . 'if(select.selectedOptions.length&&select.selectedOptions[0].disabled)select.value="";else if(selected)select.value=selected;}'
        . 'check.addEventListener("change",filter);filter();})();</script>';

    return '<div class="card mb-4"><div class="card-header">Ajouter un culte</div><div class="card-body">' . $form . '</div></div>' . $script;
}

/**
 * @param array{x:int,y:int,z:int,plan:string} $row
 * @param array<string, string> $planLabels
 */
function cult_position(array $row, array $planLabels): string
{
    return '(' . (int) $row['x'] . ', ' . (int) $row['y'] . ', ' . (int) $row['z'] . ') · '
        . e($planLabels[$row['plan']] ?? $row['plan']);
}

/**
 * @param array{plan:string,q:string} $filters
 * @param list<string> $plans
 */
function cult_render_filters(array $filters, array $plans, int $total): string
{
    $planLabels = array_intersect_key(plan_choices(), array_flip($plans));
    return '<form method="get" action="/admin/cults.php" class="d-flex flex-wrap gap-2 align-items-center mb-2">'
        . formSelect('plan', $planLabels, $filters['plan'] !== '' ? $filters['plan'] : null, 'Plan : tous', 'class="form-control form-control-sm w-auto" data-autosubmit')
        . '<input type="search" name="q" class="form-control form-control-sm" style="width:14em" placeholder="Nom ou matricule" value="' . e($filters['q']) . '">'
        . '<button class="btn btn-sm btn-outline-secondary" type="submit">Filtrer</button>'
        . '<small class="text-muted">' . $total . ' culte(s)</small></form>';
}

/** @param list<array{id:int,name:string,player_type:string,x:int,y:int,z:int,plan:string}> $gods
 *  @param array<string, string> $planLabels
 */
function cult_render_list(array $gods, string $csrfToken, array $planLabels): string
{
    if ($gods === []) {
        return '<p class="text-muted">Aucun culte pour ces filtres.</p>';
    }

    $temples = array_column(CultService::temples(), null, 'id');
    $cults = CultService::db()->fetchAllAssociativeIndexed('SELECT god_id, temenos_id, color FROM cults');
    $canConfigure = AdminAuthorizationService::isSuperAdmin();
    $rows = '';
    foreach ($gods as $god) {
        $id = (int) $god['id'];
        $actions = '<a class="btn btn-sm btn-outline-primary" href="/admin/pnjs.php?action=edit&amp;id=' . $id . '">Gérer</a> '
            . '<a class="btn btn-sm btn-outline-secondary" href="/admin/cults.php?action=view&amp;id=' . $id . '">Consulter</a> '
            . ($canConfigure ? '<a class="btn btn-sm btn-outline-primary" href="/admin/cults.php?action=configure&amp;id=' . $id . '">Paramétrer</a> ' : '')
            . '<form method="post" action="/admin/cults-save.php" class="d-inline" data-confirm="'
            . e('Retirer ' . $god['name'] . ' #' . $id . ' ? Son chant et ses réglages seront supprimés. Les fidèles conserveront leurs PF et les autels seront désaffiliés.') . '">'
            . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
            . '<input type="hidden" name="action" value="remove"><input type="hidden" name="id" value="' . $id . '">'
            . '<button class="btn btn-sm btn-outline-danger" type="submit">Retirer</button></form>';
        $cult = $cults[$id];
        $temple = $temples[$cult['temenos_id']] ?? null;
        $position = $temple ? e($temple['name']) . ' #' . (int) $temple['id'] . ' · ' . cult_position($temple, $planLabels) : 'Non attribué';
        $hex = e($cult['color']);
        $color = '<span aria-hidden="true" style="display:inline-block;width:1em;height:1em;border:1px solid #999;background:'
            . $hex . '"></span> ' . $hex;
        $rows .= '<tr><td>' . e((string) $god['name']) . '</td><td>' . $id . '</td><td>' . cult_position($god, $planLabels)
            . '</td><td>'.$position.'</td><td>'.$color.'</td><td class="text-nowrap">' . $actions . '</td></tr>';
    }

    return '<div class="table-responsive"><table class="table table-sm table-striped align-middle">'
        . '<thead><tr><th>Dieu</th><th>Matricule</th><th>Position</th><th>Temenos</th><th>Couleur</th><th>Actions</th></tr></thead><tbody>'
        . $rows . '</tbody></table></div>';
}

function cult_render_settings(int $id, string $csrfToken): string
{
    $cult = CultService::getCult($id);
    if (!$cult) {
        throw new RuntimeException('Culte introuvable.');
    }
    $chant = DivineChantService::settings($id);
    $choices = DivineChantService::choices();
    $temples = array_filter(CultService::temples(), static fn(array $t): bool =>
        $t['god_id'] === null || (int) $t['god_id'] === $id
    );
    ob_start();
    ?>
    <form method="post" action="/admin/cults-save.php" class="card card-body" id="cult-settings">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="configure">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label" for="cult-color">Couleur du culte</label>
                <div class="d-flex align-items-center gap-2">
                    <input type="color" class="form-control" style="width:7rem" id="cult-color" name="color" value="<?= e($cult['color']) ?>">
                    <output for="cult-color" id="cult-hex"><?= e($cult['color']) ?></output>
                </div>
                <p class="form-text">Cette couleur s’applique aux prochains messages du Dieu dans le Chœur.</p>
            </div>
            <div class="col-md-8">
                <label class="form-label" for="temenos-search">Rechercher un Temenos</label>
                <input type="search" class="form-control mb-2" id="temenos-search" placeholder="Nom, matricule ou plan">
                <label class="form-label" for="cult-temenos">Temenos du culte</label>
                <select class="form-select" id="cult-temenos" name="temenos">
                    <option value="">Non attribué</option>
                    <?php foreach ($temples as $t): ?>
                        <option value="<?= (int) $t['id'] ?>" <?= $t['god_id'] !== null ? 'selected' : '' ?>>
                            <?= e("{$t['name']} #{$t['id']} · {$t['plan']} ({$t['x']}, {$t['y']}, {$t['z']})") ?>
                        </option>
                    <?php endforeach ?>
                </select>
                <p class="form-text"><?= $temples ? 'Choisissez « Non attribué » pour détacher le Temenos sans supprimer le bâtiment.' : 'Aucun Temenos disponible. Placez un Temenos sur la carte pour pouvoir le rattacher.' ?></p>
            </div>
        </div>
        <fieldset class="border-top pt-3 mt-2">
            <legend class="fs-5 fw-semibold">Chant divin</legend>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="chant-nature">Nature du chant</label>
                    <select class="form-select" id="chant-nature" name="chant[nature]">
                        <option value="beneficial" <?= $cult['chant_nature'] === 'beneficial' ? 'selected' : '' ?>>Bénéfique</option>
                        <option value="harmful" <?= $cult['chant_nature'] === 'harmful' ? 'selected' : '' ?>>Maléfique</option>
                    </select>
                    <p class="form-text">Un chant bénéfique gagne 1 en intensité si l’affinité est positive et perd 1 si elle est négative. Un chant maléfique inverse ces ajustements.</p>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="chant-duration">Durée en tours</label>
                    <input type="number" class="form-control" id="chant-duration" name="chant[duration]"
                           required min="0" max="2147483647" value="<?= (int)$cult['chant_duration'] ?>">
                    <p class="form-text">À 0, le chant dure jusqu’au prochain tour du personnage affecté. Chaque point ajoute un tour.</p>
                </div>
                <div class="col-12">
                    <label class="form-label" for="chant-description">Description</label>
                    <textarea class="form-control" id="chant-description" name="chant[description]" rows="2"
                              placeholder="Texte affiché au survol du chant"><?= e($chant['description']) ?></textarea>
                </div>
            </div>
            <h3 class="fs-6 fw-semibold mt-4">Effets du chant</h3>
            <p class="form-text">Après multiplication par l’intensité, on arrondit la valeur absolue à l’entier inférieur avant d’appliquer le signe. À l’intensité 3, +0,5 Mvt par point donne +1 Mvt et −0,5 Mvt par point donne −1 Mvt.</p>
            <div id="chant-modifiers">
                <?php foreach (['' => 1] + $chant['modifiers'] as $key => $value): ?>
                    <?php if ($key === ''): ?><template id="chant-template"><?php endif ?>
                    <div class="row g-2 align-items-end mb-2 chant-row">
                        <label class="col-sm-6">Modificateur
                            <select class="form-select" name="chant[modifiers][<?= e($key) ?>][key]" required>
                                <?php foreach ($choices as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $key === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach ?>
                            </select>
                        </label>
                        <label class="col-sm-4">Valeur par point d’intensité
                            <input class="form-control" type="text" inputmode="decimal" required pattern="[+\-]?([0-9]+([.,][0-9]{1,6})?|[.,][0-9]{1,6})"
                                   title="Nombre non nul entre −128 et 127, avec au maximum six décimales"
                                   name="chant[modifiers][<?= e($key) ?>][value]" value="<?= e(str_replace('.', ',', rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.'))) ?>">
                        </label>
                        <div class="col-sm-2">
                            <button type="button" class="btn btn-outline-danger">Retirer</button>
                        </div>
                    </div>
                    <?php if ($key === ''): ?></template><?php endif ?>
                <?php endforeach ?>
            </div>
            <p id="chant-empty" class="text-muted" <?= $chant['modifiers'] ? 'hidden' : '' ?>>Ce chant n’a aucun effet.</p>
            <button type="button" id="chant-add" class="btn btn-outline-primary">Ajouter un effet</button>
        </fieldset>
        <div class="d-flex flex-wrap gap-2 mt-3">
            <button type="submit" class="btn btn-primary">Enregistrer</button>
            <a href="/admin/cults.php" class="btn btn-outline-secondary">Annuler</a>
        </div>
    </form>
    <script>
    (() => {
        const rows = document.getElementById('chant-modifiers');
        const template = document.getElementById('chant-template');
        const add = document.getElementById('chant-add');
        let index = 0;
        function refreshChoices() {
            const selects = [...rows.querySelectorAll('select')];
            const used = new Set(selects.map(select => select.value));
            for (const select of selects) {
                for (const option of select.options) {
                    option.disabled = !option.selected && used.has(option.value);
                }
            }
            document.getElementById('chant-empty').hidden = selects.length !== 0;
            add.disabled = used.size >= template.content.querySelector('select').length;
        }
        rows.addEventListener('change', refreshChoices);
        rows.addEventListener('input', event => {
            if (event.target.matches('input')) {
                const value = Number(event.target.value.replace(',', '.'));
                event.target.setCustomValidity(value === 0 ? 'Retirez la ligne pour supprimer cet effet.'
                    : value < -128 || value > 127 ? 'Utilisez une valeur entre −128 et 127.' : '');
            }
        });
        rows.addEventListener('click', event => {
            if (!event.target.closest('button')) return;
            event.target.closest('.chant-row').remove();
            refreshChoices();
        });
        add.addEventListener('click', () => {
            const row = template.content.firstElementChild.cloneNode(true);
            const select = row.querySelector('select');
            const used = new Set([...rows.querySelectorAll('select')].map(field => field.value));
            select.value = [...select.options].find(option => !used.has(option.value)).value;
            for (const field of row.querySelectorAll('[name]')) {
                field.name = field.name.replace('[]', '[' + index + ']');
            }
            index++;
            rows.append(row);
            refreshChoices();
            select.focus();
        });
        refreshChoices();

        const color = document.getElementById('cult-color');
        color.addEventListener('input', () => document.getElementById('cult-hex').value = color.value);
        const temples = document.getElementById('cult-temenos');
        document.getElementById('temenos-search').addEventListener('input', event => {
            const query = event.target.value.trim().toLowerCase();
            for (const option of temples.options) {
                option.hidden = option.value !== '' && !option.text.toLowerCase().includes(query);
            }
        });
    })();
    </script>
    <?php
    return (string) ob_get_clean();
}

function cult_affinity_form(CultAdminService $service, int $id, string $csrfToken): string
{
    ob_start();
    ?>
    <form method="post" action="/admin/cults-save.php" class="card mb-3"
          data-confirm="Appliquer cette variation d’affinité et publier le message dans les évènements du personnage ?">
        <div class="card-header">Accorder un bonus ou un malus d’affinité</div>
        <div class="card-body row g-3">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="affinity">
            <input type="hidden" name="id" value="<?= $id ?>">
            <div class="col-md-8">
                <label for="affinity-search" class="form-label">Rechercher un personnage</label>
                <input id="affinity-search" type="search" class="form-control mb-2" placeholder="Nom ou matricule">
                <select class="form-select" id="affinity-player" name="player_id" aria-label="Personnage" required>
                    <option value="">Choisir un joueur ou un PNJ</option>
                    <?php foreach ($service->affinityRecipients() as $player => $label): ?>
                        <option value="<?= (int) $player ?>"><?= e($label) ?></option>
                    <?php endforeach ?>
                </select>
                <small class="form-text">Si la divinité est inconnue, la variation sera prise en compte à sa découverte.</small>
            </div>
            <div class="col-md-4">
                <label for="affinity-amount" class="form-label">Variation d’affinité</label>
                <input class="form-control" id="affinity-amount" type="number" step="1" name="amount" required placeholder="15 ou -15">
            </div>
            <div class="col-12">
                <label for="affinity-message" class="form-label">Message public</label>
                <textarea class="form-control" name="message" id="affinity-message" rows="3" maxlength="1000" required
                          placeholder="Athéna est fière de votre réussite."></textarea>
                <small class="form-text">Le personnage et les témoins proches verront ce message. La variation d’affinité apparaîtra dans les détails de l’évènement.</small>
            </div>
            <div class="col-12"><button class="btn btn-primary" type="submit">Appliquer et publier</button></div>
        </div>
    </form>
    <script>
    document.getElementById('affinity-search').addEventListener('input', event => {
        const query = event.target.value.trim().toLowerCase();
        const select = document.getElementById('affinity-player');
        for (const option of select.options) {
            option.hidden = option.value !== '' && !option.text.toLowerCase().includes(query);
            if (option.hidden && option.selected) select.value = '';
        }
    });
    </script>
    <?php
    return (string) ob_get_clean();
}

/** @param array{id:int,name:string,player_type:string,x:int,y:int,z:int,plan:string} $god
 *  @param array<string, string> $planLabels
 */
function cult_render_details(CultAdminService $service, array $god, array $planLabels): string
{
    $raceService = new RaceService();
    $followers = '';
    $followerRows = $service->followers((int) $god['id']);
    foreach ($followerRows as $follower) {
        $race = $raceService->getRaceByName($follower['race'])?->getLabel() ?? $follower['race'];
        $position = $follower['x'] === null ? '<span class="text-muted">—</span>' : cult_position($follower, $planLabels);
        $followers .= '<tr><td>' . e($follower['name']) . ' <small class="text-muted">#' . $follower['id'] . '</small></td>'
            . '<td>' . e($race) . '</td><td>' . $position . '</td><td>' . $follower['affinity'] . '</td></tr>';
    }
    $altars = '';
    $altarRows = $service->altars((int) $god['id']);
    foreach ($altarRows as $altar) {
        $position = cult_position($altar, $planLabels);
        if ($altar['contested']) {
            $position .= ' <strong class="text-danger ml-3">(Contesté)</strong>';
        }
        if (!$altar['counted']) {
            $position .= ' <strong class="ml-3">(Autre saison — non compté)</strong>';
        }
        $altars .= '<tr' . ($altar['counted'] ? '' : ' class="text-muted" style="opacity:.55"') . '><td>' . e($altar['name']) . ' <small class="text-muted">#' . $altar['id'] . '</small></td>'
            . '<td>' . $position . '</td><td>' . $altar['pv'] . '</td></tr>';
    }

    $countedAltars = count(array_filter($altarRows, static fn (array $altar): bool => $altar['counted']));
    $followersTable = $followers !== ''
        ? '<div class="table-responsive"><table class="table table-sm table-striped"><thead><tr><th>Fidèle</th><th>Race</th><th>Position</th><th>Affinité</th></tr></thead><tbody>' . $followers . '</tbody></table></div>'
        : '<p class="text-muted mb-0">Aucun fidèle.</p>';
    $altarsTable = $altars !== ''
        ? '<div class="table-responsive"><table class="table table-sm table-striped"><thead><tr><th>Autel</th><th>Position</th><th>PV</th></tr></thead><tbody>' . $altars . '</tbody></table></div>'
        : '<p class="text-muted mb-0">Aucun autel affilié.</p>';

    return '<div class="card mb-3"><div class="card-header">Fidèles (' . count($followerRows) . ')</div><div class="card-body">' . $followersTable . '</div></div>'
        . '<div class="card"><div class="card-header">Autels affiliés (' . $countedAltars . ' comptés / ' . count($altarRows) . ' au total)</div><div class="card-body">' . $altarsTable . '</div></div>';
}

$service = new CultAdminService();
$csrfToken = (new CsrfProtectionService())->generateToken();
$plans = $service->plans();
$planLabels = array_intersect_key(plan_choices(), array_flip($plans));
$action = (string) ($_GET['action'] ?? '');
$id = (int) ($_GET['id'] ?? 0);

if ($action === 'edit') {
    redirectTo('/admin/pnjs.php?action=edit&id=' . $id);
}

if ($action === 'view' || $action === 'configure') {
    $configure = $action === 'configure';
    if ($configure) {
        AdminAuthorizationService::DoSuperAdminCheck();
    }
    $god = $service->getGod($id);
    if ($god === null) {
        setFlash('warning', "Aucun culte pour le dieu #{$id}.");
        redirectTo('/admin/cults.php');
    }
    $content = $configure ? cult_render_settings($id, $csrfToken) : cult_affinity_form($service, $id, $csrfToken)
        . cult_render_details($service, $god, $planLabels);
    echo admin_layout(
        ($configure ? 'Paramétrer · ' : 'Consulter · ') . e($god['name']) . ' <span class="text-muted">#' . $id . '</span>',
        $content,
        ['back' => ['/admin/cults.php', 'Cultes']]
    );
    exit();
}

$filters = [
    'plan' => (string) ($_GET['plan'] ?? ''),
    'q' => trim((string) ($_GET['q'] ?? '')),
];
$page = max(1, (int) ($_GET['page'] ?? 1));
$total = $service->countGods($filters);
$pages = max(1, (int) ceil($total / CULTS_PER_PAGE));
$page = min($page, $pages);
$content = cult_render_form($service->cultCandidates(true), $csrfToken)
    . cult_render_filters($filters, $plans, $total)
    . cult_render_list($service->listGods($filters, CULTS_PER_PAGE, ($page - 1) * CULTS_PER_PAGE), $csrfToken, $planLabels);
if ($pages > 1) {
    $query = array_filter($filters, static fn (string $value): bool => $value !== '');
    $content .= '<div class="d-flex align-items-center gap-2 mt-2">'
        . ($page > 1 ? '<a class="btn btn-sm btn-outline-secondary" href="?'
            . e(http_build_query($query + ['page' => $page - 1])) . '">← Précédent</a>' : '')
        . '<span class="text-muted">page ' . $page . ' / ' . $pages . '</span>'
        . ($page < $pages ? '<a class="btn btn-sm btn-outline-secondary" href="?'
            . e(http_build_query($query + ['page' => $page + 1])) . '">Suivant →</a>' : '')
        . '</div>';
}

echo admin_layout('Cultes', $content, [
    'intro' => 'Gestion des dieux qui peuvent être vénérés, de leurs fidèles et de leurs autels.',
]);
