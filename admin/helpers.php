<?php
/**
 * Admin Helper Functions
 *
 * Common utility functions for admin panel.
 * Provides consistent patterns for input handling, output escaping, and data operations.
 */

/**
 * Escape output for HTML (XSS prevention)
 *
 * @param mixed $value Value to escape
 * @return string Escaped string (empty string if null)
 */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Human-readable French label for a php.ini shorthand size ("16M" → "16 Mo").
 * Used to surface upload limits in forms and error messages.
 */
function iniSizeLabel(string $iniValue): string
{
    return str_replace(['K', 'M', 'G'], [' Ko', ' Mo', ' Go'], strtoupper(trim($iniValue)));
}

/**
 * Short type label for an Action / instruction entity: its class short name
 * without the trailing "Action" suffix, lowercased (e.g. MeleeAction → "melee").
 *
 * @param object $action Entity whose class name ends in "Action"
 */
function action_type_label(object $action): string
{
    $shortName = (new ReflectionClass($action))->getShortName();

    return strtolower(substr($shortName, 0, -strlen('Action')));
}

/**
 * Get optional string from POST data
 *
 * Only the empty string (or a missing key) yields null: "0" is a valid value
 * (z-level 0) that empty() would drop.
 *
 * @param string $key POST key
 * @return string|null String value or null if absent/empty
 */
function optionalString(string $key): ?string
{
    $value = $_POST[$key] ?? null;

    if ($value === null || is_array($value)) {
        return null;
    }

    $value = trim((string)$value);

    return $value !== '' ? $value : null;
}

/**
 * Get optional integer from POST data
 *
 * @param string $key POST key
 * @return int|null Integer value or null if empty
 */
function optionalInt(string $key): ?int
{
    $value = $_POST[$key] ?? null;

    // Handle "0" as valid (not empty)
    if ($value === 0 || $value === '0') {
        return 0;
    }

    return !empty($value) ? (int)$value : null;
}

/**
 * Get boolean from checkbox (checked = true)
 *
 * @param string $key POST key
 * @return bool True if checkbox was checked
 */
function booleanCheckbox(string $key): bool
{
    return isset($_POST[$key]);
}

/**
 * Get string with default value
 *
 * @param string $key POST key
 * @param string $default Default value if not set
 * @return string String value or default
 */
function stringWithDefault(string $key, string $default): string
{
    return optionalString($key) ?? $default;
}

/**
 * Get integer with default value
 *
 * @param string $key POST key
 * @param int $default Default value if not set
 * @return int Integer value or default
 */
function intWithDefault(string $key, int $default): int
{
    return optionalInt($key) ?? $default;
}

/**
 * Convert string array to trimmed values, removing empties
 *
 * @param array $values Array of strings
 * @return array Cleaned array
 */
function cleanStringArray(array $values): array
{
    return array_filter(array_map('trim', $values), function($value) {
        return $value !== '' && $value !== null;
    });
}

/**
 * Safely get array value
 *
 * @param array $array Source array
 * @param string $key Array key
 * @param mixed $default Default value if key doesn't exist
 * @return mixed Value or default
 */
function arrayGet(array $array, string $key, $default = null)
{
    return $array[$key] ?? $default;
}

/**
 * Check if value is "truthy" for database boolean
 *
 * @param mixed $value Value to check
 * @return int 1 if truthy, 0 otherwise
 */
function dbBoolean($value): int
{
    return $value ? 1 : 0;
}

/**
 * Render flash message (and clear it)
 *
 * @return string HTML for flash message or empty string
 */
function renderFlashMessage(): string
{
    if (!isset($_SESSION['flash'])) {
        return '';
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);

    $type = e($flash['type'] ?? 'info');
    $message = e($flash['message'] ?? '');

    return <<<HTML
    <div class="alert alert-{$type} alert-dismissible" role="alert">
        {$message}
        <button type="button" class="close" aria-label="Fermer">&times;</button>
    </div>
HTML;
}

