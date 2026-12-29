<?php
/**
 * Race management (admin dashboard → Races).
 *
 * Two views, routed on ?action:
 *   - list (default): every race with flags, colors and list sizes.
 *   - edit / new    : one form for everything a race defines — identity
 *                     (label, description), flags (playable / hidden), colors,
 *                     faction / plan, the 16 CARACS stats, and the
 *                     two name lists (starter actions, spells).
 *
 * Races were migrated from datas/*\/races/*.json to the DB
 * (Version20260710120000_RacesFromJson); this page is the editing surface
 * that replaces hand-editing those files. Delete is guarded: refused while
 * any character still has players.race = name (retire a race in use by
 * unchecking "jouable" + checking "cachée" instead).
 *
 * All mutations POST to races-save.php (CSRF-validated, PRG). This page only
 * renders. Access enforced by layout.php via AdminMenuAccessService.
 */

require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Interface\HarvestableInterface;
use App\Entity\PlantType;
use App\Entity\Race;
use App\Entity\StructureType;
use App\View\Admin\TypeEditorFace;
use App\Enum\ImageType;
use App\Service\ActionService;
use App\Service\BuildingService;
use App\Service\CsrfProtectionService;
use App\Service\FactionService;
use App\Service\RaceImageService;
use App\Service\RaceService;
use App\Service\TypeRenameService;

/**
 * Vignette d'une race ou d'un type : la PREMIÈRE image du stock (admin →
 * Avatars & portraits / Bâtiments → Images) — pour un type, le sprite
 * effectivement posé sur le plateau (stock, sinon le mur du même nom) :
 * le même visuel que partout ailleurs. Chemin relatif, ou '' sans image.
 */
function race_image_path(string $name, TypeEditorFace $face): string
{
    /* Scenery sprites live in img/foregrounds, not img/walls: the type has no
     * image of its own, so a placed instance lends its avatar. */
    if ($face->isScenery()) {
        $avatar = (new RaceService())->sceneryAvatar($name);

        return $avatar ?? '';
    }

    if ($face->isRoute()) {
        $path = 'img/' . \App\Entity\RouteType::IMAGE_DIR . '/' . $name . '.png';

        return is_file(dirname(__DIR__) . '/' . $path) ? $path : '';
    }

    if ($face->isStructure()) {
        return BuildingService::resolveAvatar($name);
    }

    try {
        return (new RaceImageService())->firstImagePath(ImageType::AVATAR, $name) ?? '';
    } catch (\RuntimeException) {
        return ''; // nom hors canon : pas de dossier de stock possible
    }
}

/** La vignette, cliquable vers le stock d'images de la race / du type. */
function race_image_cell(string $name, TypeEditorFace $face): string
{
    $path = race_image_path($name, $face);
    $href = $face->imagesPage() . '?type=avatar&amp;race=' . e(urlencode($name));

    $inner = $path !== ''
        ? '<img src="/' . e($path) . '" height="36" loading="lazy" alt=""'
            . ' style="object-fit:contain;border:1px solid #ddd;background:#fff;">'
        : '<span class="text-muted">—</span>';

    return '<a href="' . $href . '" title="Gérer les images">' . $inner . '</a>';
}

function race_flag_badge(bool $on, string $labelOn, string $labelOff): string
{
    return $on
        ? '<span class="badge badge-success">' . e($labelOn) . '</span>'
        : '<span class="badge badge-secondary">' . e($labelOff) . '</span>';
}

/**
 * Cellule « Personnages » : joueurs réels (avec le sous-compte inactifs,
 * seuil INACTIVE_TIME) et PNJ, distingués — un total brut mélangerait des
 * populations que l'admin gère différemment.
 *
 * @param array{players: int, inactive: int, npcs: int} $counts
 */
function race_character_counts(array $counts): string
{
    if ($counts['players'] === 0 && $counts['npcs'] === 0) {
        return '<span class="text-muted">—</span>';
    }

    $parts = [];
    if ($counts['players'] > 0) {
        $parts[] = '<strong>' . $counts['players'] . ' joueur' . ($counts['players'] > 1 ? 's' : '') . '</strong>'
            . ($counts['inactive'] > 0
                ? ' <span class="text-muted">(dont ' . $counts['inactive'] . ' inactif'
                    . ($counts['inactive'] > 1 ? 's' : '') . ')</span>'
                : '');
    }
    if ($counts['npcs'] > 0) {
        $parts[] = $counts['npcs'] . ' PNJ';
    }

    return implode(' · ', $parts);
}

/**
 * Éléments de carte utilisables comme saignement : image dans
 * img/elements + entrée au catalogue des effets (exigence d'Element::put).
 *
 * @return array<string, string>
 */
function bleed_options(): array
{
    $out = [];
    foreach ((new \App\Service\MapElementService())->namesWithEffect() as $name) {
        $out[$name] = $name;
    }
    ksort($out);
    return $out;
}

/**
 * Objets du catalogue, pour choisir ce qu'un type récoltable rend.
 *
 * Une liste plutôt qu'une saisie libre : un nom mal tapé ne casse rien, il
 * fait simplement qu'on récolte les mains vides — le pire des défauts, celui
 * qui se voit trois semaines plus tard sur une carte entière.
 *
 * @return array<string, string>
 */
function item_options(): array
{
    $out = [];
    $res = (new \Classes\Db())->exe('SELECT name FROM items ORDER BY name');
    while ($row = $res->fetch_object()) {
        $out[(string) $row->name] = (string) $row->name;
    }

    return $out;
}

/** Sortes d'entités — valeurs de la source unique EntityCategory. */
/**
 * The status a type gives on stepping onto one of its exemplars.
 *
 * @return array{effect: string, duration: int, value: int}
 */
function race_step_effect(string $race): array
{
    $row = \App\Factory\EntityManagerFactory::getEntityManager()->getConnection()->fetchAssociative(
        'SELECT step_effect, step_effect_duration, step_effect_value FROM races WHERE name = ?',
        [$race]
    );

    return ['effect' => (string) ($row['step_effect'] ?? ''), 'duration' => (int) ($row['step_effect_duration'] ?? 1), 'value' => (int) ($row['step_effect_value'] ?? 1)];
}

