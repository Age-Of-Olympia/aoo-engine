<?php
/**
 * Effect catalog management (admin dashboard → Effets).
 *
 * Two views, routed on ?action:
 *   - list (default): the whole catalog with icon, flags and modifiers.
 *   - edit / new    : one form for everything an effect defines — identity
 *                     (label, description, icône), comportement (caché,
 *                     buff/debuff de carac, contrôle élémentaire), marqueur
 *                     de carte.
 *
 * Effects were migrated from the EFFECTS_* / ELE_* constants
 * to the DB (Version20260719120000_EffectsFromConstants); this page is the
 * editing surface that replaces hand-editing config/constants.php. Delete is
 * guarded: refused while any character still carries the effect
 * (players_effects rows).
 *
 * All mutations POST to effects-save.php (CSRF-validated, PRG). This page only
 * renders. Access enforced by layout.php via AdminMenuAccessService.
 */

require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Entity\Effect;
use App\Service\Action\IconCatalog;
use App\Service\CsrfProtectionService;
use App\Service\EffectService;
use App\View\Action\IconFieldView;

function effect_flag_badges(Effect $effect): string
{
    $badges = [];
    if ($effect->isHidden()) {
        $badges[] = '<span class="badge badge-secondary" title="Effet temporaire : retiré au nouveau tour ou à l\'usage, jamais affiché sur les fiches">Caché</span>';
    }

    return implode(' ', $badges);
}

/** Colonne « Modificateurs » : caracs, combat, tour et annulations, compacts. */
function effect_modifiers(Effect $effect): string
{
    $parts = [];
    // Values at intensity 1, the usual case; the action's « Intensité » multiplies them.
    foreach ($effect->getLossMods() as $carac => $n) {
        $parts[] = '<span class="' . ($n > 0 ? 'text-success' : 'text-danger') . '">'
            . ($n > 0 ? '+' : '−') . abs($n) . ' ' . e(strtoupper((string) $carac)) . ($n > 0 ? ' gagnés' : ' perdus') . '</span>';
    }
    foreach ($effect->getCaracMods() as $carac => $sign) {
        $max = in_array($carac, Effect::SPENDABLE, true) ? ' max' : '';
        $parts[] = '<span class="' . ($sign > 0 ? 'text-success' : 'text-danger') . '">'
            . ($sign > 0 ? '+' : '−') . abs($sign) . ' ' . e(strtoupper((string) $carac) . $max) . '</span>';
    }

    foreach ([
        'getRollAttackMod' => 'jet att.', 'getRollDefenseMod' => 'jet déf.',
        'getDamageDealtMod' => 'dégâts', 'getDamageTakenMod' => 'dégâts subis',
        'getPushAttackMod' => 'poussée', 'getPushDefenseMod' => 'poussée déf.',
    ] as $getter => $short) {
        $mod = $effect->{$getter}();
        if ($mod !== 0) {
            $parts[] = '<span class="' . ($mod > 0 ? 'text-success' : 'text-danger') . '">'
                . ($mod > 0 ? '+' : '−') . 'valeur ' . e($short) . '</span>';
        }
    }
    if ($effect->getDamageTakenFactor() != 1.0) {
        $parts[] = '×' . e((string) $effect->getDamageTakenFactor()) . ' dégâts subis';
    }
    if ($effect->getBlockRecovery() !== '') {
        $parts[] = 'bloque récup ' . e(strtoupper($effect->getBlockRecovery()));
    }
    if ($effect->isTurnRegen()) {
        $parts[] = 'régén +RM';
    }
    if ($effect->isTurnMvtMalus()) {
        $parts[] = '−valeur Mvt au tour';
    }
    if ($effect->getTurnLossCarac() !== '') {
        $parts[] = '−valeur ' . strtoupper($effect->getTurnLossCarac()) . ' au tour';
    }
    if ($effect->getDodgeScope() !== '') {
        $scopes = ['any' => 'tout', 'physical' => 'mêlée', 'distance' => 'tirs', 'spell' => 'sorts'];
        $parts[] = 'posture (' . ($scopes[$effect->getDodgeScope()] ?? $effect->getDodgeScope()) . ')';
    }
    if ($effect->grantsFlight()) {
        $parts[] = 'vol';
    }
    if ($effect->isCostMultiplier()) {
        $parts[] = '× coûts';
    }
    if ($effect->blocksTrading()) {
        $parts[] = 'bloque échanges';
    }
    if ($effect->getControlNames() !== []) {
        $parts[] = 'annule <code>' . implode('</code>, <code>', array_map('e', $effect->getControlNames())) . '</code>';
    }

    return $parts === [] ? '<span class="text-muted">—</span>' : implode(' · ', $parts);
}

