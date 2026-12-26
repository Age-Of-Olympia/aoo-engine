<?php
/**
 * Items catalog management (admin dashboard → Objets).
 *
 * CRUD complet sur le catalogue : création (?action=new), édition de
 * toutes les colonnes (flags, usure, stats, caracs, JSON), export
 * bundle JSON par objet ou global (action-export.php?type=item) et
 * import via action-import.php — même cycle de vie que races,
 * factions, dialogues et plans.
 *
 * All mutations POST to items-save.php (CSRF-validated, PRG). This
 * page only renders. Access enforced by layout.php via
 * AdminMenuAccessService.
 */

require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\CsrfProtectionService;
use Classes\Item;

/** Libellés UI des déclencheurs — les CLÉS viennent de Item::WEAR_TRIGGERS. */
const ITEM_WEAR_TRIGGER_LABELS = [
    'move'    => 'Déplacement',
    'usage'   => 'Utilisation',
];

/** UI labels for the combat roles — the KEYS come from WearService::PROFILES. */
const ITEM_WEAR_PROFILE_LABELS = [
    ''           => 'D\'après l\'emplacement (recommandé)',
    'weapon'     => 'Arme — s\'use en frappant',
    'protection' => 'Protection — s\'use en encaissant',
    'neutral'    => 'Ni l\'un ni l\'autre — ne s\'use qu\'à la mort',
    'none'       => 'Ne s\'use jamais au combat',
];

/** Libellés UI des flags — les CLÉS viennent de Item::FLAG_KEYS. */
const ITEM_FLAG_LABELS = [
    'cursed' => 'Maudit (ne se lâche ni se déséquipe)',
    'vorpal' => 'Vorpal',
    'is_bankable' => 'Stockable en banque',
    'is_deprecated' => 'Déprécié',
    'vanish_on_break' => 'Disparaît une fois brisé (le butin est répandu au sol, pas d\'épave)',
    'fragile' => 'Fragile (non réparable, se détruit à 0 d\'usure)',
    'magique' => 'Magique (équipé, les dégâts d\'attaque utilisent la Puissance)',
    'lockable' => 'Se ferme (posé : coffre avec serrure)',
    'blocks_passage' => 'Posé, bloque le passage',
    'blocks_projectiles' => 'Posé, bloque les tirs',
];

/** 0/1 columns of Item::SPECIAL_KEYS (seeder, bundles) ticked with the flags; saved by the specials loop. */
const ITEM_SPECIAL_FLAG_LABELS = ['spellMalus' => 'Interdit la magie (équipé, le porteur ne peut plus lancer de sorts)'];

/** @return array<string, string> structure types an object may require, name => label */
function building_type_names(): array
{
    $out = [];
    foreach ((new \App\Service\RaceService())->getBuildingTypes() as $race) {
        $out[$race->getName()] = $race->getLabel();
    }
    asort($out);
    return $out;
}