/**
 * The keeping counter of a building type: whether it keeps objects, how
 * (registered, kept by the player and protected at death, or deposited,
 * kept by the building), the kept pane's title, how many, the currency,
 * the price of the first (the n-th costs n times more) and the price to
 * unregister or take back.
 *
 * @param array{mode: string, label: string, slots: int, price_item: string, price_step: int, release_price: int, equipment_only: bool}|null $rules
 */
function race_keeping_fields(?array $rules): string
{
    $number = static fn (string $name, int $value, string $title): string => '<input type="number" class="form-control form-control-sm d-inline-block" style="width:70px"'
        . ' name="' . $name . '" min="0" max="9999" value="' . $value . '" title="' . e($title) . '">';

    return '<div class="mt-2"><input type="hidden" name="keeping_shown" value="1">'
        . '<label class="mr-3"><input type="checkbox" name="keeping" ' . checked($rules !== null)
        . ' title="Coché : le bâtiment est une consigne. Son dialogue doit mener à l\'onglet « Consigne » (merchant.php?targetId=TARGET_ID&amp;keep)."> Consigne</label>'
        . '<label class="mr-3">Mode <select name="keeping_mode" class="form-control form-control-sm d-inline-block" style="width:auto"'
        . ' title="Enregistrer : le joueur garde l\'objet, qui ne tombe pas et ne s\'use pas à sa mort. Déposer : l\'objet quitte le sac, le bâtiment le garde.">'
        . '<option value="register"' . (($rules['mode'] ?? 'register') === 'register' ? ' selected' : '') . '>Enregistrer</option>'
        . '<option value="deposit"' . (($rules['mode'] ?? '') === 'deposit' ? ' selected' : '') . '>Déposer</option></select></label>'
        . '<label class="mr-3">Volet <input type="text" class="form-control form-control-sm d-inline-block" style="width:170px" name="keeping_label" maxlength="100"'
        . ' value="' . e($rules['label'] ?? 'Objets confiés') . '" title="Titre du volet des objets confiés"></label>'
        . '<label class="mr-3">Objets ' . $number('keeping_slots', $rules['slots'] ?? 1, 'Nombre d\'objets confiés au plus, par joueur') . '</label>'
        . '<label class="mr-3">Monnaie <input type="text" class="form-control form-control-sm d-inline-block" style="width:120px" name="keeping_price_item"'
        . ' value="' . e($rules['price_item'] ?? '') . '" title="Nom de l\'objet qui sert de monnaie (items.name)"></label>'
        . '<label class="mr-3">Premier objet ' . $number('keeping_price_step', $rules['price_step'] ?? 0, 'Prix du premier objet enregistré ou déposé ; le deuxième coûte deux fois plus, etc. 0 : gratuit') . '</label>'
        . '<label class="mr-3">Retrait ' . $number('keeping_release_price', $rules['release_price'] ?? 0, 'Prix pour désenregistrer ou reprendre un objet. 0 : gratuit') . '</label>'
        . '<label class="mr-3"><input type="checkbox" name="keeping_equipment_only" ' . checked((bool) ($rules['equipment_only'] ?? false))
        . ' title="Coché : la consigne ne prend que l\'équipement (ce que le jeu propose d\'équiper)."> Équipement seulement</label>'
        . '</div>';
}

function kind_select(bool $isStructure): string
{
    $labels = \App\Enum\EntityCategory::options();
    $labels[\App\Enum\EntityCategory::Structure->value] .= ' (bâtiment, objet unique)';

    return formSelect(
        'kind',
        $labels,
        $isStructure ? \App\Enum\EntityCategory::Structure->value : \App\Enum\EntityCategory::Character->value,
        null,
        'class="form-control form-control-sm d-inline-block" style="width:auto"'
    );
}

/**
 * Total posé, puis le détail par plan.
 *
 * @param array<string, int> $byPlan
 */
function race_placed_cell(array $byPlan): string
{
    if ($byPlan === []) {
        return '<span class="text-muted">—</span>';
    }

    $detail = [];
    foreach ($byPlan as $plan => $n) {
        $detail[] = e($plan) . '&nbsp;' . $n;
    }

    return '<strong>' . array_sum($byPlan) . '</strong>'
        . '<br><small class="text-muted">' . implode(' · ', $detail) . '</small>';
}

/**
 * Même table races, deux VISAGES d'admin (décision du 2026-07-19) : les
 * RACES (personnages) et les TYPES DE BÂTIMENTS (sorte structure) — deux
 * sections séparées pour ne plus mélanger peuples et murs.
 *
 * @param Race[] $races déjà filtrées par sorte
 */