/**
 * Set flash message
 *
 * @param string $type Type (success, danger, warning, info)
 * @param string $message Message to display
 */
function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type' => $type,
        'message' => $message
    ];
}

/**
 * Redirect and exit
 *
 * @param string $url URL to redirect to
 */
function redirectTo(string $url): never
{
    header("Location: {$url}");
    exit;
}

/**
 * Render checked attribute for checkbox
 *
 * @param bool $condition Condition
 * @return string 'checked' or empty string
 */
function checked(bool $condition): string
{
    return $condition ? 'checked' : '';
}

/**
 * Render selected attribute for select option
 *
 * @param bool $condition Condition
 * @return string 'selected' or empty string
 */
function selected(bool $condition): string
{
    return $condition ? 'selected' : '';
}

/**
 * Render <option> tags from a [value => label] map.
 *
 * Pass $placeholder to prepend a disabled "-- Choose --" style option with
 * an empty value. $current is matched against keys (strict string compare).
 *
 * Sentinelle : une valeur courante ABSENTE du catalogue d'options (entrée
 * supprimée/renommée depuis l'enregistrement) est rendue comme option
 * sélectionnée « ⚠ inconnue : x » au lieu de retomber en silence sur la
 * première option — enregistrer sans toucher au champ n'écrase plus la
 * valeur périmée, et l'admin la voit.
 *
 * @param array<string,string> $options [value => label]
 * @param string|null $current Currently selected value (null = none)
 * @param string|null $placeholder Optional placeholder label (null = omit)
 */
function renderSelectOptions(array $options, ?string $current = null, ?string $placeholder = null): string
{
    $html = '';
    if ($placeholder !== null) {
        $html .= '<option value="">' . e($placeholder) . '</option>';
    }
    if ($current !== null && $current !== '' && !array_key_exists($current, $options)) {
        $html .= '<option value="' . e($current) . '" selected>⚠ inconnue : ' . e($current) . '</option>';
    }
    foreach ($options as $value => $label) {
        $value = (string)$value;
        $isSelected = $current !== null && $current === $value;
        $html .= sprintf(
            '<option value="%s"%s>%s</option>',
            e($value),
            $isSelected ? ' selected' : '',
            e($label)
        );
    }
    return $html;
}

/**
 * Render a <datalist> element for autocomplete on <input list="...">.
 *
 * Each option shows the value plus the label in its description slot, so the
 * browser's autocomplete dropdown surfaces what the key does, not just its
 * name.
 *
 * @param string $id Datalist id (must match input list="...")
 * @param array<string,string> $options [value => label]
 */
function renderDatalist(string $id, array $options): string
{
    $html = '<datalist id="' . e($id) . '">';
    foreach ($options as $value => $label) {
        $html .= sprintf(
            '<option value="%s" label="%s"></option>',
            e((string)$value),
            e($label)
        );
    }
    $html .= '</datalist>';
    return $html;
}

/* ------------------------------------------------------------------ */
/* Rapports de validation des plans (section « Cartes »)               */
/* ------------------------------------------------------------------ */

/**
 * Rend un groupe de validation (erreurs / avertissements / OK) sous forme
 * d'accordéon <details> coloré. Partagé entre local_maps.php (vue d'ensemble
 * et détail) et plans.php pour un rendu cohérent (DRY). Un groupe vide
 * n'affiche rien.
 *
 * @param string[] $items Messages déjà prêts à l'affichage (parties dynamiques échappées par PlanJsonValidator)
 */
function render_validation_group(array $items, string $variant, string $icon, string $label, bool $open): void
{
    if (empty($items)) {
        return;
    }
    echo '<details class="alert alert-' . $variant . ' mb-2"' . ($open ? ' open' : '') . '>';
    echo   '<summary><i class="fas ' . $icon . '"></i> ' . e($label);
    echo     ' <span class="badge badge-solid badge-' . $variant . '">' . count($items) . '</span>';
    echo   '</summary>';
    echo   '<ul>';
    foreach ($items as $msg) {
        echo '<li>' . $msg . '</li>';
    }
    echo   '</ul>';
    echo '</details>';
}