/**
 * @param Effect[] $effects
 */
function effect_render_list(array $effects): string
{
    $effectService = new EffectService();
    $carriersByEffect = $effectService->countCarriersByEffectName();

    $rows = [];
    foreach ($effects as $effect) {
        $carriers = $carriersByEffect[$effect->getName()] ?? 0;
        $rows[] = '<tr>'
            . '<td><span class="ra ' . e($effect->getIcon()) . '"'
            . ' title="' . e($effect->getIcon()) . '"></span></td>'
            . '<td><code>' . e($effect->getName()) . '</code></td>'
            . '<td>' . e($effect->getLabel()) . '</td>'
            . '<td>' . effect_flag_badges($effect) . '</td>'
            . '<td>' . effect_modifiers($effect) . '</td>'
            . '<td>' . ($carriers > 0 ? '<strong>' . $carriers . '</strong>' : '<span class="text-muted">—</span>') . '</td>'
            . '<td><a class="btn btn-sm btn-outline-primary" href="/admin/effects.php?action=edit&amp;name='
            . e(urlencode($effect->getName())) . '">Éditer</a> '
            . '<a class="btn btn-sm btn-outline-secondary" title="Exporter cet effet (bundle JSON)"'
            . ' href="/admin/action-export.php?type=effect&amp;id=' . (int) $effect->getId() . '">JSON</a></td>'
            . '</tr>';
    }

    return renderTable(
            ['', 'Code', 'Nom', 'Statut', 'Modificateurs',
             ['Porteurs', 'title="Personnages portant actuellement cet effet"'], ''],
            $rows,
            'class="table table-striped table-sm" data-admin-list data-page-size="30"'
        );
}

/* Le wiki des effets vit désormais au registre commun :
 * App\Service\Wiki\EffectWikiRenderer (admin → Wiki, onglet Effets). */

/**
 * <select> d'un modificateur de combat (−1 / 0 / +1) : la contribution
 * est multipliée par la valeur portée de l'effet.
 */
function effect_mod_select(string $fieldName, string $label, int $current, string $hint = ''): string
{
    return '<div class="form-group col-md-2 col-4"><label title="' . e($hint) . '">' . e($label) . '</label>'
        . formSelect($fieldName, ['-1' => '−1 × valeur', '0' => '—', '1' => '+1 × valeur'], (string) $current)
        . '</div>';
}

/**
 * Grille des caracs : un nombre signé par carac (0 = pas touchée), × l'intensité
 * posée par l'action. Une carac à réserve (PV, PM, A, Mvt) a en plus un mode :
 * « max » déplace le plafond le temps de l'effet, « perte » retire le nombre
 * de la réserve à chaque application.
 *
 * @param array<string, int> $mods   entrées « max »
 * @param array<string, int> $losses entrées « perte »
 */
function effect_carac_mods_grid(array $mods, array $losses): string
{
    $cells = '';
    foreach (CARACS as $key => $short) {
        $spendable = in_array($key, Effect::SPENDABLE, true);
        $isLoss = $spendable && isset($losses[$key]) && !isset($mods[$key]);
        $value = $isLoss ? $losses[$key] : ($mods[$key] ?? 0);
        $cells .= '<div class="col-md-1 col-3 form-group">'
            . '<label title="' . e(CARACS_TXT[$key] ?? $short) . '">' . e($short) . '</label>'
            . formInput('carac_mods[' . $key . ']', (string) $value, 'type="number" step="1"')
            . ($spendable
                ? formSelect('carac_mode[' . $key . ']', ['max' => 'max', 'loss' => 'perte / gain'], $isLoss ? 'loss' : 'max', null,
                    'class="form-control form-control-sm mt-1" title="max : le maximum change pendant l\'effet ; perte / gain : la réserve perd (négatif) ou gagne (positif) la valeur à chaque application"')
                : '')
            . '</div>';
    }

    return '<div class="row">' . $cells . '</div>';
}