function race_render_list(array $races, TypeEditorFace $face): string
{
    $selfPage = $face->page;
    $factionNames = (new FactionService())->getFactionNames();

    if ($face->isStructure()) {
        // « Posés » : entités de ce type actuellement dans le monde, par plan.
        $placedByType = [];
        $res = (new \Classes\Db())->exe(
            "SELECT p.race, c.plan, COUNT(*) AS n FROM players p JOIN coords c ON c.id = p.coords_id
             WHERE p.player_type = ? GROUP BY p.race, c.plan ORDER BY p.race, n DESC",
            $face->key
        );
        while ($row = $res->fetch_object()) {
            $placedByType[(string) $row->race][(string) $row->plan] = (int) $row->n;
        }
    } else {
        $charactersByRace = (new RaceService())->countCharactersByRaceName();
    }

    // Plan overrides of the yield, grouped by type.
    $overridesByType = [];
    if ($face->isResource()) {
        foreach ((new \App\Service\Map\HarvestCatalogService())->configured() as $row) {
            $overridesByType[$row['type']][] = $row;
        }
    }

    $rows = '';
    foreach ($races as $race) {
        $rows .= '<tr>'
            . '<td style="width:48px;">' . race_image_cell($race->getName(), $face) . '</td>'
            . '<td><code>' . e($race->getName()) . '</code>'
            . ($race->isTiledHidden() ? ' <span class="badge badge-secondary" title="Absent des palettes de tiled et de Tiled">masqué</span>' : '') . '</td>'
            . '<td>' . e($race->getLabel()) . '</td>';

        if ($face->isStructure()) {
            $rows .= '<td>' . ($face->key !== TypeEditorFace::BUILDING ? '' : match ($race->getStructureNature()) {
                    Race::NATURE_OBSTACLE => '<span class="badge badge-secondary">Obstacle</span>',
                    Race::NATURE_DOOR => '<span class="badge badge-warning">Porte</span>',
                    default => '<span class="badge badge-info">Édifice</span>',
                }) . ' '
                . ($face->key === TypeEditorFace::BUILDING || $face->isScenery() || !$race->blocksPassage() ? '' : '<span class="badge badge-secondary" title="On ne peut pas marcher sur sa case">bloquant</span> ')
                . ($face->isScenery() || $race->blocksPassage() ? '' : '<span class="badge badge-light" title="On marche sur sa case">passable</span> ')
                . ($face->isScenery() || $race->blocksProjectiles() ? '' : '<span class="badge badge-light" title="Les tirs passent au-dessus">tirs libres</span>')
                . '</td>';
        } else {
            $rows .= '<td>' . race_flag_badge($race->getPlayable(), 'Jouable', 'Non') . ' '
                . race_flag_badge(!$race->getHidden(), 'Visible', 'Cachée') . '</td>';
        }

        $rows .= '<td><span style="display:inline-block;width:1.2em;height:1.2em;vertical-align:middle;'
            . 'border:1px solid #999;background:' . e($race->getBgColor()) . '"></span> '
            . e($race->getBgColor()) . '</td>';

        if ($face->isResource()) {
            $rows .= '<td>' . ($race instanceof HarvestableInterface
                ? race_yield_cell($race, $overridesByType[$race->getName()] ?? [])
                : '') . '</td>';
        }

        if ($face->isStructure()) {
            $rows .= '<td>' . (int) $race->getCarac('pv') . ' PV</td>'
                . '<td>' . (int) $race->getCarac('e') . '</td>'
                . '<td>' . (int) $race->getCarac('res') . '</td>'
                . '<td>' . race_placed_cell($placedByType[$race->getName()] ?? []) . '</td>';
        } else {
            $characters = $charactersByRace[$race->getName()] ?? ['players' => 0, 'inactive' => 0, 'npcs' => 0];
            $rows .= '<td>' . ($race->getFaction() !== ''
                    ? techLabel($factionNames[$race->getFaction()] ?? $race->getFaction(), $race->getFaction())
                    : '') . '</td>'
                . '<td>' . (int) $race->getCarac('pv') . ' PV / ' . (int) $race->getCarac('mvt') . ' Mvt / '
                . (int) $race->getCarac('a') . ' A</td>'
                . '<td>' . count($race->getStarterActionNames()) . ' actions, '
                . count($race->getSpellNames()) . ' sorts</td>'
                . '<td>' . race_character_counts($characters) . '</td>';
        }

        $rows .= '<td><a class="btn btn-sm btn-outline-primary" href="' . $selfPage . '?action=edit&amp;name='
            . e(urlencode($race->getName())) . '">Éditer</a> '
            . '<a class="btn btn-sm btn-outline-secondary" title="Exporter (bundle JSON)"'
            . ' href="/admin/action-export.php?type=race&amp;id=' . (int) $race->getId() . '">JSON</a></td>'
            . '</tr>';
    }

    $headers = $face->isStructure()
        ? '<th></th><th>Code</th><th>Nom</th><th>Nature</th><th>Couleur</th>'
            . ($face->isResource() ? '<th title="Objet obtenu en fouillant.'
                . ' Épuis. : chances sur 100 qu\'une ressource voisine s\'épuise à chaque fouille.'
                . ' Repousse : chances sur 1000 qu\'une ressource épuisée repousse à chaque passage du cron horaire.'
                . ' En gris : valeurs fixées par plan (Rendements).">Fouille</th>' : '')
            . '<th>PV</th><th>E</th><th>Res</th>'
            . '<th title="Entités de ce type posées dans le monde">Posés</th><th></th>'
        : '<th></th><th>Code</th><th>Nom</th><th>Statut</th><th>Couleur</th><th>Faction</th>'
            . '<th>Stats clés</th><th>Listes</th><th title="Personnages (joueurs et PNJ) utilisant cette race">Personnages</th><th></th>';

    return '<table class="table table-striped table-sm" data-admin-list data-page-size="30"><thead><tr>'
        . $headers
        . '</tr></thead><tbody>' . $rows . '</tbody></table>';
}

/** Buttons on the right of the list's title. */
function race_list_actions(TypeEditorFace $face): string
{
    return '<a class="btn btn-outline-secondary" href="/admin/action-export.php?type=race"'
        . ' title="Télécharger toutes les races et types en bundle JSON (famille commune race)">'
        . '<i class="fas fa-download"></i> Exporter (JSON)</a>'
        . '<a class="btn btn-outline-secondary" href="/admin/action-import.php"'
        . ' title="Importer un bundle JSON (avec prévisualisation avant application)">'
        . '<i class="fas fa-upload"></i> Importer</a>'
        . '<a class="btn btn-primary" href="' . $face->page . '?action=new">' . $face->newLabel . '</a>';
}

/** Title of the edit/new form. */
function race_form_title(?Race $race, TypeEditorFace $face): string
{
    return $race !== null
        ? $face->singular . ' : ' . e($race->getLabel()) . ' <span class="text-muted">(' . e($race->getName()) . ')</span>'
        : 'Nouveau ' . strtolower($face->singular);
}

/** Exhaust is rolled on 1d100 per harvest, regrow on 1d1000 per hourly cron run. */
function race_yield_label(string $item, ?int $exhaust, ?int $regrow): string
{
    return $item . ' · épuis. ' . (int) $exhaust . ' % · repousse ' . (int) $regrow . ' ‰/h';
}

/**
 * Type default first, then each plan override with its plan count. An
 * override's empty field falls back to the type, as in yieldsFor().
 *
 * @param list<array{item: string, exhaust: ?int, regrow: ?int}> $overrides
 */
function race_yield_cell(HarvestableInterface $race, array $overrides): string
{
    $item = $race->getHarvestItem();
    $exhaust = $race->getHarvestExhaust();
    $regrow = $race->getHarvestRegrow();

    $cell = $item !== '' ? e(race_yield_label($item, $exhaust, $regrow)) : '';

    $plansByLabel = [];
    foreach ($overrides as $row) {
        $label = race_yield_label(
            trim($row['item']) ?: $item,
            $row['exhaust'] ?? $exhaust,
            $row['regrow'] ?? $regrow
        );
        $plansByLabel[$label] = ($plansByLabel[$label] ?? 0) + 1;
    }

    foreach ($plansByLabel as $label => $plans) {
        $cell .= ($cell === '' ? '' : '<br>') . '<small class="text-muted">'
            . e($label) . ' · ' . $plans . ' plan' . ($plans > 1 ? 's' : '') . '</small>';
    }

    return $cell !== '' ? $cell : '<span class="text-muted">—</span>';
}