/**
 * Rend les groupes de validation d'un plan : erreurs, avertissements,
 * puis (optionnel) les validations OK. Chaque groupe vide est ignoré.
 *
 * @param array{errors: string[], warnings: string[], ok: string[]} $validation
 */
function render_validation_report(array $validation, bool $includeOk = true): void
{
    render_validation_group($validation['errors'],   'danger',  'fa-times-circle',        'Erreurs', true);
    render_validation_group($validation['warnings'], 'warning', 'fa-exclamation-triangle', 'Avertissements', true);
    if ($includeOk) {
        render_validation_group($validation['ok'], 'success', 'fa-check-circle', 'Validations OK', false);
    }
}

/* ------------------------------------------------------------------ */
/* Filtre de saison des plans (section « Cartes »)                     */
/* ------------------------------------------------------------------ */

/**
 * The seasons the selector offers: those carried by plans (plans.season),
 * plus the game's current one.
 *
 * @return list<int>
 */
function known_seasons(): array
{
    $seasons = [(new \App\Service\SeasonService())->current()];

    try {
        $res = (new \Classes\Db())->exe('SELECT DISTINCT season FROM plans WHERE season IS NOT NULL');
        while ($row = $res->fetch_assoc()) {
            $seasons[] = (int) $row['season'];
        }
    } catch (\Throwable $e) {
        // Column not migrated yet: the current season is enough.
    }

    $seasons = array_values(array_unique($seasons));
    sort($seasons);

    return $seasons;
}

/**
 * Season filter of the « Cartes » pages: a season number (default: the
 * game's current season, SeasonService) or « all ». Posted via
 * season_filter, kept in session so it survives POST-form navigation and
 * applies to every page of the section.
 */
function current_season_filter(): string
{
    $requested = $_REQUEST['season_filter'] ?? null;
    if (is_string($requested) && ($requested === 'all' || ctype_digit($requested))) {
        $_SESSION['admin_season_filter'] = $requested;
    }

    $current = $_SESSION['admin_season_filter'] ?? null;

    if (!is_string($current) || ($current !== 'all' && !ctype_digit($current))) {
        $current = (string) (new \App\Service\SeasonService())->current();
    }

    return $current;
}

/**
 * Plan list order: by name without its season suffix (`_s2`, `_s3`…), the
 * latest season first among plans that share it.
 *
 * @param object $a Plan issu de ViewService::getAllPlans()
 * @param object $b Plan issu de ViewService::getAllPlans()
 */
function plan_order(object $a, object $b): int
{
    $nameA = preg_replace('/_s\d+$/', '', $a->id);
    $nameB = preg_replace('/_s\d+$/', '', $b->id);

    return $nameA === $nameB
        ? ($b->season ?? 0) <=> ($a->season ?? 0)
        : strcasecmp($nameA, $nameB);
}

/**
 * Does a plan pass the season filter? A season-less plan (olympia, enfers,
 * the tutorial family) belongs to all of them.
 *
 * @param object $plan Plan issu de ViewService::getAllPlans()
 */
function plan_matches_season_filter(object $plan, string $filter): bool
{
    return $filter === 'all'
        || ($plan->season ?? null) === null
        || (int) $plan->season === (int) $filter;
}

/** Libellé humain d'un filtre de saison (titres de sections). */
function season_filter_label(string $filter): string
{
    return $filter === 'all' ? 'toutes saisons' : 'saison ' . $filter;
}

/** Season badge of a plan: « S{n} » (green for the current one), or « toutes ». */
function season_badge(?int $season): string
{
    if ($season === null) {
        return '<span class="badge bg-info">toutes</span>';
    }

    $isCurrent = $season === (new \App\Service\SeasonService())->current();

    return '<span class="badge ' . ($isCurrent ? 'bg-success' : 'bg-secondary') . '">S' . $season . '</span>';
}