function effect_render_form(?Effect $effect, string $csrfToken): string
{
    $isEdit = $effect !== null;
    $action = $isEdit ? 'update' : 'create';

    $nameField = $isEdit
        ? formField('Code',
            '<input type="hidden" name="name" value="' . e($effect->getName()) . '">'
            . formInput('', $effect->getName(), 'disabled'),
            'form-group col-md-3',
            'Non modifiable : les personnages qui portent l\'effet et les actions qui le posent y sont rattachés.')
        : formField('Code',
            formInput('name', '', 'required pattern="[a-z][a-z0-9_]*" placeholder="ex: gel"'),
            'form-group col-md-3',
            'Minuscules, chiffres et _ uniquement ; non modifiable ensuite.');

    // Annulations : tout le catalogue de gameplay sauf soi-même —
    // multi-sélection, un effet peut en annuler plusieurs.
    $service = new EffectService();
    $currentControls = $isEdit ? $effect->getControlNames() : [];
    $controlOptions = '';
    foreach ($service->getEffectNames() as $name) {
        if (!$isEdit || $name !== $effect->getName()) {
            $controlOptions .= '<option value="' . e($name) . '"'
                . (in_array($name, $currentControls, true) ? ' selected' : '') . '>' . e($name) . '</option>';
        }
    }

    $identite = '<div class="row">'
        . $nameField
        . formField('Nom affiché', formInput('label', $isEdit ? $effect->getLabel() : '', 'required'), 'form-group col-md-3')
        . formField('Icône',
            /* Même sélecteur que le workbench des actions (grille
             * filtrable) — sans pastilles de couleur, l'effet n'a pas
             * de colonne couleur. Validation format côté save. */
            (new IconFieldView())->render(
                $isEdit ? $effect->getIcon() : EffectService::FALLBACK_ICON,
                'icon', null, 'icon_color', false
            ),
            'form-group col-md-3',
            'Icône affichée sur les fiches et le HUD.')
        . formField('Flags',
            '<div>'
            . formCheckbox('hidden', $isEdit && $effect->isHidden(), 'Caché',
                'class="mr-3" title="Effet temporaire (parade, leurre…) : retiré au nouveau tour ou à l\'usage, jamais affiché sur les fiches"')
            . formCheckbox('buildable_over', $isEdit && $effect->isBuildableOver(), 'Constructible par-dessus',
                'title="Posé au sol comme élément : n\'empêche ni construction ni aménagement de la case (sang, boue) — décoché, la case est bloquée (feu, lave, ronce…)"')
            . '</div>',
            'form-group col-md-3')
        . formField('Texte à l\'application',
            formInput('apply_text', $isEdit ? $effect->getApplyText() : '', 'maxlength="255" placeholder="{cible} prend feu"'),
            'form-group col-md-6',
            'Phrase affichée quand l\'effet est posé ; {cible}, {acteur} et {effet} sont remplacés.'
            . ' Vide : « L\'effet X est appliqué … à Y ».')
        . formField('Description', formTextarea('description', $isEdit ? $effect->getDescription() : ''),
            'form-group col-12', 'Texte de règles (wiki des effets).')
        . '</div>';

    $comportement = '<div class="row">'
        . formField('Caracs modifiées', effect_carac_mods_grid($isEdit ? $effect->getCaracMods() : [], $isEdit ? $effect->getLossMods() : []),
            'form-group col-12',
            'Pendant l\'effet, chaque carac est modifiée de ce nombre (E −1, F +2) ; 0 = inchangée.'
            . ' Pour PV, PM, A et Mvt, le mode « max » modifie le maximum ; le mode « perte / gain » retire (négatif) ou ajoute (positif) le nombre à la réserve à chaque application (feu : PV −10 en perte / gain).'
            . ' Une action peut appliquer l\'effet avec une intensité supérieure à 1 : les nombres sont alors multipliés.')
        . formField('Traces de pas (+tours)',
            formInput('mark_turns', (string) ($isEdit ? $effect->getMarkTurns() : 0), 'type="number" min="0" step="1"'),
            'form-group col-md-4',
            'Tours ajoutés à la durée des traces de pas du personnage sous l\'effet (boue : 1).')
        . formField('Dégâts de chute (%)',
            formInput('fall_damage_pct', (string) ($isEdit ? ($effect->getFallDamagePct() ?? '') : ''), 'type="number" min="0" step="1" placeholder="inchangés"'),
            'form-group col-md-4',
            'Dégâts des chutes du personnage sous l\'effet, en % des dégâts normaux (50 : moitié). Vide : inchangés.')
        . formField('Annule les effets',
            '<select name="controls[]" class="form-control" multiple size="6">' . $controlOptions . '</select>',
            'form-group col-md-4',
            'Appliquer cet effet retire chaque effet coché (l\'eau éteint le feu…) ; si la cible a déjà'
            . ' un effet qui annule celui-ci, les deux sont retirés. Ctrl+clic pour en choisir plusieurs.')
        . '</div>';

    $distanceExemptions = $isEdit ? $effect->getRemoveMalusDistance() : [];
    $distanceFields = '';
    foreach (['tir' => 'Tir', 'jet' => 'Arme de jet'] as $weaponType => $label) {
        $checkboxes = '';
        foreach (['touche' => 'Jet de touche', 'dmg' => 'Dégâts'] as $component => $componentLabel) {
            $checkboxes .= '<div>' . formCheckbox(
                'remove_malus_distance[' . $weaponType . '][' . $component . ']',
                in_array($component, $distanceExemptions[$weaponType] ?? [], true),
                $componentLabel
            ) . '</div>';
        }
        $distanceFields .= formField($label, $checkboxes, 'form-group col-md-3');
    }

    $combat = '<div class="row">'
        . effect_mod_select('roll_attack_mod', 'Jet d\'attaque', $isEdit ? $effect->getRollAttackMod() : 0, 'Ex-dextérité (+1) / maladresse (−1)')
        . effect_mod_select('roll_defense_mod', 'Jet de défense', $isEdit ? $effect->getRollDefenseMod() : 0, 'Ex-protection (+1) / vulnérabilité (−1)')
        . effect_mod_select('damage_dealt_mod', 'Dégâts infligés', $isEdit ? $effect->getDamageDealtMod() : 0, 'Ex-agressivité (+1) / faiblesse (−1)')
        . effect_mod_select('damage_taken_mod', 'Dégâts subis', $isEdit ? $effect->getDamageTakenMod() : 0, 'Ex-fragilité (+1) / armure (−1)')
        . effect_mod_select('push_attack_mod', 'Poussée (att.)', $isEdit ? $effect->getPushAttackMod() : 0, 'Ex-renforcement (+1)')
        . effect_mod_select('push_defense_mod', 'Poussée (déf.)', $isEdit ? $effect->getPushDefenseMod() : 0, 'Ex-stabilité (+1) / instabilité (−1)')
        . '</div>'
        . '<div class="row">'
        . formField('Facteur sur les dégâts subis',
            formInput('damage_taken_factor',
                $isEdit ? rtrim(rtrim(number_format($effect->getDamageTakenFactor(), 2, '.', ''), '0'), '.') : '1',
                'type="number" step="0.05" min="0.05" max="5"'),
            'form-group col-md-3',
            '1 = neutre ; 0,75 = dégâts réduits d\'un quart (les facteurs de plusieurs effets se multiplient, minimum 1 dégât).')
        . formField('Interception des attaques', '<div>' . formCheckbox('intercepts_attacks', $isEdit && $effect->interceptsAttacks(),
            'Après les esquives du bénéficiaire, l’auteur de l’effet subit à sa place la prochaine attaque avec jet de défense.') . '</div>', 'form-group col-md-6')
        . formField('Survie à la mort', '<div>' . formCheckbox('survives_lethal_hits', $isEdit && $effect->survivesLethalHits(),
            'Une attaque, une chute ou une case mortelle laisse le personnage à 1 PV et consomme 1 point d’intensité. Brûlure reste mortelle en début de tour.') . '</div>', 'form-group col-md-6')
        . formField('Absorption des dégâts', '<div>' . formCheckbox('absorbs_damage', $isEdit && $effect->absorbsDamage(),
            'Absorbe 1 dégât par point d’intensité après le critique et les réductions, jusqu’à zéro dégât.') . '</div>', 'form-group col-md-6')
        . '</div>'
        . '<h3>Malus de distance annulés</h3><div class="row">' . $distanceFields . '</div>';

    $posture = '<div class="row">'
        . formField('Annule les attaques',
            formSelect('dodge_scope', [
                'any' => 'Toutes', 'physical' => 'Mêlée', 'distance' => 'Tirs', 'spell' => 'Sorts',
            ], $isEdit && $effect->getDodgeScope() !== '' ? $effect->getDodgeScope() : null, '— pas une posture —'),
            'form-group col-md-2',
            'La posture est consommée quand elle se déclenche.')
        . formField('Arme de l\'attaquant',
            formSelect('dodge_attacker_weapon', ['melee' => 'Mêlée'],
                $isEdit && $effect->getDodgeAttackerWeapon() !== '' ? $effect->getDodgeAttackerWeapon() : null,
                '— indifférent —'),
            'form-group col-md-2')
        . formField('Arme du défenseur',
            formSelect('dodge_defender_weapon', ['melee' => 'Mêlée', 'poing' => 'Mains nues (Poing)'],
                $isEdit && $effect->getDodgeDefenderWeapon() !== '' ? $effect->getDodgeDefenderWeapon() : null,
                '— indifférent —'),
            'form-group col-md-2')
        . formField('Réaction',
            formSelect('dodge_reaction', [
                'immobilize_attacker' => 'Immobilise l\'attaquant (Mvt à zéro)',
                'step_aside' => 'Le défenseur se décale d\'une case',
                'delete_double' => 'Efface le double (carte)',
            ], $isEdit && $effect->getDodgeReaction() !== '' ? $effect->getDodgeReaction() : null, '— aucune —'),
            'form-group col-md-3')
        . formField('Message',
            formInput('dodge_message', $isEdit ? $effect->getDodgeMessage() : '',
                'placeholder="{defender} pare votre attaque !"'),
            'form-group col-md-3',
            '{attacker} et {defender} sont remplacés ; le nom et l\'icône de l\'effet sont ajoutés à la fin.')
        . '</div>';

    $auras = '<div class="row">'
        . formField('Vol', '<div>' . formCheckbox('grants_flight', $isEdit && $effect->grantsFlight(),
            'Traverse les obstacles au déplacement, sans laisser de traces') . '</div>', 'form-group col-md-4')
        . formField('Multiplicateur de coût', '<div>' . formCheckbox('cost_multiplier', $isEdit && $effect->isCostMultiplier(),
            'Les actions à coût « imposture » coûtent × (valeur de l\'effet + 1)') . '</div>', 'form-group col-md-4')
        . formField('Bloque marchand & écoles', '<div>' . formCheckbox('blocks_trading', $isEdit && $effect->blocksTrading(),
            'Ni marchander ni apprendre, des deux côtés (ex-adrénaline)') . '</div>', 'form-group col-md-4')
        . formField('Empilement', '<div>' . formCheckbox('stack_refresh_duration', $isEdit && $effect->isStackRefreshDuration(),
            'Re-poser un effet empilable rafraîchit aussi sa durée') . '</div>', 'form-group col-md-4')
        . '</div>';

    $tour = '<div class="row">'
        . formField('Bloque la récupération',
            formSelect('block_recovery', ['pv' => 'PV', 'pm' => 'PM'],
                $isEdit ? $effect->getBlockRecovery() : '', '— non —'),
            'form-group col-md-3',
            'Récupération de la carac nulle jusqu\'à expiration de l\'effet. Prioritaire sur la régénération.')
        . formField('Régénération',
            '<div>' . formCheckbox('turn_regen', $isEdit && $effect->isTurnRegen(),
                'Récupération de PV augmentée de RM jusqu\'à expiration de l\'effet') . '</div>',
            'form-group col-md-3')
        . formField('Malus de mouvement',
            '<div>' . formCheckbox('turn_mvt_malus', $isEdit && $effect->isTurnMvtMalus(),
                'Retire sa valeur en Mvt au tour suivant') . '</div>',
            'form-group col-md-3')
        . formField('Perte de caractéristique au nouveau tour',
            formSelect('turn_loss_carac', ['pv' => 'PV', 'pm' => 'PM'],
                $isEdit ? $effect->getTurnLossCarac() : '', '— aucune —'),
            'form-group col-md-3',
            'Retire la valeur portée de la réserve au début du nouveau tour; la perte de PV peut tuer et la perte de PM peut passer sous zéro.')
        . '</div>';

    return '<form method="post" action="/admin/effects-save.php?action=' . $action . '">'
        . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
        . formCard('Identité', $identite)
        . formCard('Comportement', $comportement)
        . formCard('Combat', $combat)
        . formCard('Défense (posture)', $posture)
        . formCard('Présence (vol, coûts, échanges)', $auras)
        . formCard('Au nouveau tour', $tour)
        . '<button type="submit" class="btn btn-primary">' . ($isEdit ? 'Enregistrer' : 'Créer l\'effet') . '</button>'
        . '</form>'
        . ($isEdit ? effect_render_delete_zone($effect, $csrfToken) : '');
}