/**
 * <select> de la faction de départ, depuis le catalogue (admin/factions.php).
 * Une valeur hors catalogue (faction supprimée) reste proposée, marquée ⚠
 * par la sentinelle générique de renderSelectOptions.
 */
function race_faction_select(string $current): string
{
    $options = [];
    foreach ((new FactionService())->getFactionNames() as $code => $name) {
        $options[$code] = $name . ' (' . $code . ')';
    }

    return formSelect('faction', $options, $current !== '' ? $current : null, '— aucune —');
}

function race_render_form(?Race $race, string $csrfToken, TypeEditorFace $face): string
{
    $isEdit = $race !== null;
    $action = $isEdit ? 'update' : 'create';
    $dialogNames = $face->isStructure() ? array_keys((new \App\Service\DialogService())->listGameDialogs()) : [];

    $nameField = $isEdit
        ? '<input type="hidden" name="name" value="' . e($race->getName()) . '">'
            . '<input type="text" class="form-control" value="' . e($race->getName()) . '" disabled>'
            . '<small class="form-text text-muted">Non modifiable : les personnages de cette race y sont rattachés'
            . '<code class="tech-name">players.race</code>.</small>'
        : '<input type="text" class="form-control" name="name" required pattern="[a-z][a-z0-9_]*"'
            . ' placeholder="ex: centaure">'
            . '<small class="form-text text-muted">Minuscules, chiffres et _ uniquement ; non modifiable ensuite.</small>';

    $caracInputs = '';
    foreach (CARACS as $key => $short) {
        $label = CARACS_TXT[$key] ?? $short;
        /* A new harvestable starts at the admin's default, so creating a
           type does not silently make a one-blow tree; a new people gets
           the 10-line bag every race has. */
        $value = 0;
        if ($isEdit) {
            $value = $race->getCarac($key);
        } elseif ($key === 'pv' && $face->key === \App\View\Admin\TypeEditorFace::RESOURCE) {
            $value = (new \App\Service\Map\HarvestDefaultsService())->pv();
        } elseif ($key === 'sac' && !$face->isStructure()) {
            $value = 10;
        }

        /* A structure had only its PV editable, which was true of walls and
         * false as soon as a building defends itself or a decor takes a hit.
         * All of them are settable; what means nothing for a wall stays at
         * zero and bothers no one. */
        $caracInputs .= '<div class="form-group col-md-3 col-6">'
            . '<label title="' . e($label) . '">' . e($short) . '</label>'
            . '<input type="number" class="form-control" name="carac[' . e($key) . ']"'
            . ' value="' . (int) $value . '" required>'
            . '</div>';
    }

    $starterActions = $isEdit ? implode("\n", $race->getStarterActionNames()) : '';
    $spells = $isEdit ? implode("\n", $race->getSpellNames()) : '';

    // Autocomplete catalog for both list editors: every action name the game
    // knows (configured actions labelled by type + legacy granted-only names).
    $knownActions = (new ActionService())->getKnownActionNames();
    $catalog = renderDatalist('race-action-catalog', $knownActions);

    // Search + add picker wired onto a textarea by data-target.
    $picker = static fn (string $target): string =>
        '<div class="input-group input-group-sm mb-2">'
        . '<input type="text" class="form-control race-action-picker" list="race-action-catalog"'
        . ' data-target="' . e($target) . '" placeholder="Rechercher une action à ajouter…" autocomplete="off">'
        . '<div class="input-group-append">'
        . '<button type="button" class="btn btn-outline-primary race-action-add">Ajouter</button>'
        . '</div></div>';

    $pickerScript = <<<HTML
<script>
(function () {
    /* Append the picked action name to the target textarea (one per line,
       no duplicates), on button click or Enter in the picker field. */
    function add(picker) {
        var name = picker.value.trim();
        if (name === '') return;
        var area = document.querySelector('textarea[name="' + picker.dataset.target + '"]');
        var lines = area.value.split(/\\n/).map(function (l) { return l.trim(); }).filter(Boolean);
        if (lines.indexOf(name) === -1) {
            lines.push(name);
            area.value = lines.join('\\n');
        }
        picker.value = '';
        picker.focus();
    }
    document.querySelectorAll('.race-action-add').forEach(function (btn) {
        btn.addEventListener('click', function () {
            add(btn.closest('.input-group').querySelector('.race-action-picker'));
        });
    });
    document.querySelectorAll('.race-action-picker').forEach(function (picker) {
        picker.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); add(picker); }
        });
    });
})();
</script>
HTML;

    return '<form method="post" action="/admin/races-save.php?action=' . $action . '">'
        . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'

        . '<div class="card mb-3"><div class="card-header">Identité</div><div class="card-body"><div class="row">'
        . '<div class="form-group col-md-4"><label>Code</label>' . $nameField . '</div>'
        . '<div class="form-group col-md-4"><label>Nom affiché</label>'
        . '<input type="text" class="form-control" name="label" required value="'
        . e($isEdit ? $race->getLabel() : '') . '"></div>'
        . '<div class="form-group col-md-4"><label>Flags</label><div>'
        . ($face->isStructure()
            ? $face->formFields()
            : '<label class="mr-3">Sorte ' . kind_select($isEdit && $race->isStructureKind()) . '</label> ')
        . '<label class="mr-3">Saignement '
        . formSelect(
            'bleeds',
            bleed_options(),
            $isEdit && $race->getBleeds() !== '' ? $race->getBleeds() : null,
            '— rien —',
            'class="form-control form-control-sm d-inline-block" style="width:auto"'
            . ' title="Élément déposé au sol quand l\'entité est blessée ; rien pour un mur."'
        )
        . '</label> '
        // Structures only; the character face posts a hidden default. The
        // blocking flags stay editable on every face but the roads.
        // On edit the field is the Catégorie: any nature, posted as is, so
        // an existing type can move to another family. On create the face
        // pins the family, so the select only offers édifice/obstacle.
        . ($face->isStructure()
            ? ($isEdit
                ? '<label class="mr-3">Catégorie '
                    . formSelect(
                        'structure_nature',
                        \App\View\Admin\TypeEditorFace::natureChoices(),
                        $race->getStructureNature(),
                        null,
                        'class="form-control form-control-sm d-inline-block" style="width:auto"'
                        . ' data-original-nature="' . e($race->getStructureNature()) . '"'
                        /* Leaving building drops the placed exemplars' dialogue
                         * and construction site (EntityRekindService). */
                        . ' data-was-building="' . ($race->familyKey() === \App\Entity\Race::FAMILY_BUILDING ? '1' : '') . '"'
                        . ' data-building-natures="' . e((string) json_encode(array_values(array_filter(
                            array_keys(\App\View\Admin\TypeEditorFace::natureChoices()),
                            static fn (string $nature): bool => \App\Entity\Race::ofFamily('structure', $nature)->familyKey() === \App\Entity\Race::FAMILY_BUILDING
                        )))) . '"'
                        . ' onchange="var m = \'Changer de catégorie reclasse le type et ses exemplaires déjà posés,'
                        . ' et efface son rendement (récolte) éventuel ; le reste (PV, images, emprise) ne change pas.\';'
                        . ' if (this.dataset.wasBuilding &amp;&amp; JSON.parse(this.dataset.buildingNatures).indexOf(this.value) &lt; 0)'
                        . ' { m += \'\\n\\nAttention : les bâtiments déjà posés de ce type perdront leur dialogue et leur chantier en cours.\'; }'
                        . ' if (this.value !== this.dataset.originalNature'
                        . ' &amp;&amp; !confirm(m + \' Continuer ?\')) { this.value = this.dataset.originalNature; }"'
                        . ' title="Reclasse le type : palette carte, formulaire affiché, et efface le'
                        . ' rendement (récolte) si le type quitte Ressource/Plante."'
                    )
                    . '</label> '
                : '<label class="mr-3">Nature '
                    . formSelect(
                        'structure_nature',
                        [
                            \App\View\Admin\TypeEditorFace::NATURE_EDIFICE => 'Édifice (porte)',
                            \App\View\Admin\TypeEditorFace::NATURE_OBSTACLE => 'Obstacle (mur)',
                        ],
                        \App\View\Admin\TypeEditorFace::NATURE_EDIFICE,
                        null,
                        'class="form-control form-control-sm d-inline-block" style="width:auto"'
                        . ' title="Édifice : vrai bâtiment, a une porte (Ouvert/Fermé, dialogue). Obstacle : mur construit, sans porte (is_open = future passabilité)."'
                    )
                    . '</label> ')
            : '<input type="hidden" name="structure_nature" value="' . \App\View\Admin\TypeEditorFace::NATURE_EDIFICE . '">')
        /* A road never blocks: RouteType answers for it. A decor blocks
           cell by cell, painted on its Formes page. No box to tick for either. */
        . ($face->isRoute() || $face->isScenery() ? '' : '<label class="mr-3"><input type="checkbox" name="blocks_passage" '
        . checked(!$isEdit || $race->blocksPassage())
        . ' title="Décoché : on marche sur sa case (mobilier bas, passage)."> Bloque le passage</label> '
        . '<label class="mr-3"><input type="checkbox" name="blocks_projectiles" '
        // Coché par défaut pour un type (un mur arrête la flèche), pas
        // pour une race de personnage (les tirs passent, sauf exception).
        . checked($isEdit ? $race->blocksProjectiles() : $face->isStructure())
        . ' title="Décoché (défaut des personnages) : les tirs passent. Coché : bloque la ligne de tir."> Bloque les tirs</label> ')
        /* Playable: a character race is offered at registration, a building
           type can be driven from its faction page. Nothing else plays. */
        . (!$face->isStructure() || $face->key === \App\View\Admin\TypeEditorFace::BUILDING
            ? '<label class="mr-3"><input type="checkbox" name="playable" '
                . checked($isEdit && $race->getPlayable()) . '> '
                . ($face->isStructure() ? 'Pilotable (depuis la page de faction)' : 'Jouable (proposée à l\'inscription)') . '</label>'
            : '')
        . (static function () use ($isEdit, $race, $face): string {
                $isBuilding = $face->key === \App\View\Admin\TypeEditorFace::BUILDING;
                $declared = $isEdit
                    ? ((new \App\Service\Map\EntityTypeFootprintService())->catalogue()[$race->getName()] ?? null)
                    : null;
                // A new building type starts at the game's floor: 2×2; anything else at one cell.
                $w = $declared !== null ? $declared->width() : ($isEdit || !$isBuilding ? 1 : 2);
                $h = $declared !== null ? $declared->height() : ($isEdit || !$isBuilding ? 1 : 2);
                $shapeLink = $isEdit
                    ? '/admin/footprints.php?type=' . e(urlencode($race->getName()))
                    : '/admin/footprints.php';

                return ($isBuilding ? '<label class="mr-3">Travail de construction '
                    . '<input type="number" class="form-control form-control-sm d-inline-block" style="width:80px" name="build_work"'
                    . ' min="0" max="999" value="' . ($isEdit ? (int) $race->getBuildWork() : 0) . '"'
                    . ' title="Unités de travail par case pour le construire (multipliées par le nombre de cases de l\'emprise). 0 : construit en une action.'
                    . ' Sinon, construire ouvre un chantier fermé, aux PV minimum, que l\'action travailler fait avancer.">'
                    . ' <small class="text-muted">par case, 0 = instantané</small></label> '
                    /* The hidden field tells the save the box was on the form: an unticked box sends nothing. */
                    . '<label class="mr-3"><input type="hidden" name="lockable_shown" value="1">'
                    . '<input type="checkbox" name="lockable" ' . checked($isEdit && $race->isLockable())
                    . ' title="Coché : une porte se ferme et s\'ouvre depuis la page de faction ; un bâtiment a une serrure."> Se ferme</label> '
                    . race_keeping_fields($isEdit ? (new \App\Service\ItemKeepingService())->rulesFor($race->getName()) : null) : '')
                    . '<label class="mr-3">Emprise '
                    . '<input type="number" class="form-control form-control-sm d-inline-block" style="width:64px" name="fp_w"'
                    . ' min="1" max="8" value="' . $w . '" title="Largeur en cases"> × '
                    . '<input type="number" class="form-control form-control-sm d-inline-block" style="width:64px" name="fp_h"'
                    . ' min="1" max="8" value="' . $h . '" title="Hauteur en cases">'
                    . ' <small class="text-muted">cases ; figure à trous, cases bloquantes : '
                    . '<a href="' . $shapeLink . '">Formes</a></small></label> '
                    . '<input type="hidden" name="fp_prev_w" value="' . ($declared !== null ? $w : 0) . '">'
                    . '<input type="hidden" name="fp_prev_h" value="' . ($declared !== null ? $h : 0) . '">';
            })()
        . ($face->isStructure()
            ? '<label class="mr-3"><input type="checkbox" name="readable_from_afar" '
                . checked($race instanceof StructureType && $race->isReadableFromAfar())
                . ' title="Coché : l\'inscription de ce type d\'objet est lisible de loin (pancarte, enseigne).'
                . ' Décoché : il faut être sur une case voisine (plaque gravée, épitaphe)."> Inscription lisible de loin</label> '
            : '')
        . ($face->isStructure()
            ? '<label class="mr-3"><input type="checkbox" name="tiled_hidden" '
                . checked($isEdit && $race->isTiledHidden())
                . ' title="Retire ce type des palettes de tiled et de Tiled ; les exemplaires déjà posés restent affichés."> Masqué dans Tiled</label> '
            : '')
        . ($face->isStructure() && !$face->isRoute()
            ? '<label class="mr-3">Longévité '
                . '<input type="number" class="form-control form-control-sm d-inline-block" style="width:80px" name="decay_lifespan"'
                . ' min="0" max="' . \App\Entity\Race::MAX_DECAY_LIFESPAN . '" value="' . ($isEdit ? $race->getDecayLifespan() : 100) . '"'
                . ' title="Durée de la décrépitude, en % des durées réglées dans l\'administration. 200 : deux fois plus longue. 0 : ne se dégrade jamais.">'
                . ' <small class="text-muted">% (bois 100, pierre 150, fer 200, 0 = éternel)</small></label> '
            : '')
        . '<label><input type="checkbox" name="hidden" '
        . checked(!$isEdit || $race->getHidden()) . '> Cachée</label>'
        . '<small class="form-text text-muted">Cachée : la race n\'est pas proposée à l\'inscription, même jouable.'
        . ' Seules les races proposées à l\'inscription comptent pour le « premier joueur », référence du bonus d\'XP'
        . ' de rattrapage et du classement.</small>'
        . '</div></div>'
        /* The two repair recipes, shared with the item page. */
        . ($face->isStructure()
            ? '<div class="col-12">' . \App\View\Admin\RepairRecipeFields::render($isEdit ? (new \App\Service\TypeRepairService())->recipesOf($race->getName()) : []) . '</div>'
            : '')
        /* Le rendement du TYPE : ce qu'un exemplaire posé rend, partout, sans
           qu'on ait à le déclarer plan par plan. Un plan peut encore dévier
           depuis Cartes → Rendements, et cette ligne-là prend alors le pas. */
        /* On demande la CAPACITÉ, pas la classe : ce formulaire règle un
           rendement, donc il s'adresse à ce qui se récolte. Le jour où les
           plantes se récolteront aussi, cette ligne n'aura pas à changer. */
        . ($face->harvests()
            ? '<div class="form-group col-12"><label>Rendement du type</label><div class="form-row">'
                . '<div class="col-4">'
                . formSelect(
                    'harvest_item',
                    item_options(),
                    $race instanceof HarvestableInterface ? $race->getHarvestItem() : '',
                    '— ne rend rien —',
                    'class="form-control form-control-sm"'
                )
                . '</div>'
                /* Épuisement et repousse décrivent une RESSOURCE : elle tarit
                   sur place et repousse sur place. Une plante, elle, est
                   cueillie et disparaît — sa repousse est un autre mécanisme
                   (items.grow_rate + déclencheurs `grow`), qui n'a pas encore
                   rejoint le type. Afficher ces deux cadrans pour une fleur
                   serait offrir des réglages sans effet. */
                /* Une plante dit COMBIEN elle rend : la quantité est son seul
                   autre réglage, puisque ni épuisement ni repousse ne la
                   concernent. Une ressource, elle, tire sur le nombre de
                   voisines — sa quantité ne se règle pas ici. */
                . ($face->key === \App\View\Admin\TypeEditorFace::PLANT
                    ? '<div class="col-2"><input type="number" class="form-control form-control-sm" name="harvest_min"'
                        . ' value="' . ($race instanceof PlantType ? $race->getHarvestMin() : PlantType::DEFAULT_MIN) . '"'
                        . ' min="1" max="99" title="Quantité minimale rendue à la cueillette"></div>'
                        . '<div class="col-2"><input type="number" class="form-control form-control-sm" name="harvest_max"'
                        . ' value="' . ($race instanceof PlantType ? $race->getHarvestMax() : PlantType::DEFAULT_MAX) . '"'
                        . ' min="1" max="99" title="Quantité maximale rendue à la cueillette"></div>'
                    : '')
                . ($face->isResource()
                    ? '<div class="col-4"><input type="number" class="form-control form-control-sm" name="harvest_exhaust"'
                        . ' value="' . ($race instanceof HarvestableInterface && $race->getHarvestExhaust() !== null ? (int) $race->getHarvestExhaust() : '') . '"'
                        . ' min="1" max="100" placeholder="épuisement (1-100)"></div>'
                        . '<div class="col-4"><input type="number" class="form-control form-control-sm" name="harvest_regrow"'
                        . ' value="' . ($race instanceof HarvestableInterface && $race->getHarvestRegrow() !== null ? (int) $race->getHarvestRegrow() : '') . '"'
                        . ' min="1" max="1000" placeholder="repousse (1-1000)"></div>'
                    : '')
                . '</div><small class="form-text text-muted">Vide : ce type ne rend rien et fouiller ne rapporte rien,'
                . ' sauf rendement déclaré par un plan.'
                . ($face->isResource()
                    ? ' Les deux échelles sont différentes : épuisement sur 100, repousse sur 1000.'
                    : ' Les deux nombres sont la quantité rendue, du minimum au maximum.'
                        . ' Une plante cueillie disparaît : elle ne s\'épuise pas et ne repousse pas sur place.'
                        . ' Sa repousse se configure encore sur l\'objet (grow_rate) et par les déclencheurs « grow ».')
                . '</small></div>'
            : '')
        /* Un statut au passage : qui marche sur un exemplaire le reçoit, comme sur un élément (ronces). */
        . ($face->key === \App\View\Admin\TypeEditorFace::PLANT
            ? '<div class="form-group col-12"><label>Statut au passage</label><div class="form-row">'
                . '<div class="col-4">'
                . formSelect('step_effect', (new \App\Action\Schema\OptionCatalog())->effects(), $isEdit ? race_step_effect($race->getName())['effect'] : '', '— aucun —', 'class="form-control form-control-sm"')
                . '</div>'
                . '<div class="col-2"><input type="number" class="form-control form-control-sm" name="step_effect_duration" min="0" max="99"'
                . ' value="' . ($isEdit ? race_step_effect($race->getName())['duration'] : 1) . '" title="Durée en tours"></div>'
                . '<div class="col-2"><input type="number" class="form-control form-control-sm" name="step_effect_value" min="1" max="99"'
                . ' value="' . ($isEdit ? race_step_effect($race->getName())['value'] : 1) . '" title="Intensité"></div>'
                . '</div><small class="form-text text-muted">Qui marche sur une plante de ce type reçoit ce statut, pour cette durée (tours) et à cette intensité.</small></div>'
            : '')
        . ($face->isStructure()
            ? '<div class="form-group col-12"><label>Inscription par défaut</label>'
                . '<textarea class="form-control" name="default_text" rows="2"'
                . ' placeholder="Inscription d\'un exemplaire neuf de ce type. Vide : aucune inscription.">'
                . e($race instanceof StructureType ? $race->getDefaultText() : '') . '</textarea>'
                . '<small class="form-text text-muted">Copiée à la pose, puis modifiable sur l\'exemplaire :'
                . ' changer ce défaut ne modifie pas les exemplaires déjà posés.</small></div>'
                . '<div class="form-group col-md-4"><label>Dialogue par défaut</label><div>'
                . formSelect(
                    'default_dialog',
                    array_combine($dialogNames, $dialogNames),
                    $race instanceof StructureType && $race->getDefaultDialog() !== '' ? $race->getDefaultDialog() : null,
                    '— aucun —',
                    'class="form-control form-control-sm"'
                )
                . '</div><small class="form-text text-muted">Copié sur chaque exemplaire neuf, comme l\'inscription ;'
                . ' modifiable ensuite bâtiment par bâtiment.</small></div>'
            : '')
        . '<div class="form-group col-12"><label>Description</label>'
        . '<textarea class="form-control" name="description" rows="5">'
        . e($isEdit ? $race->getDescription() : '') . '</textarea></div>'
        . '<div class="form-group col-12"><label>Commentaire</label>'
        . '<textarea class="form-control" name="comment" rows="3">'
        . e($isEdit ? $race->getComment() : '') . '</textarea>'
        . '<small class="form-text text-muted">Note pour les admins, jamais affichée en jeu.</small></div>'
        . '</div></div></div>'

        . '<div class="card mb-3"><div class="card-header">Apparence &amp; monde</div><div class="card-body"><div class="row">'
        . ($isEdit
            ? '<div class="form-group col-md-2"><label>' . ($face->isStructure() ? 'Image' : 'Avatar') . '</label>'
                . '<div>' . race_image_cell($race->getName(), $face) . '</div>'
                . '<a class="btn btn-sm btn-outline-secondary mt-1" href="' . $face->imagesPage()
                . '?type=avatar&amp;race=' . e(urlencode($race->getName())) . '">Gérer les images</a>'
                . '<small class="form-text text-muted">Première image du stock'
                . ($face->isStructure() ? ' : sprite des entités posées.' : ' ; les joueurs choisissent leur image en jeu.')
                . '</small></div>'
            : '')
        . '<div class="form-group col-md-2"><label>Couleur de fond</label>'
        . '<input type="color" class="form-control" name="bgColor" value="'
        . e($isEdit ? $race->getBgColor() : '#FFFFFF') . '">'
        . '<small class="form-text text-muted">Carte, classements, bordures de couleur des races.</small></div>'
        . '<div class="form-group col-md-2"><label>Couleur du texte</label>'
        . '<input type="text" class="form-control" name="color" value="'
        . e($isEdit ? $race->getColor() : 'black') . '"></div>'
        . '<div class="form-group col-md-2"><label>Couleur de blessure</label>'
        . '<input type="color" class="form-control" name="wound_color" value="'
        . e($isEdit ? $race->getWoundColor() : \App\Service\RaceService::DEFAULT_WOUND_COLOR) . '">'
        . '<small class="form-text text-muted">Voile des PV perdus (portrait, carte) : rouge sang par défaut, bronze pour une structure par exemple.</small></div>'
        . ($face->isStructure()
            ? '<input type="hidden" name="faction" value="' . e($isEdit ? $race->getFaction() : '') . '">'
                . '<input type="hidden" name="plan" value="' . e($isEdit ? $race->getPlan() : '') . '">'
            : '<div class="form-group col-md-3"><label>Faction de départ</label>'
                . race_faction_select($isEdit ? $race->getFaction() : '')
                . '<small class="form-text text-muted">Faction d\'un personnage de cette race à sa création.'
                . ' Plusieurs races peuvent partager une faction.</small></div>'
                . '<div class="form-group col-md-3"><label>Plan d\'origine</label>'
                . formSelect('plan', plan_choices(), $isEdit ? (string) $race->getPlan() : null, '— aucun —') . '</div>')
        . '</div></div></div>'

        . '<div class="card mb-3"><div class="card-header">Caractéristiques</div><div class="card-body"><div class="row">'
        . $caracInputs
        . '</div></div></div>'

        . ($face->isStructure()
            ? '<textarea name="starter_actions" hidden>' . e($starterActions) . '</textarea>'
                . '<textarea name="spells" hidden>' . e($spells) . '</textarea>'
            : '<div class="card mb-3"><div class="card-header">Listes d\'actions</div><div class="card-body"><div class="row">'
                . '<div class="form-group col-md-6"><label>Actions de départ (une par ligne)</label>'
                . $picker('starter_actions')
                . '<textarea class="form-control" name="starter_actions" rows="10" spellcheck="false">'
                . e($starterActions) . '</textarea>'
                . '<small class="form-text text-muted">Accordées à la création du personnage (ex: attaquer, dmg1/pic_de_pierre).</small></div>'
                . '<div class="form-group col-md-6"><label>Sorts apprenables (un par ligne)</label>'
                . $picker('spells')
                . '<textarea class="form-control" name="spells" rows="10" spellcheck="false">'
                . e($spells) . '</textarea>'
                . '<small class="form-text text-muted">Conditionnent le marchand de sorts et les objets à sort intégré.</small></div>'
                . '</div></div></div>')

        . '<button type="submit" class="btn btn-primary">'
        . ($isEdit ? 'Enregistrer' : ($face->isStructure() ? 'Créer le type' : 'Créer la race')) . '</button>'
        . '</form>'
        . ($isEdit ? race_render_delete_zone($race, $csrfToken) : '')
        . $catalog
        . $pickerScript;
}