/**
 * Sélecteur de saison auto-soumis (radios inline). Formulaire POST sans
 * autre champ : changer de saison réinitialise volontairement la sélection
 * de plan, qui peut ne plus correspondre au nouveau filtre. Pas de jeton
 * CSRF : aucun état serveur modifié hormis la préférence d'affichage.
 */
function render_season_filter(string $current): string
{
    $gameSeason = (new \App\Service\SeasonService())->current();

    $choices = [];
    foreach (known_seasons() as $season) {
        $choices[$season] = 'Saison ' . $season . ($season === $gameSeason ? ' (courante)' : '');
    }
    $choices['all'] = 'Toutes';

    $html = '<form method="post" class="d-flex align-items-center gap-3 flex-wrap small">';
    $html .= '<span class="text-muted"><i class="fas fa-filter"></i> Plans affichés :</span>';
    foreach ($choices as $value => $label) {
        $html .= '<label class="mb-0">'
            . '<input type="radio" name="season_filter" value="' . e($value) . '"'
            // Numeric array keys come back as int.
            . ' ' . checked($current === (string) $value)
            . ' data-autosubmit> '
            . e($label)
            . '</label>';
    }
    $html .= '</form>';

    return $html;
}

/**
 * Champ de formulaire Bootstrap : label + contrôle dans une cellule de
 * grille — le composant de base des pages d'admin (revue 2026-07-18 :
 * mutualiser plutôt que concaténer le même HTML dans chaque page).
 */
function formField(string $label, string $controlHtml, string $colClass = 'form-group', string $help = ''): string
{
    return '<div class="' . $colClass . '"><label>' . e($label) . '</label>'
        . $controlHtml
        . ($help !== '' ? '<small class="form-text text-muted">' . $help . '</small>' : '')
        . '</div>';
}

/**
 * <input> nommé, valeur échappée. $attrs porte le reste (type, min,
 * pattern, placeholder…) — une classe fournie y REMPLACE la classe par
 * défaut, même contrat que formSelect.
 */
function formInput(string $name, string $value = '', string $attrs = ''): string
{
    $typeAttr = str_contains($attrs, 'type=') ? '' : ' type="text"';
    $classAttr = str_contains($attrs, 'class=') ? '' : ' class="form-control"';

    return '<input name="' . e($name) . '"' . $typeAttr . $classAttr
        . ($attrs !== '' ? ' ' . $attrs : '') . ' value="' . e($value) . '">';
}

/** <textarea> nommé, contenu échappé. */
function formTextarea(string $name, string $value = '', int $rows = 3, string $attrs = ''): string
{
    $classAttr = str_contains($attrs, 'class=') ? '' : ' class="form-control"';

    return '<textarea name="' . e($name) . '"' . $classAttr . ' rows="' . $rows . '"'
        . ($attrs !== '' ? ' ' . $attrs : '') . '>' . e($value) . '</textarea>';
}

/**
 * Case à cocher avec son libellé accolé (le libellé N'est PAS échappé :
 * les appelants y mettent des précisions en gras — même contrat que les
 * aides de formField).
 */
function formCheckbox(string $name, bool $checked, string $label, string $attrs = ''): string
{
    return '<label' . ($attrs !== '' ? ' ' . $attrs : '') . '><input type="checkbox" name="' . e($name) . '" '
        . checked($checked) . '> ' . $label . '</label>';
}

/** Carte Bootstrap : en-tête (échappé) + corps déjà rendu. */
function formCard(string $header, string $bodyHtml, string $cardClass = 'card mb-3'): string
{
    return '<div class="' . $cardClass . '"><div class="card-header">' . e($header) . '</div>'
        . '<div class="card-body">' . $bodyHtml . '</div></div>';
}

/**
 * <select> complet nommé, options via renderSelectOptions (source
 * unique de l'échappement et de la sélection courante).
 *
 * @param array<int|string, string> $options value => label
 */