/**
 * Zone de suppression du formulaire d'édition. Le garde-fou côté serveur
 * (EffectService::deleteEffect) refuse tant que des personnages portent
 * l'effet ; ici on adapte juste l'UI : bouton actif + confirmation, ou
 * explication.
 */
function effect_render_delete_zone(Effect $effect, string $csrfToken): string
{
    $carriers = (new EffectService())->countPlayersUsingEffect($effect->getName());

    $body = $carriers > 0
        ? '<p class="mb-0 text-muted">Suppression impossible : cet effet est encore appliqué à '
            . $carriers . ' personnage' . ($carriers > 1 ? 's' : '') . '. Attendez son expiration ou retirez-le d\'abord.</p>'
        : '<form method="post" action="/admin/effects-save.php?action=delete" class="d-flex align-items-center gap-3"'
            . ' data-confirm="' . e('Supprimer définitivement l\'effet « ' . $effect->getName() . ' » ?') . '">'
            . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
            . '<input type="hidden" name="name" value="' . e($effect->getName()) . '">'
            . '<button type="submit" class="btn btn-outline-danger">Supprimer l\'effet</button>'
            . '<small class="text-muted">Aucun personnage n\'a cet effet. Les actions qui le référencent'
            . ' afficheront « ⚠ inconnue » au workbench.</small>'
            . '</form>';

    return dangerZone($body);
}