/**
 * Zone de suppression du formulaire d'édition. Le garde-fou côté serveur
 * (RaceService::deleteRace) refuse tant que players.race référence la race ;
 * ici on adapte juste l'UI : bouton actif + confirmation, ou explication.
 */
function race_render_delete_zone(Race $race, string $csrfToken): string
{
    $service = new RaceService();
    $face = TypeEditorFace::of($race);
    $players = $service->countPlayersUsingRace($race->getName());

    if ($players > 0) {
        // Deux vocabulaires : un type est bloqué par ses entités posées
        // (ou remisées aux limbes), une race par ses personnages.
        $guard = $face->isStructure()
            ? 'Suppression impossible : <strong>' . $players . '</strong> entité(s) de ce type existent'
                . ' encore, posées sur le plateau ou stockées dans les limbes. Retirez-les d\'abord'
                . ' (Bâtiments → <a href="/admin/buildings.php">Posés</a>).'
            : 'Suppression impossible : cette race est encore utilisée par '
                . race_character_counts($service->countCharactersByRaceName()[$race->getName()]
                    ?? ['players' => 0, 'inactive' => 0, 'npcs' => 0])
                . '. Pour la retirer du jeu, décochez « Jouable » et cochez « Cachée ».';
        $body = '<p class="mb-0 text-muted">' . $guard . '</p>';
    } else {
        $noun = $face->isStructure() ? 'le type de bâtiment' : 'la race';
        $body = '<form method="post" action="/admin/races-save.php?action=delete" class="d-flex align-items-center gap-3"'
            . ' data-confirm="' . e('Supprimer définitivement ' . $noun . ' « ' . $race->getName() . ' »'
                . ($face->isStructure() ? '' : ' et ses listes d\'actions/sorts') . ' ?') . '">'
            . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
            . '<input type="hidden" name="name" value="' . e($race->getName()) . '">'
            . ($face->isStructure() ? $face->formFields() : '')
            . '<button type="submit" class="btn btn-outline-danger">Supprimer '
            . ($face->isStructure() ? 'le type' : 'la race') . '</button>'
            . '<small class="text-muted">'
            . ($face->isStructure()
                ? 'Aucune entité posée n\'utilise ce type.'
                : 'Aucun personnage n\'utilise cette race. Supprime aussi ses listes d\'actions et de sorts')
            . ' — pensez à exporter un bundle JSON avant, pour pouvoir '
            . ($face->isStructure() ? 'le' : 'la') . ' restaurer.</small>'
            . '</form>';
    }

    $rename = race_render_rename_form($race, $face, $csrfToken);
    if ($rename !== '') {
        $body = $rename . '<hr><h6>Supprimer</h6>' . $body;
    }

    return dangerZone($body);
}