function formSelect(string $name, array $options, ?string $current = null, ?string $placeholder = null, string $attrs = ''): string
{
    // Une classe fournie dans $attrs REMPLACE la classe par défaut
    // (deux attributs class seraient invalides, le premier gagnerait).
    $classAttr = str_contains($attrs, 'class=') ? '' : ' class="form-control"';

    return '<select name="' . e($name) . '"' . $classAttr . ($attrs !== '' ? ' ' . $attrs : '') . '>'
        . renderSelectOptions($options, $current, $placeholder)
        . '</select>';
}

/**
 * The ground behind the page's previews (elements of class .checker): a
 * translucent image means nothing on white. admin.js applies the choice and
 * remembers it across pages.
 */
function groundPreviewSelect(): string
{
    $options = ['' => 'damier'];
    $tiles = (new \App\Service\TileCatalogService())->buildCatalog(['tiles'])['images'];
    ksort($tiles);
    foreach ($tiles as $key => $path) {
        $name = substr($key, strlen('tiles/'));
        if (!str_starts_with($name, 'trans_') && !str_ends_with($path, '.svg')) {
            $options[$path] = 'sur ' . $name;
        }
    }

    return formSelect('', $options, null, null, 'data-ground-preview class="form-control form-control-sm" style="width:auto;" title="Sol derrière l\'aperçu"');
}

/**
 * Table Bootstrap compacte : en-têtes + lignes déjà rendues (les
 * cellules restent la responsabilité de l'appelant — échappement par
 * e() à la source).
 *
 * @param array<int, string|array{0: string, 1: string}> $headers libellés
 *        (échappés ici), ou [libellé, attrs] pour un th avec attributs
 * @param array<int, string> $rows chaînes '<tr>…</tr>' complètes
 */
function renderTable(array $headers, array $rows, string $attrs = ''): string
{
    $head = '';
    foreach ($headers as $header) {
        // Un en-tête peut porter ses attributs : [libellé, attrs]
        // (ex. un title d'explication sur la colonne).
        [$label, $thAttrs] = is_array($header) ? $header : [$header, ''];
        $head .= '<th' . ($thAttrs !== '' ? ' ' . $thAttrs : '') . '>' . e($label) . '</th>';
    }

    // Une classe fournie dans $attrs REMPLACE la classe par défaut —
    // même contrat que formSelect/formInput. Les attributs data-* (ex.
    // data-admin-list pour la pagination) passent tels quels.
    $classAttr = str_contains($attrs, 'class=') ? '' : ' class="table table-sm table-striped align-middle"';

    return '<div class="table-responsive"><table' . $classAttr . ($attrs !== '' ? ' ' . $attrs : '') . '>'
        . '<thead><tr>' . $head . '</tr></thead>'
        . '<tbody>' . implode('', $rows) . '</tbody></table></div>';
}

/**
 * A list edited whole: one line of fields per row, and a few blank ones to add
 * to it. Posts lines[row][column] ({@see postedLines()}).
 *
 * @param array<string, array{0: string, 1: callable(string, string): string}> $columns column => heading, control
 * @param list<array<string, scalar|null>> $lines
 */
function renderLineEditor(array $columns, array $lines, int $blank = 2): string
{
    $rows = [];
    foreach ([...$lines, ...array_fill(0, $blank, [])] as $index => $line) {
        $cells = '';
        foreach ($columns as $column => [, $control]) {
            $cells .= '<td>' . $control("lines[{$index}][{$column}]", (string) ($line[$column] ?? '')) . '</td>';
        }
        $rows[] = '<tr>' . $cells . '</tr>';
    }

    return '<div class="table-responsive">' . renderTable(array_column($columns, 0), $rows) . '</div>';
}

/**
 * The lines a {@see renderLineEditor()} form sent.
 *
 * @return list<array<string, string>>
 */
function postedLines(): array
{
    return array_map(
        static fn (mixed $line): array => array_map(static fn (mixed $value): string => trim((string) $value), (array) $line),
        array_values((array) ($_POST['lines'] ?? []))
    );
}