/* -------------------------------------------------------------------------
 * Route
 * ---------------------------------------------------------------------- */
$csrfToken = (new CsrfProtectionService())->generateToken();
$service = new EffectService();

$action = $_GET['action'] ?? 'list';

if ($action === 'wiki') {
    // ancienne adresse : la fiche vit au registre commun désormais
    redirectTo('/admin/wiki.php?type=effect');
} elseif ($action === 'new') {
    $title = 'Nouvel effet';
    $content = effect_render_form(null, $csrfToken);
} elseif ($action === 'edit') {
    $effect = $service->getEffectByName((string) ($_GET['name'] ?? ''));
    if ($effect === null) {
        setFlash('warning', 'Effet introuvable.');
        redirectTo('/admin/effects.php');
    }
    $title = 'Effet : ' . e($effect->getLabel()) . ' <span class="text-muted">(' . e($effect->getName()) . ')</span>';
    $content = effect_render_form($effect, $csrfToken);
} else {
    $content = effect_render_list($service->getAllEffects());
}

$options = [
    'styles' => ['/css/rpg-awesome.min.css', '/admin/css/icon-picker.css'],
    'scripts' => ['/admin/js/icon-picker.js'],
];
if (isset($title)) {
    $options['back'] = ['/admin/effects.php', 'Effets'];
    /* Catalogue d'icônes du sélecteur (IconFieldView) — même mécanisme que
     * le workbench des actions ; le formulaire seul en a besoin. */
    $content .= '<script>window.WB_ICONS = '
        . json_encode((new IconCatalog())->all(), JSON_UNESCAPED_SLASHES) . ';</script>';
} else {
    $title = 'Effets';
    $options['actions'] = '<a class="btn btn-outline-secondary" href="/admin/action-export.php?type=effect"'
        . ' title="Télécharger tout le catalogue en bundle JSON, ré-importable ici ou sur un autre environnement">'
        . '<i class="fas fa-download"></i> Exporter (JSON)</a>'
        . '<a class="btn btn-outline-secondary" href="/admin/action-import.php"'
        . ' title="Importer un bundle JSON (avec prévisualisation avant application)">'
        . '<i class="fas fa-upload"></i> Importer</a>'
        . '<a class="btn btn-outline-secondary" href="/admin/wiki.php?type=effect"'
        . ' title="Markup DokuWiki de la page regles:effets, généré depuis le catalogue">'
        . '<i class="fas fa-book"></i> Wiki</a>'
        . '<a class="btn btn-primary" href="/admin/effects.php?action=new">+ Nouvel effet</a>';
}

echo admin_layout($title, $content, $options);