/**
 * Renommage du code technique (TypeRenameService) : types de bâtiment et
 * de décor seulement, code retapé pour confirmer.
 */
function race_render_rename_form(Race $race, TypeEditorFace $face, string $csrfToken): string
{
    if (!TypeRenameService::handles($race)) {
        return '';
    }
    if (!TypeRenameService::isRenamable($race)) {
        return '<h6>Renommer</h6><p class="text-muted">Code écrit en dur dans le jeu : non renommable.</p>';
    }
    $name = e($race->getName());

    return '<h6>Renommer</h6>'
        . '<form method="post" action="/admin/races-save.php?action=rename">'
        . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
        . '<input type="hidden" name="name" value="' . $name . '">'
        . $face->formFields()
        . '<div class="form-group"><label>Nouveau code technique</label>'
        . '<input type="text" class="form-control" name="new_name" required'
        . ' pattern="[a-z][a-z0-9_]*" placeholder="nouveau_code" style="max-width:20rem;"></div>'
        . '<div class="form-group"><label>Confirmation : retapez le code actuel (<code>' . $name . '</code>)</label>'
        . '<input type="text" class="form-control" name="confirm_code" required autocomplete="off"'
        . ' placeholder="' . $name . '" style="max-width:20rem;"></div>'
        . '<button type="submit" class="btn btn-outline-danger">Renommer le type</button>'
        . '</form>';
}