/** The header buttons of a page whose whole content travels as one JSON bundle. */
function bundleButtons(string $type): string
{
    return '<a class="btn btn-outline-secondary" href="/admin/action-export.php?type=' . $type . '">Exporter (JSON)</a> '
        . '<a class="btn btn-outline-secondary" href="/admin/action-import.php">Importer</a>';
}

/**
 * The card closing an edit form with what cannot be undone (delete,
 * rename). Its buttons ask first through data-confirm (admin/js/admin.js).
 */
function dangerZone(string $bodyHtml): string
{
    return '<div class="card mt-4 border-danger"><div class="card-header">Zone dangereuse</div>'
        . '<div class="card-body">' . $bodyHtml . '</div></div>';
}

/**
 * Prologue of every state-changing admin request: a non-POST or a request
 * without a valid CSRF token goes back to $back with nothing done.
 */
function requireAdminPost(string $back): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        redirectTo($back);
    }
    if (!(new \App\Service\CsrfProtectionService())->validateToken($_POST['csrf_token'] ?? null)) {
        setFlash('warning', 'Jeton de sécurité invalide ou expiré. Rechargez la page et réessayez.');
        redirectTo($back);
    }
}

/**
 * One admin form submission, posted then redirected (PRG): check the request,
 * run $action, flash what it returns, go to $redirect. An exception becomes
 * the flash instead — a warning for a refused input, an error otherwise.
 *
 * @param callable(): string $action returns the success message
 */
function handleAdminPost(string $redirect, callable $action): never
{
    requireAdminPost($redirect);
    try {
        setFlash('success', $action());
    } catch (\InvalidArgumentException $e) {
        setFlash('warning', $e->getMessage());
    } catch (\Throwable $e) {
        setFlash('danger', 'Échec : ' . $e->getMessage());
    }
    redirectTo($redirect);
}

/**
 * Plans a form can point at: configured plans and plans that only have
 * cells, by name when configured. Tutorial instances are private to their
 * player: left out.
 *
 * @return array<string, string> slug => label
 */
function plan_choices(): array
{
    $slugs = array_keys(plans()->all());
    $res = (new \Classes\Db())->exe('SELECT DISTINCT plan FROM coords');
    while ($row = $res->fetch_assoc()) {
        $slugs[] = (string) $row['plan'];
    }

    $choices = [];
    foreach (array_unique($slugs) as $slug) {
        if (!str_starts_with($slug, 'tut_')) {
            $config = plans()->read($slug);
            $choices[$slug] = $config ? ($config->name ?? $slug) . ' (' . $slug . ')' : $slug;
        }
    }
    asort($choices);

    return $choices;
}

/**
 * Character races (players, PNJ) by their display name.
 *
 * @return array<string, string> code => label
 */
function character_race_choices(): array
{
    static $choices = null;
    if ($choices === null) {
        $choices = [];
        foreach ((new \App\Service\RaceService())->getRacesByKind('character') as $race) {
            $choices[$race->getName()] = $race->getLabel();
        }
    }

    return $choices;
}

/**
 * A code shown by its French label, the code itself kept beside it for who
 * turned on « Noms techniques » in the sidebar (admin.css hides .tech-name
 * otherwise). Both are escaped here.
 */
function techLabel(string $label, string $code): string
{
    return $label === $code
        ? '<code>' . e($code) . '</code>'
        : e($label) . '<code class="tech-name">' . e($code) . '</code>';
}

/** « Incarner » a PNJ: the account plays it in game right away (pnjs-save.php?action=embody). */
function embodyButton(int $pnjId, string $csrfToken, string $class = 'btn btn-sm btn-primary'): string
{
    return '<form method="post" action="/admin/pnjs-save.php?action=embody" class="d-inline">'
        . '<input type="hidden" name="csrf_token" value="' . e($csrfToken) . '">'
        . '<input type="hidden" name="pnj_id" value="' . $pnjId . '">'
        . '<button type="submit" class="' . e($class) . '" title="Jouer ce PNJ dans le jeu">Incarner</button></form>';
}