/** @return array<int, object> catalog rows ordered by name */
function items_catalog(): array
{
    $rows = [];
    $res = (new \Classes\Db())->exe('SELECT * FROM items ORDER BY name');
    while ($row = $res->fetch_object()) {
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Joueurs distincts possédant chaque objet (inventaire ∪ banque) — la
 * colonne « Joueurs » de la liste, et le garde-fou du bouton Supprimer.
 *
 * @return array<int, int> item_id => nombre de joueurs
 */
function items_owner_counts(): array
{
    $counts = [];
    /* Mêmes quatre emplacements que la liste détaillée
     * (ItemOwnershipService / admin/item-owners.php) : sans les offres
     * et les échanges, un objet engagé ne comptait plus nulle part, et
     * le compteur contredisait sa propre page de détail. Les lignes à
     * quantité nulle sont écartées — une pile vidée n'est pas une
     * détention. */
    $res = (new \Classes\Db())->exe(
        "SELECT item_id, COUNT(DISTINCT player_id) AS n FROM (
            SELECT item_id, player_id FROM players_items WHERE n > 0
            UNION
            SELECT item_id, player_id FROM players_items_bank WHERE n > 0
            UNION
            SELECT i.item_id, e.holder_id FROM players e
                JOIN item_instances i ON i.entity_id = e.id WHERE i.destroyed = 0 AND e.holder_id IS NOT NULL
            UNION
            SELECT item_id, player_id FROM items_bids WHERE stock > 0
            UNION
            SELECT item_id, player_id FROM players_items_exchanges WHERE n > 0
         ) AS u GROUP BY item_id"
    );
    while ($row = $res->fetch_object()) {
        $counts[(int) $row->item_id] = (int) $row->n;
    }
    return $counts;
}

function item_flag_badges(object $row): string
{
    $badges = [];
    foreach ([
        'cursed' => ['Maudit', 'danger'],
        'vorpal' => ['Vorpal', 'info'],
        'magique' => ['Magique', 'success'],
        'is_deprecated' => ['Déprécié', 'secondary'],
    ] as $col => [$label, $style]) {
        if (!empty($row->$col)) {
            $badges[] = '<span class="badge badge-' . $style . '">' . $label . '</span>';
        }
    }
    if (empty($row->is_bankable)) {
        $badges[] = '<span class="badge badge-warning">Non bancable</span>';
    }
    if (!empty($row->exotique)) {
        static $raceLabels = null;
        $raceLabels ??= character_race_choices();
        $badges[] = '<span class="badge badge-secondary">Exotique (' . e($raceLabels[$row->exotique] ?? $row->exotique) . ')</span>';
    }
    return $badges === [] ? '<span class="text-muted">—</span>' : implode(' ', $badges);
}

function item_wear_cell(object $row): string
{
    $profile = (string) ($row->wear_profile ?? '');

    if ($profile === \App\Service\WearService::PROFILE_NONE) {
        return '<span class="text-muted">exempté</span>';
    }

    /* Combat wears BY DEFAULT: the cell says what the object is, and keeps
     * "never wears" for the objects standing outside every rule. */
    $parts = [];

    if ($profile !== '') {
        $parts[] = e(ITEM_WEAR_PROFILE_LABELS[$profile] ?? $profile);
    }

    $rate = (int) ($row->wear_rate ?? 1);
    if ($rate > 1) {
        $parts[] = '<b>×' . $rate . '</b> par point';
    }

    $triggers = trim((string) $row->wear_triggers);
    if ($triggers !== '') {
        $parts[] = 'par tour sur ' . e($triggers);
    }

    return $parts === [] ? '<span class="text-muted">règles par défaut</span>' : implode(' · ', $parts);
}

/**
 * Folded summary of the Usure section.
 *
 * @param list<string> $triggers per-turn triggers still ticked
 */
function items_wear_digest(string $profile, int $rate, array $triggers, int $durabilityMax): string
{
    if ($profile === \App\Service\WearService::PROFILE_NONE) {
        return 'exempté · vie ' . $durabilityMax;
    }

    $parts = [$profile === '' ? 'règles par défaut' : (ITEM_WEAR_PROFILE_LABELS[$profile] ?? $profile)];

    if ($rate > 1) {
        $parts[] = '×' . $rate . ' par point';
    }
    if ($triggers !== []) {
        $parts[] = 'par tour : ' . implode(', ', $triggers);
    }
    $parts[] = 'vie ' . $durabilityMax;

    return implode(' · ', $parts);
}

/**
 * Badge du type d'objet — le geste « Utiliser » qu'il implique se lit
 * d'un coup d'œil dans la liste.
 */
function item_type_badge(string $type): string
{
    $styles = [
        'instrument' => ['Instrument', 'primary', 'Modifie les chants divins (1 Ae)'],
        'equipement' => ['Équipement', 'primary', 'Se porte (1 Ae)'],
        'consommable' => ['Consommable', 'success', 'Se consomme (1 Ac)'],
        Item::TYPE_CONSTRUCTIBLE => ['Constructible', 'warning',
            'Système actuel : construit depuis l\'inventaire comme entité bâtiment (PV, porte, fiche)'],
        'structure' => ['Structure (ancien)', 'danger',
            'Ancien système de pose (build.php, supprimé) — plus aucun usage en jeu : à migrer en Constructible'],
        'matiere' => ['Matière', 'secondary', 'Matériau d\'artisanat, sans usage direct'],
        Item::TYPE_QUETE => ['Objet de quête', 'info',
            'Carte, clef, relique… aucune mécanique associée : ni équipable, ni consommable'],
    ];
    [$label, $style, $help] = $styles[$type] ?? [($type !== '' ? ucfirst($type) : '—'), 'light', ''];

    return '<span class="badge badge-' . $style . '"' . ($help !== '' ? ' title="' . e($help) . '"' : '') . '>'
        . e($label) . '</span>';
}

/** @param array<int, object> $items */
/**
 * Sections renseignées alors que le type de l'objet ne les utilise pas
 * (usure sans equipement, effets sans consommable, pousses sans
 * graine) — la même détection que les volets « hors type » de la
 * fiche, pour marquer la liste comme la liste des plans marque les
 * siens.
 *
 * @return list<string> libellés des incohérences, vide si sain
 */
function items_type_inconsistencies(object $row, string $type): array
{
    $extra = json_decode((string) ($row->extra ?? ''));

    $issues = [];
    if (((int) ($row->wear_rate ?? 1) > 1
            || trim((string) ($row->wear_triggers ?? '')) !== ''
            || (string) ($row->wear_profile ?? '') !== '')
        && $type !== 'equipement') {
        $issues[] = 'usure';
    }
    if (is_object($extra) && !empty($extra->effet) && $type !== 'consommable') {
        $issues[] = 'effets de consommation';
    }
    // growZMin : isset et non !empty — 0 est une contrainte valide (« pas
    // sous le niveau de la mer »), pas une absence de contrainte.
    if (is_object($extra) && (!empty($extra->growTo) || isset($extra->growZMin)) && $type !== 'graine') {
        $issues[] = 'pousses de graine';
    }

    return $issues;
}

function items_render_list(array $items, string $csrfToken): string
{
    $rows = [];
    $ownerCounts = items_owner_counts();
    foreach ($items as $row) {
        $type = (string) ($row->type ?? '');

        // Vignettes carte (mur / mur brisé) quand elles existent — repérage
        // rapide des structures constructibles et de leur état visuel.
        $mapThumbs = '';
        foreach (['' => '', '_broken' => 'brisé'] as $suffix => $title) {
            $wallPath = 'img/walls/' . $row->name . $suffix . '.png';
            if (is_file($_SERVER['DOCUMENT_ROOT'] . '/' . $wallPath)) {
                $mapThumbs .= ' <img src="/' . e($wallPath) . '" style="max-height:20px" title="carte ' . $title . '" alt="">';
            }
        }

        // Supprimable seulement sans détenteur — les autres références
        // (instances, sol, recettes, marché) sont re-vérifiées côté
        // items-save.php avec le détail du refus.
        $owners = $ownerCounts[(int) $row->id] ?? 0;
        $deleteButton = ' <form method="post" class="d-inline"'
            . ' action="/admin/items-save.php?action=delete"'
            . ' data-confirm="' . e('Supprimer définitivement « ' . $row->name . ' » du catalogue ?') . '">'
            . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
            . '<input type="hidden" name="id" value="' . (int) $row->id . '">'
            . '<button class="btn btn-sm btn-outline-danger"'
            . ($owners > 0 ? ' disabled title="Encore détenu par ' . $owners . ' joueur(s)"' : ' title="Supprimer du catalogue"')
            . '>Supprimer</button>'
            . '</form>';

        // Incohérences type ↔ sections (mêmes règles que la fiche) :
        // badge orange dans la colonne Type, comme la liste des plans.
        $issues = items_type_inconsistencies($row, $type);
        $issuesBadge = $issues !== []
            ? ' <span class="badge badge-solid badge-warning"'
                . ' title="Champs renseignés sans rapport avec le type : ' . e(implode(', ', $issues)) . ' — ouvrez la fiche pour corriger.">'
                . '<i class="fas fa-exclamation-triangle"></i> ' . count($issues) . '</span>'
            : '';

        // « Sans type » : facette distincte de « tous » pour admin-list.js
        $rows[] = '<tr data-type="' . ($type !== '' ? e(ucfirst($type)) : 'Sans type') . '">'
            . '<td><img src="/img/items/' . e($row->name) . '_mini.webp" style="max-height:24px"'
            . ' onerror="this.style.display=\'none\'" alt=""> '
            . (trim((string) ($row->label ?? '')) !== '' ? techLabel($row->label, $row->name) : '<code>' . e($row->name) . '</code>')
            . $mapThumbs . '</td>'
            . '<td>' . item_type_badge($type) . $issuesBadge . '</td>'
            . '<td>' . item_flag_badges($row) . '</td>'
            . '<td>' . ($row->spell !== '' && $row->spell !== null ? e($row->spell) : '<span class="text-muted">—</span>') . '</td>'
            . '<td>' . item_wear_cell($row) . '</td>'
            . '<td title="Joueurs distincts en possédant (inventaire ou banque)">'
            . ($owners > 0
                ? '<a href="/admin/item-owners.php?id=' . (int) $row->id . '"><strong>' . $owners . '</strong></a>'
                : '<span class="text-muted">0</span>') . '</td>'
            . '<td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="/admin/items.php?action=edit&id=' . (int) $row->id . '">Éditer</a> '
            . '<a class="btn btn-sm btn-outline-secondary" title="Exporter le bundle JSON"'
            . ' href="/admin/action-export.php?type=item&name=' . e(urlencode($row->name)) . '">JSON</a>'
            . $deleteButton . '</td>'
            . '</tr>';
    }

    return renderTable(
            ['Objet', 'Type', 'Flags', 'Sort lié', 'Usure', 'Joueurs', ''],
            $rows,
            'class="table table-sm table-striped align-middle" data-admin-list data-page-size="50" data-facets="type:Type"'
        );
}

/**
 * <select multiple> d'effets de consommation, options depuis le
 * catalogue (admin → Effets). Une valeur enregistrée qui n'y est plus
 * reste proposée, marquée ⚠, pour ne pas être écrasée en silence.
 *
 * @param string[] $selected
 */
function item_effect_multiselect(string $field, array $selected, string $label, string $hint): string
{
    $known = (new \App\Service\EffectService())->getEffectNames();

    $options = '';
    foreach (array_diff($selected, $known) as $orphan) {
        $options .= '<option value="' . e($orphan) . '" selected>⚠ inconnue : ' . e($orphan) . '</option>';
    }
    foreach ($known as $effectName) {
        $options .= '<option value="' . e($effectName) . '"'
            . (in_array($effectName, $selected, true) ? ' selected' : '') . '>' . e($effectName) . '</option>';
    }

    return '<div class="form-group"><label>' . $label . '</label>'
        . '<select data-fills name="' . $field . '[]" class="form-control" multiple size="5">' . $options . '</select>'
        . '<small class="text-muted">' . $hint . '</small></div>';
}

/**
 * The spell an item carries, picked from the actions catalogue in DB.
 *
 * It used to be a free-text field resolved through the legacy JSON gateway:
 * an unknown name reached `$spellJson->name` and fataled on the item line.
 * A picker cannot name a spell that does not exist.
 */
function item_spell_select(string $field, string $selected): string
{
    $spells = (new \App\Service\ActionService())->getCastableSpellNames();

    $options = '<option value="">— aucun —</option>';
    if ($selected !== '' && !array_key_exists($selected, $spells)) {
        $options .= '<option value="' . e($selected) . '" selected>⚠ inconnu : ' . e($selected) . '</option>';
    }
    foreach ($spells as $name => $label) {
        $options .= '<option value="' . e($name) . '"' . ($name === $selected ? ' selected' : '') . '>'
            . e($label) . ' (' . e($name) . ')</option>';
    }

    return '<select name="' . $field . '" class="form-control">' . $options . '</select>';
}

/**
 * Effect + duration rows, shared by the weapon strike effects and the
 * consumable ones. A duration is a TURN COUNT since the effects engine
 * moved to turns: 0 lasts until the next turn, -1 never ends.
 *
 * @param list<array{name: string, duration: ?int, value: ?int, degressive?: bool, extra: array<string, mixed>}> $entries
 */
function item_effect_duration_rows(string $field, array $entries, string $header): string
{
    $known = (new \App\Service\EffectService())->getEffectNames();

    $rows = '<div class="d-flex gap-2 text-muted" style="font-size:85%;">'
        . '<span style="flex:2;">' . $header . '</span>'
        . '<span style="flex:1;">Durée (tours)</span>'
        . '<span style="flex:1;">Intensité</span><span style="flex:1;">Dégressif</span></div>';

    foreach (array_merge($entries, [['name' => '', 'duration' => null, 'value' => null, 'degressive' => false, 'extra' => []]]) as $i => $entry) {
        $options = '<option value="">—</option>';
        if ($entry['name'] !== '' && !in_array($entry['name'], $known, true)) {
            $options .= '<option value="' . e($entry['name']) . '" selected>⚠ inconnue : ' . e($entry['name']) . '</option>';
        }
        foreach ($known as $effectName) {
            $options .= '<option value="' . e($effectName) . '"'
                . ($effectName === $entry['name'] ? ' selected' : '') . '>' . e($effectName) . '</option>';
        }

        /* Keys nothing reads today travel in a hidden field rather than
           being dropped: the column was hand-written JSON before this form. */
        $rows .= '<div class="d-flex gap-2 mb-1">'
            . '<select class="form-control form-control-sm" data-fills name="' . $field . '_name[]" style="flex:2;">' . $options . '</select>'
            . '<input class="form-control form-control-sm" type="number" name="' . $field . '_duration[]" style="flex:1;"'
            . ' value="' . ($entry['duration'] === null ? '' : (int) $entry['duration']) . '" placeholder="1">'
            . '<input class="form-control form-control-sm" type="number" min="1" name="' . $field . '_value[]" style="flex:1;"'
            . ' value="' . ($entry['value'] === null ? '' : (int) $entry['value']) . '" placeholder="1">'
            . '<label style="flex:1;"><input type="checkbox" name="' . $field . '_degressive[' . $i . ']" value="1"'
            . (!empty($entry['degressive']) ? ' checked' : '') . '></label>'
            . '<input type="hidden" name="' . $field . '_extra[]" value="'
            . e($entry['extra'] === [] ? '' : (string) json_encode($entry['extra'], JSON_UNESCAPED_UNICODE)) . '">'
            . '</div>';
    }

    return '<div class="form-group">' . $rows
        . '<small class="text-muted">Durée en <b>tours</b> : vide ou <code>1</code> pour un tour,'
        . ' <code>0</code> jusqu\'au prochain tour, <code>-1</code> sans fin.'
        . ' Intensité : multiplie les modificateurs de l\'effet, vide = <code>1</code>.'
        . ' Ligne au nom vidé = supprimée ; la ligne vierge sert à en ajouter une.</small></div>';
}

/**
 * Lignes des effets d'arme (table item_effects) : effet, durée, déclencheur
 * (coup réussi / raté) et receveur — plus une ligne vierge pour l'ajout.
 *
 * @param list<object{name: string, duration: int, value: int, outcome: string, target: string, degressive: bool}> $rows
 */
function item_strike_effect_rows(array $rows): string
{
    $known = (new \App\Service\EffectService())->getEffectNames();
    $outcomes = ['hit' => 'Coup réussi', 'miss' => 'Coup raté'];
    $targets = ['target' => 'La cible', 'self' => 'Le porteur'];

    $html = '<div class="d-flex gap-2 text-muted" style="font-size:85%;">'
        . '<span style="flex:2;">Effet</span><span style="flex:1;">Durée (tours)</span><span style="flex:1;">Intensité</span>'
        . '<span style="flex:1;">Dégressif</span><span style="flex:1;">Quand</span><span style="flex:1;">Sur qui</span></div>';

    $rows[] = (object) ['name' => '', 'duration' => 1, 'value' => 1, 'outcome' => 'hit', 'target' => 'target', 'degressive' => false];
    foreach ($rows as $i => $row) {
        $options = '<option value="">—</option>';
        foreach ($known as $effectName) {
            $options .= '<option value="' . e($effectName) . '"' . ($effectName === $row->name ? ' selected' : '') . '>' . e($effectName) . '</option>';
        }
        $html .= '<div class="d-flex gap-2 mb-1">'
            . '<select class="form-control form-control-sm" name="strike_effects_name[]" style="flex:2;">' . $options . '</select>'
            . '<input class="form-control form-control-sm" type="number" name="strike_effects_duration[]" style="flex:1;" value="' . (int) $row->duration . '">'
            . '<input class="form-control form-control-sm" type="number" min="1" name="strike_effects_value[]" style="flex:1;" value="' . (int) $row->value . '">'
            . '<label style="flex:1;"><input type="checkbox" name="strike_effects_degressive[' . $i . ']" value="1"' . ($row->degressive ? ' checked' : '') . '></label>'
            . formSelect('strike_effects_outcome[]', $outcomes, $row->outcome, null, 'class="form-control form-control-sm" style="flex:1;"')
            . formSelect('strike_effects_target[]', $targets, $row->target, null, 'class="form-control form-control-sm" style="flex:1;"')
            . '</div>';
    }

    return '<div class="form-group">' . $html
        . '<small class="text-muted">Durée en <b>tours</b> : <code>1</code> pour un tour,'
        . ' <code>0</code> jusqu\'au prochain tour, <code>-1</code> sans fin.'
        . ' Intensité : multiplie les modificateurs de l\'effet.'
        . ' Ligne au nom vidé = supprimée ; la ligne vierge sert à en ajouter une.</small></div>';
}

/**
 * Lignes d'édition des pousses d'une graine (extra.growTo) : nom posé,
 * table de carte cible, taux « 1 chance sur N par jour » — plus une
 * ligne vierge pour l'ajout.
 *
 * @param list<object> $growTo entrées {name, table, chance}
 */
function items_grow_rows(array $growTo): string
{
    $rows = '<div class="d-flex gap-2 text-muted" style="font-size:85%;">'
        . '<span style="flex:2;">Pousse (nom posé sur la carte)</span>'
        . '<span style="flex:2;">Couche</span>'
        . '<span style="flex:1;">1 chance sur…</span></div>';

    foreach (array_merge($growTo, [null]) as $entry) {
        $rows .= '<div class="d-flex gap-2 mb-1">'
            . '<input class="form-control form-control-sm" data-fills name="grow_name[]" style="flex:2;"'
            . ' value="' . e((string) ($entry->name ?? '')) . '" placeholder="ex : arbre1">'
            . '<input class="form-control form-control-sm" name="grow_table[]" list="grow-tables" style="flex:2;"'
            . ' value="' . e((string) ($entry->table ?? '')) . '" placeholder="plants, resources…">'
            . '<input class="form-control form-control-sm" type="number" min="1" name="grow_chance[]" style="flex:1;"'
            . ' value="' . (isset($entry->chance) ? (int) $entry->chance : '') . '" placeholder="N">'
            . '</div>';
    }

    return '<div class="form-group">' . $rows
        . renderDatalist('grow-tables', ['plants' => '', 'resources' => '', 'foregrounds' => ''])
        . '<small class="text-muted"><code>plants</code> pose une plante, <code>resources</code> une ressource ;'
        . ' <code>foregrounds</code> pose un décor de premier plan sous ce nom'
        . '<code class="tech-name">map_&lt;couche&gt;</code>.</small></div>';
}

/**
 * Section repliable du formulaire d'édition : le titre porte un digest
 * toujours visible de ce qui est configuré, le détail ne s'ouvre que
 * quand il concerne l'objet — l'écran ne déplie que le pertinent, le
 * reste demeure accessible d'un clic (retour relecture : « beaucoup de
 * sections, beaucoup de champs, tout empilé »).
 */
/**
 * @param string|null $forType section liée à un type d'objet : le
 *        sélecteur Type l'ouvre quand il prend cette valeur et la
 *        replie/estompe sinon (les champs restent soumis et éditables)
 * @param bool $warnNow état initial de l'avertissement, avant que le script
 *        ne reprenne la main : il relit les contrôles marqués data-fills,
 *        donc l'état « renseignée » suit l'édition au lieu d'être figé au
 *        rendu
 */
function items_edit_section(string $title, string $digest, bool $open, string $html,
    ?string $forType = null, bool $warnNow = false): string
{
    $warnBadge = $forType !== null
        ? '<span class="badge badge-solid badge-warning item-section-warn"'
            . ($warnNow ? '' : ' hidden')
            . ' title="Section renseignée alors que le type de l\'objet ne l\'utilise pas'
            . ' — nettoyez-la ou changez le type.">'
            . '<i class="fas fa-exclamation-triangle"></i> hors type</span>'
        : '';

    return '<details class="item-section"' . ($open || $warnNow ? ' open' : '')
        . ($forType !== null ? ' data-for-type="' . e($forType) . '"' : '')
        . '>'
        . '<summary><span class="item-section-title">' . $title . '</span>'
        . $warnBadge
        . '<span class="item-section-digest">' . $digest . '</span></summary>'
        . '<div class="item-section-body">' . $html . '</div>'
        . '</details>';
}

function items_render_edit(object $row, string $csrfToken): string
{
    $triggers = array_filter(array_map('trim', explode(',', (string) $row->wear_triggers)));

    $triggerBoxes = '';
    foreach (Item::WEAR_TRIGGERS as $key) {
        $triggerBoxes .= '<label class="mr-3"><input type="checkbox" data-fills name="wear_triggers[]" value="' . $key . '" '
            . checked(in_array($key, $triggers, true)) . '> ' . ITEM_WEAR_TRIGGER_LABELS[$key] . '</label> ';
    }

    $flagBoxes = '';
    foreach (Item::FLAG_KEYS as $col) {
        $flagBoxes .= '<label class="d-block"><input type="checkbox" name="' . $col . '" '
            . checked(!empty($row->$col)) . '> ' . ITEM_FLAG_LABELS[$col] . '</label>';
    }
    foreach (ITEM_SPECIAL_FLAG_LABELS as $col => $label) {
        $flagBoxes .= '<label class="d-block"><input type="checkbox" name="' . $col . '" value="1" '
            . checked(!empty($row->$col)) . '> ' . $label . '</label>';
    }

    $caracInputs = '';
    foreach (\App\Enum\Caracs::KEYS as $k) {
        $caracInputs .= '<div class="col-3 form-group"><label>' . strtoupper($k) . '</label>'
            . '<input type="number" class="form-control form-control-sm" name="' . $k . '" value="' . (int) ($row->$k ?? 0) . '"></div>';
    }

    $specialLabels = [
        'esquive' => 'Esquive', 'pr' => 'PR', 'pf' => 'PF', 'malus' => 'Malus',
        'fixedF' => 'F fixée', 'mDamage' => 'Dégâts magiques',
        'demolition' => 'Démolition', 'lootChance' => 'Chance de loot (%)',
        'grow_rate' => 'Repousse (1 chance sur n)', 'xp' => 'XP',
    ];
    $specialInputs = '';
    $specialNumberKeys = array_diff(Item::SPECIAL_KEYS, array_keys(ITEM_SPECIAL_FLAG_LABELS));
    foreach ($specialNumberKeys as $col) {
        $value = (string) (int) ($row->$col ?? 0);
        $extra = '';
        $help = '';
        // Loot chance: empty = the default rule, 0 = never drops.
        if ($col === 'lootChance') {
            $value = $row->$col === null ? '' : (string) (int) $row->$col;
            $default = (new \App\Service\LootRulesService())->get(\App\Service\LootRulesService::DEFAULT_CHANCE);
            $extra = ' min="0" placeholder="' . $default . ' (défaut)"';
            $help = '<small class="form-text">Vide : chance par défaut (' . $default . ' %). 0 : jamais.'
                . ' Ne vaut que pour les joueurs et les coffres : voir <a href="/admin/index.php">Butin à la mort</a>.</small>';
        }
        $specialInputs .= '<div class="col-4 form-group"><label>' . $specialLabels[$col] . '</label>'
            . '<input type="number" class="form-control form-control-sm" name="' . $col . '" value="' . $value . '"' . $extra . '>'
            . $help . '</div>';
    }

    $munitions = !empty($row->munitions) ? implode(', ', (array) json_decode((string) $row->munitions, true)) : '';

    /* Effets de consommation : la clé `effet` d'extra, éclatée en deux
     * sélecteurs (appliqués / retirés, le préfixe « - » historique) —
     * le textarea Extra n'affiche plus cette clé, elle se recompose à
     * l'enregistrement. */
    $extraJson = json_decode((string) ($row->extra ?? ''));
    $consumeEffects = (is_object($extraJson) && !empty($extraJson->effet)) ? array_map('strval', (array) $extraJson->effet) : [];
    /* Durations live in a parallel map keyed by effect name: `effet` keeps
       its historical shape, so a reader that ignores durations still works. */
    $consumeDurations = (is_object($extraJson) && !empty($extraJson->effetDuree))
        ? (array) $extraJson->effetDuree : [];
    $consumeValues = (is_object($extraJson) && !empty($extraJson->effetIntensite))
        ? (array) $extraJson->effetIntensite : [];
    $consumeDegressive = (is_object($extraJson) && !empty($extraJson->effetDegressif))
        ? (array) $extraJson->effetDegressif : [];
    $effectsApplied = array_values(array_map(
        static fn (string $e): array => [
            'name' => $e,
            'duration' => array_key_exists($e, $consumeDurations) ? (int) $consumeDurations[$e] : null,
            'value' => array_key_exists($e, $consumeValues) ? (int) $consumeValues[$e] : null,
            'degressive' => (bool) ($consumeDegressive[$e] ?? false),
            'extra' => [],
        ],
        array_filter($consumeEffects, static fn (string $e): bool => !str_starts_with($e, '-'))
    ));
    $effectsRemoved = array_values(array_map(
        static fn (string $e): string => substr($e, 1),
        array_filter($consumeEffects, static fn (string $e): bool => str_starts_with($e, '-'))
    ));

    // Weapon strike effects: one row each in item_effects.
    $strikeEffects = (new \App\Service\ItemEffectService())->listForItems([(int) $row->id]);
    /* Graine : growTo (pousses possibles, table cible, 1 chance sur N par
     * jour — cron daily 20_grow_crops) et growZMin, éclatés en champs
     * dédiés — même contrat que les effets : le textarea Extra n'affiche
     * plus ces clés, elles se recomposent à l'enregistrement. */
    $growTo = (is_object($extraJson) && !empty($extraJson->growTo)) ? array_values((array) $extraJson->growTo) : [];
    $growZMin = (is_object($extraJson) && isset($extraJson->growZMin)) ? (int) $extraJson->growZMin : null;
    if (is_object($extraJson)) {
        unset($extraJson->effet, $extraJson->growTo, $extraJson->growZMin);
    }
    $extraDisplay = (is_object($extraJson) && get_object_vars($extraJson) !== [])
        ? json_encode($extraJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        : (is_object($extraJson) || $extraJson === null ? '' : (string) $row->extra);

    // Toutes les représentations visuelles de l'objet, manquantes incluses —
    // dont l'image « brisé » des structures de carte (bascule à mi-PV,
    // destroy.php). Chaque emplacement s'importe ici même : l'image
    // téléversée est convertie au format attendu (webp/png), le nom de
    // fichier découle du nom technique. Les formulaires d'upload vivent
    // HORS du formulaire d'édition (attribut form — pas d'imbrication).
    $imagesPanel = '';
    $imageUploadForms = '';
    $imageSlots = [
        'item' => ['img/items/' . $row->name . '.webp', 'Objet'],
        'mini' => ['img/items/' . $row->name . '_mini.webp', 'Vignette'],
        'wall' => ['img/walls/' . $row->name . '.png', 'Sur la carte'],
    ];
    $itemType = \App\Factory\EntityManagerFactory::getEntityManager()
        ->getRepository(\App\Entity\Item::class)->findOneBy(['name' => $row->name]);
    foreach ($itemType === null ? [] : \App\Service\RaceImageService::stateVariantsOf($itemType) as $suffix => $stateLabel) {
        $imageSlots['wall' . $suffix] = ['img/walls/' . $row->name . $suffix . '.png', 'Sur la carte — ' . mb_strtolower($stateLabel)];
    }
    foreach ($imageSlots as $slot => [$path, $label]) {
        $exists = is_file($_SERVER['DOCUMENT_ROOT'] . '/' . $path);
        $formId = 'item-img-' . $slot;
        // Pas de .d-inline-block dans admin.css : les emplacements sont
        // des enfants d'un conteneur flex (ci-dessous), sinon ils
        // s'empilent en colonne au lieu d'occuper la largeur.
        $imagesPanel .= '<div class="text-center" style="width:130px;">'
            . ($exists
                ? '<img src="/' . e($path) . '?t=' . filemtime($_SERVER['DOCUMENT_ROOT'] . '/' . $path) . '" style="max-width:100px;max-height:80px;" alt="">'
                : '<div style="width:100px;height:80px;display:inline-flex;align-items:center;justify-content:center;'
                  . 'border:1px dashed #bbb;color:#999;font-size:11px;margin:auto;">manquante</div>')
            . '<div><small>' . $label . ($exists ? '' : ' <span class="text-muted">(absente : image par défaut)</span>') . '</small></div>'
            . '<input type="file" form="' . $formId . '" name="image_file" required'
            . ' accept=".png,.jpg,.jpeg,.webp,.gif" style="width:120px;font-size:10px;">'
            . '<button type="submit" form="' . $formId . '" class="btn btn-sm btn-outline-primary mt-1">Importer</button>'
            . '</div>';
        $imageUploadForms .= '<form id="' . $formId . '" method="post" enctype="multipart/form-data"'
            . ' action="/admin/items-save.php?action=upload-image">'
            . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
            . '<input type="hidden" name="id" value="' . (int) $row->id . '">'
            . '<input type="hidden" name="slot" value="' . e($slot) . '">'
            . '</form>';
    }
    $imagesPanel = '<div class="card mb-3"><div class="card-header">Images</div>'
        . '<div class="card-body py-2">'
        . '<div class="d-flex flex-wrap align-items-start gap-2">' . $imagesPanel . '</div>'
        . '<div><small class="text-muted">L\'image importée est convertie au format de l\'emplacement'
        . ' (webp objet/vignette, png carte) sans redimensionnement.</small></div>'
        . '</div></div>';

    // Création : pas encore de ligne en base — champ nom éditable,
    // POST vers action=create, pas de panneau d'images (elles portent le nom).
    $isNew = (int) $row->id === 0;
    $labelField = formField('Nom affiché',
        formInput('label', (string) ($row->label ?? ''), 'maxlength="100" placeholder="ex : Hache de guerre"'),
        'form-group', 'Nom vu par les joueurs. Vide : le nom technique, avec une majuscule.');
    $nameField = $isNew
        ? formField('Nom technique',
            formInput('new_name', '', 'required maxlength="255" pattern="[a-z0-9_/-]+" placeholder="ex : hache_de_guerre"'),
            'form-group',
            'Minuscules, chiffres, _ / - ; sert de clé pour les images (img/items/{nom}_mini.webp) et les bundles.')
        : '<input type="hidden" name="id" value="' . (int) $row->id . '">';

    /* Type : un sélecteur fermé — les gestes du jeu ne connaissent que
     * ces valeurs, la saisie libre produisait des types morts. Les
     * valeurs héritées encore en base (matiere, monnaie…) restent
     * choisissables ; une valeur inconnue survivrait via la sentinelle ⚠
     * de renderSelectOptions. Le choix pilote aussi les sections liées
     * (Usure / À la consommation / Graine) via data-for-type. */
    $typeValue = (string) ($row->type ?? '');
    $typeOptions = [
        'equipement' => 'Équipement',
        'instrument' => 'Instrument',
        'consommable' => 'Consommable',
        Item::TYPE_CONSTRUCTIBLE => 'Constructible',
        'graine' => 'Graine',
        Item::TYPE_QUETE => 'Objet de quête',
    ];
    $typesInDb = (new \Classes\Db())->exe("SELECT DISTINCT type FROM items WHERE type != '' ORDER BY type");
    while ($typeRow = $typesInDb->fetch_object()) {
        $typeOptions[$typeRow->type] ??= $typeRow->type;
    }

    $subtypeValue = (string) ($row->subtype ?? '');
    $subtypeOptions = (new \App\Action\Schema\OptionCatalog())->itemSubtypes();

    $identite = formField('Description', formTextarea('text', (string) ($row->text ?? ''), 5),
            'form-group', 'Texte montré au joueur (aperçu d\'inventaire, marchand).')
        . formField('Prix', formInput('price', (string) (int) ($row->price ?? 1), 'type="number" min="0"'),
            'form-group', 'Prix de référence du marchand et des contrats.')
        . formField('Type',
            formSelect('type', $typeOptions, $typeValue !== '' ? $typeValue : null,
                '— sans usage direct (matériau…)',
                'class="form-control" id="item-type-select"'),
            'form-group',
            'Définit l\'action « Utiliser » : un <b>équipement</b> s\'équipe (1 Ae),'
            . ' un <b>consommable</b> se consomme (1 Ac),'
            . ' un <b>constructible</b> se construit sur la carte,'
            . ' une <b>graine</b> germe une fois posée au sol,'
            . ' un <b>objet de quête</b> (carte, clef, relique…) n\'a aucune mécanique.'
            . ' Le choix ouvre la section correspondante ci-contre.')
        . formField('Emplacement',
            formSelect('emplacement',
                array_combine(ITEM_EMPLACEMENT_FORMAT, ITEM_EMPLACEMENT_FORMAT),
                ((string) ($row->emplacement ?? '')) !== '' ? (string) $row->emplacement : null,
                '— aucun —'),
            'form-group',
            'Emplacement d\'équipement ; tout objet avec un emplacement est équipable, quel que soit son type.')
        . formField('Sous-type',
            formSelect('subtype', $subtypeOptions, $subtypeValue !== '' ? $subtypeValue : null, '— aucun —'),
            'form-group',
            ($subtypeValue !== '' && !isset($subtypeOptions[$subtypeValue])
                ? '<span class="text-danger">⚠ « ' . e($subtypeValue) . ' » n\'est lu par aucune règle :'
                    . ' une arme ainsi rangée ne remplit aucune condition de type d\'arme.'
                    . ' Choisir une valeur de la liste, ou « aucun ».</span><br>'
                : '')
            . 'Type d\'arme pour le combat, ou couche posée au sol (routes).')
        . formField('Race (objet racial)', formSelect('race', character_race_choices(), (string) ($row->race ?? ''), '— commun —'),
            'form-group', 'Colore le nom de l\'objet à la couleur de la race.');

    $flags = $flagBoxes
        . formField('Sort lié', item_spell_select('spell', (string) $row->spell),
            'form-group mt-2',
            'Objet à sort intégré : une fois équipé, il donne ce sort, hors plafond'
            . ' de compétences et sans occuper de place. Le sort'
            . ' disparaît quand l\'objet est retiré.')
        . formField('Exotique (race)', formSelect('exotique', character_race_choices(), (string) $row->exotique, '— toutes —'),
            'form-group', 'Seule cette race peut équiper l\'objet.');

    $usure = '<p class="text-muted small mb-2">Frapper, encaisser et mourir usent'
        . ' l\'équipement <b>par défaut</b> : rien à cocher ici pour que cela marche. Les cases'
        . ' ci-dessous ne concernent que l\'usure <b>par tour</b>, celle des bottes et des outils.</p>'
        . formField('Rôle au combat',
            formSelect('wear_profile', ITEM_WEAR_PROFILE_LABELS, (string) ($row->wear_profile ?? ''), null, 'data-fills'),
            'form-group',
            'Rôle de l\'objet en combat. Sur « d\'après l\'emplacement » : main1 et deux-mains sont des armes, munitions et anneaux ne s\'usent pas au combat, le reste est une protection.')
        . '<div class="form-group">' . $triggerBoxes . '</div>'
        . formField('Fragilité',
            formInput('wear_rate', (string) max(1, (int) $row->wear_rate), 'type="number" min="1"'),
            'form-group', 'Durabilité perdue par point d\'usure reçu : 1 = ordinaire, 3 = trois fois plus fragile. Pour qu\'un objet ne s\'use pas, utiliser le rôle au combat, pas ce champ.')
        . formField('Durabilité max (vie de l\'objet)',
            formInput('durability_max', (string) (int) ($row->durability_max ?? 100), 'type="number" min="1"'),
            'form-group', 'Durabilité de départ des exemplaires individualisés ; les exemplaires existants conservent la leur.');

    /* Its own section, not a line lost in the folded wear block: a
     * chest wears nothing, so « Usure » stays shut and hid the field. */
    $contenant = formField('Contenance (lignes)',
        formInput('capacity', $row->capacity === null ? '' : (string) (int) $row->capacity, 'type="number" min="0"'),
        'form-group', 'Nombre de lignes de contenu (une pile d\'un objet = une ligne, un exemplaire = une ligne). Vide = illimité (valeur des objets qui ne sont pas des contenants).')
        . formField('Bâtiment requis pour le construire',
            formSelect('requires_building', building_type_names(), (string) ($row->requires_building ?? ''), '— aucun —'),
            'form-group', 'Ce bâtiment doit être achevé sur le plan pour que l\'objet s\'y construise (la banque pour les coffres).');

    $caracsCol = '<p class="text-muted small mb-2">Double lecture selon le type :'
        . ' sur un <b>équipement</b>, modificateurs du porteur tant que l\'objet est porté ;'
        . ' sur un <b>consommable</b>, quantités rendues à la consommation (PV, PM, MVT, A, AE, AC).'
        . ' Sans effet sur un objet <b>posé</b> (coffre) : sa vie est la durabilité max, le reste est à zéro.</p>'
        . '<div class="row">' . $caracInputs . '</div>';

    $speciaux = '<p class="text-muted small mb-2">Modificateurs du porteur — sur un consommable,'
        . ' PR / PF / Malus s\'appliquent aussi à la consommation.</p>'
        . '<div class="row">' . $specialInputs . '</div>'
        . formField('Munitions (noms, séparés par des virgules)', formInput('munitions', $munitions),
            'form-group', 'Arme de tir : les objets-munitions qu\'elle accepte.');

    $consommation = formField('Effets appliqués',
            item_effect_duration_rows('effets_appliques', $effectsApplied, 'Effet appliqué au consommateur'),
            'form-group',
            'Appliqués à la consommation (potion de poison, de régénération…).')
        . item_effect_multiselect('effets_retires', $effectsRemoved, 'Effets retirés',
            'Retirés à la consommation (antidote…). Catalogue : admin → Effets.');

    $graine = '<p class="text-muted small mb-2">Objet de type <b>graine</b> posé seul au sol :'
        . ' chaque jour, une pousse est tirée au hasard parmi les lignes ci-dessous, puis germe avec'
        . ' 1 chance sur N ; la graine disparaît alors. Ligne au nom vidé = supprimée ;'
        . ' la ligne vierge sert à en ajouter une.</p>'
        . items_grow_rows($growTo)
        . formField('Z minimum de pousse',
            formInput('grow_z_min', $growZMin === null ? '' : (string) $growZMin, 'type="number"'),
            'form-group', 'La graine ne germe qu\'à partir de ce niveau Z — vide : partout.');

    $jsonAvance = formField('Effets d\'arme au coup porté',
            item_strike_effect_rows($strikeEffects),
            'form-group',
            'Arme équipée : chaque ligne indique quand l\'effet est posé (coup réussi ou raté) et sur qui (le porteur ou la cible).')
        . formField('Interdictions (JSON)', formTextarea('forbid', (string) ($row->forbid ?? ''), 2),
            'form-group', '<code>{"market":1}</code> : invendable au marché et aux contrats (ex : l\'or).')
        . formField('Autres données (JSON)', formTextarea('extra', $extraDisplay, 2),
            'form-group',
            'Clés historiques diverses, conservées telles quelles. Les effets de'
            . ' consommation s\'éditent dans leur section, plus dans cette zone.');

    /* Digests des sections : ce que chaque volet configure, lisible sans
     * l'ouvrir — seuls les volets qui portent quelque chose (ou que le
     * type de l'objet appelle) démarrent dépliés. */
    $emplacementValue = (string) ($row->emplacement ?? '');
    $flagCount = count(array_filter([...Item::FLAG_KEYS, ...array_keys(ITEM_SPECIAL_FLAG_LABELS)], static fn (string $c): bool => !empty($row->$c)));
    $magie = array_filter([(string) $row->spell, (string) $row->exotique]);
    $wearRate = (int) $row->wear_rate;
    $wearProfile = (string) ($row->wear_profile ?? '');
    $caracsCount = count(array_filter(\App\Enum\Caracs::KEYS, static fn (string $k): bool => (int) ($row->$k ?? 0) !== 0));
    $specialCount = count(array_filter($specialNumberKeys, static fn (string $k): bool => (int) ($row->$k ?? 0) !== 0));
    $munitionsCount = $munitions === '' ? 0 : count(explode(',', $munitions));
    $jsonSet = array_keys(array_filter([
        'add_effects' => trim((string) ($row->add_effects ?? '')) !== '',
        'forbid' => trim((string) ($row->forbid ?? '')) !== '',
        'extra' => $extraDisplay !== '',
    ]));

    $flagsDigestParts = array_filter([
        $flagCount > 0 ? $flagCount . ' actif' . ($flagCount > 1 ? 's' : '') : '',
        implode(' · ', array_map('e', $magie)),
    ]);
    $speciauxDigestParts = array_filter([
        $specialCount > 0 ? $specialCount . ' modificateur' . ($specialCount > 1 ? 's' : '') : '',
        $munitionsCount > 0 ? $munitionsCount . ' munition' . ($munitionsCount > 1 ? 's' : '') : '',
    ]);
    $consoDigestParts = array_filter([
        $effectsApplied !== [] ? count($effectsApplied) . ' appliqué' . (count($effectsApplied) > 1 ? 's' : '') : '',
        $effectsRemoved !== [] ? count($effectsRemoved) . ' retiré' . (count($effectsRemoved) > 1 ? 's' : '') : '',
    ]);

    $repairRecipes = !empty($row->lockable) ? (new \App\Service\TypeRepairService())->recipesOf((string) $row->name) : [];

    $bonuses = \App\Enum\InstrumentBonus::forItem($row);
    $instrumentFields = '';
    foreach (\App\Enum\InstrumentBonus::cases() as $option) {
        $instrumentFields .= '<label class="d-block"><input type="checkbox" name="instrument_bonus[]" value="'
            . e($option->value) . '"' . (in_array($option, $bonuses, true) ? ' checked' : '')
            . ' data-fills> ' . e($option->label()) . '</label>';
    }

    $sections = items_edit_section('Identité',
            e(trim($typeValue . ($emplacementValue !== '' ? ' · ' . $emplacementValue : ''))) ?: 'type non renseigné',
            true, $identite)
        . items_edit_section('Flags &amp; magie',
            $flagsDigestParts !== [] ? implode(' · ', $flagsDigestParts) : '—',
            $flagCount > 0 || $magie !== [], $flags)
        . items_edit_section('Bonus de chant divin', '',
            $typeValue === 'instrument', $instrumentFields, 'instrument')
        . items_edit_section('Usure',
            items_wear_digest($wearProfile, $wearRate, $triggers, (int) ($row->durability_max ?? 100)),
            $wearRate > 1 || $triggers !== [] || $wearProfile !== '', $usure, 'equipement',
            ($wearRate > 1 || $triggers !== [] || $wearProfile !== '') && $typeValue !== 'equipement')
        . items_edit_section('Contenant <small class="text-muted">(coffres)</small>',
            $row->capacity !== null ? (int) $row->capacity . ' lignes' : 'sans limite',
            $row->capacity !== null, $contenant)
        /* Placed storage mends like a building type, by the item's name. */
        . (!empty($row->lockable)
            ? items_edit_section('Réparation <small class="text-muted">(posé)</small>',
                $repairRecipes !== []
                    ? implode(' · ', array_map(static fn (string $mode): string => \App\Service\TypeRepairService::MODES[$mode], array_keys($repairRecipes)))
                    : 'ne se répare pas',
                false, \App\View\Admin\RepairRecipeFields::render($repairRecipes))
            : '')
        . items_edit_section('Caractéristiques',
            $caracsCount > 0 ? $caracsCount . ' modificateur' . ($caracsCount > 1 ? 's' : '') : '—',
            $caracsCount > 0, $caracsCol)
        . items_edit_section('Spéciaux &amp; munitions',
            $speciauxDigestParts !== [] ? implode(' · ', $speciauxDigestParts) : '—',
            $specialCount > 0 || $munitionsCount > 0, $speciaux)
        . items_edit_section('À la consommation',
            $consoDigestParts !== [] ? implode(' · ', $consoDigestParts) : '—',
            $effectsApplied !== [] || $effectsRemoved !== [] || $typeValue === 'consommable', $consommation, 'consommable',
            ($effectsApplied !== [] || $effectsRemoved !== []) && $typeValue !== 'consommable')
        . items_edit_section('Graine <small class="text-muted">(pousse quotidienne)</small>',
            $growTo !== [] ? count($growTo) . ' pousse' . (count($growTo) > 1 ? 's' : '') : '—',
            $growTo !== [] || $growZMin !== null || $typeValue === 'graine', $graine, 'graine',
            ($growTo !== [] || $growZMin !== null) && $typeValue !== 'graine')
        . items_edit_section('JSON avancé',
            $jsonSet !== [] ? implode(', ', $jsonSet) : '—',
            $jsonSet !== [], $jsonAvance);

    $sectionStyles = '<style>
        .item-sections { display: grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap: 10px; align-items: start; margin-bottom: 14px; }
        .item-section { border: 1px solid var(--rule); border-radius: var(--r-lg); background: var(--paper); }
        .item-section > summary { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; padding: 9px 12px; cursor: pointer; list-style: none; }
        .item-section > summary::-webkit-details-marker { display: none; }
        .item-section-title { font-weight: 600; color: var(--ink); white-space: nowrap; }
        .item-section-title::before { content: "▸ "; color: var(--mute); font-size: 11px; }
        .item-section[open] > summary .item-section-title::before { content: "▾ "; }
        .item-section-digest { color: var(--mute); font-size: 12px; text-align: right; }
        .item-section-body { padding: 8px 12px 12px; border-top: 1px solid var(--rule); }
        .item-section--off > summary { opacity: 0.55; }
    </style>';

    /* Le sélecteur Type pilote les sections liées (data-for-type) : au
     * changement, la section du type choisi s'ouvre ; une section liée
     * VIDE et hors type se replie et s'estompe ; une section liée
     * RENSEIGNÉE et hors type reste dépliée avec le badge « hors type »
     * (même convention que les warnings des plans) — une incohérence se
     * montre, ne se cache pas. Au chargement, seuls estompage et badge
     * s'appliquent, l'état ouvert/replié initial vient du serveur. */
    $sectionScript = '<script>
        (function () {
            var select = document.getElementById("item-type-select");
            if (!select) { return; }

            /* What a section HOLDS is read from its own controls, marked
               data-fills — not from the server snapshot, which only knows
               the state at page load. Both halves of the warning are then
               live: tick a wear trigger and the section counts as filled at
               once, clear it and the badge goes, saved or not. */
            function filledNow(section) {
                return Array.prototype.some.call(
                    section.querySelectorAll("[data-fills]"),
                    function (el) {
                        if (el.disabled) { return false; }
                        if (el.type === "checkbox" || el.type === "radio") { return el.checked; }
                        if (el.multiple) { return el.selectedOptions.length > 0; }
                        var v = (el.value || "").trim();
                        if (v === "") { return false; }
                        /* On a number, zero is how this form spells "unset"
                           (0 ligne de contenance = pas un contenant). */
                        return el.type === "number" ? Number(v) !== 0 : true;
                    }
                );
            }

            var slot = select.form.elements.namedItem("emplacement");
            var previousSlot = slot.value === "instrument" ? "" : slot.value;
            function apply(fold) {
                if (select.value === "instrument" && !slot.disabled) {
                    if (slot.value !== "instrument") { previousSlot = slot.value; }
                    slot.value = "instrument";
                    slot.disabled = true;
                } else if (select.value !== "instrument" && slot.disabled) {
                    slot.disabled = false;
                    slot.value = previousSlot;
                }
                select.form.querySelectorAll(".item-section[data-for-type=instrument] input").forEach(function (checkbox) {
                    checkbox.disabled = select.value !== "instrument";
                });
                document.querySelectorAll(".item-section[data-for-type]").forEach(function (section) {
                    var match = section.dataset.forType === select.value;
                    var filled = filledNow(section);
                    section.classList.toggle("item-section--off", !match && !filled);
                    var warn = section.querySelector(".item-section-warn");
                    if (warn) { warn.hidden = match || !filled; }
                    if (fold) { section.open = match || filled; }
                });
            }

            select.addEventListener("change", function () { apply(true); });
            /* Editing inside a section re-reads it, without folding anything
               under the cursor. */
            document.addEventListener("input", function (e) {
                if (e.target.closest && e.target.closest(".item-section[data-for-type]")) { apply(false); }
            });
            document.addEventListener("change", function (e) {
                if (e.target !== select && e.target.closest && e.target.closest(".item-section[data-for-type]")) { apply(false); }
            });
            apply(false);
        })();
    </script>';

    $body = $sectionStyles
        . '<form method="post" action="/admin/items-save.php?action=' . ($isNew ? 'create' : 'update') . '">'
        . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
        . $nameField
        . $labelField
        . ($isNew ? '' : $imagesPanel)
        . '<div class="item-sections">' . $sections . '</div>'
        . '<button class="btn btn-primary" type="submit">Enregistrer</button>'
        . '</form>'
        . ($isNew ? '' : $imageUploadForms)
        . $sectionScript;

    return $body;
}

/* -------------------------------------------------------------------------
 * Route
 * ---------------------------------------------------------------------- */
$csrfToken = (new CsrfProtectionService())->generateToken();
$action = $_GET['action'] ?? 'list';

if ($action === 'new') {
    $blank = (object) array_fill_keys(array_merge(
        ['name', 'spell', 'exotique', 'wear_triggers', 'wear_profile', 'munitions'],
        \App\Service\ItemStatsSeeder::STRING_KEYS,
        Item::JSON_COLUMNS
    ), '');
    foreach (array_merge(
        ['id', 'wear_rate', 'price', 'stats_in_db'],
        Item::FLAG_KEYS,
        Item::SPECIAL_KEYS,
        \App\Enum\Caracs::KEYS
    ) as $k) {
        $blank->$k = 0;
    }
    $blank->is_bankable = 1;
    $blank->price = 1;
    $blank->wear_rate = 1;
    $blank->durability_max = 100;
    $blank->capacity = null;
    $blank->lootChance = null;
    $title = 'Nouvel objet';
    $options = ['back' => ['/admin/items.php', 'Objets']];
    $content = items_render_edit($blank, $csrfToken);
} elseif ($action === 'edit') {
    $id = (int) ($_GET['id'] ?? 0);
    $res = (new \Classes\Db())->exe('SELECT * FROM items WHERE id = ?', $id);
    $row = $res->num_rows ? $res->fetch_object() : null;
    if ($row === null) {
        setFlash('warning', 'Objet introuvable.');
        redirectTo('/admin/items.php');
    }
    $title = e(ucfirst($row->name)) . ' <code>#' . (int) $row->id . '</code>';
    $options = ['back' => ['/admin/items.php', 'Objets']];
    $content = items_render_edit($row, $csrfToken);
} else {
    $title = 'Objets';
    $options = ['actions' => '<a class="btn btn-primary" href="/admin/items.php?action=new">Nouvel objet</a>'
        . '<a class="btn btn-outline-secondary" href="/admin/action-export.php?type=item">Exporter tout (JSON)</a>'
        . '<a class="btn btn-outline-secondary" href="/admin/action-import.php">Importer</a>'];
    $content = items_render_list(items_catalog(), $csrfToken);
}

echo admin_layout($title, $content, $options);