/* -------------------------------------------------------------------------
 * Route
 * ---------------------------------------------------------------------- */
$csrfToken = (new CsrfProtectionService())->generateToken();
$service = new RaceService();

$action = $_GET['action'] ?? 'list';

/* One table, three faces: playable races here, building types through
 * structure-types.php and scenery types through scenery-types.php — thin
 * wrappers that set the query before including this page. */
$face = TypeEditorFace::fromRequest($_GET);

$options = [];
if ($action === 'new') {
    $title = race_form_title(null, $face);
    $options['back'] = [$face->page, $face->title];
    $content = race_render_form(null, $csrfToken, $face);
} elseif ($action === 'edit') {
    $race = $service->getRaceByName((string) ($_GET['name'] ?? ''));
    if ($race === null) {
        setFlash('warning', $face->singular . ' introuvable.');
        redirectTo($face->page);
    }
    /* The row decides: editing from anywhere shows its own face. */
    $face = TypeEditorFace::of($race);
    $title = race_form_title($race, $face);
    $options['back'] = [$face->page, $face->title];
    $content = race_render_form($race, $csrfToken, $face);
} else {
    // Every road image is a road type, placed or not yet
    if ($face->isRoute()) {
        (new \App\Service\Map\RouteTypeService())->ensure(\App\Service\Map\RouteTypeService::imageNames());
    }

    $kept = array_values(array_filter(
        $service->getAllRaces(),
        static fn (Race $race): bool => $face->keeps($race)
    ));
    $title = $face->title;
    $options['actions'] = race_list_actions($face);
    $content = race_render_list($kept, $face);
}

echo admin_layout($title, $content, $options);
