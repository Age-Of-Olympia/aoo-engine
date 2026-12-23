<?php
/**
 * Shape and passability of multi-piece scenery (admin → Cartes).
 *
 * Each family shows its figure recomposed at map scale; a click marks a cell
 * as blocking, a drag moves a piece. What is saved here overrides the shape
 * derived from the map and from the whole-object images.
 *
 * The grid is drawn by JavaScript, which has to redraw it on every gesture
 * anyway; without it the card still shows the pieces, just not editable.
 * Mutations POST to footprints-save.php (CSRF, PRG).
 */

require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Entity\Race;
use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use App\Service\CsrfProtectionService;
use App\Service\Map\EntityCellService;
use App\Service\Map\EntitySpriteService;
use App\Service\Map\EntityTypeFootprintService;
use App\Service\Map\Footprint;
use App\Service\Map\SceneryObjectService;
use App\Service\Map\MapForegroundsRetirement;
use App\Service\Map\SceneryFootprintDeriver;
use App\View\Admin\TypeEditorFace;

/** @return array{0: string, 1: string, 2: string} label, css class, tooltip */
function footprint_origin(string $source): array
{
    return match ($source) {
        'declared' => [
            'définie ici',
            'fp-badge--set',
            'Forme définie à la main sur cette page. Elle a priorité sur le calcul automatique.',
        ],
        'map' => [
            'calculée d\'après la carte',
            'fp-badge--guessed',
            'Forme calculée à partir d\'un exemplaire complet posé sur la carte. Les cases bloquantes ne sont pas définies.',
        ],
        'image' => [
            'calculée d\'après l\'image',
            'fp-badge--guessed',
            'Forme calculée à partir de l\'image entière du décor. Les cases bloquantes ne sont pas définies.',
        ],
        default => [
            'forme inconnue',
            'fp-badge--unknown',
            'Aucune forme trouvée sur la carte ni dans l\'image : les morceaux sont placés en carré par défaut, à corriger.',
        ],
    };
}

/**
 * Fallback figure when no source knows the shape: pieces laid in a square,
 * in reading order — the layout whole-object images already use, and narrow
 * enough not to overflow its card.
 *
 * @param list<int> $pieces
 */
function footprint_in_a_square(array $pieces): Footprint
{
    if ($pieces === []) {
        return Footprint::fromOffsets([0 => [0, 0]]);
    }

    $columns = max(1, (int) ceil(sqrt(count($pieces))));
    $offsets = [];

    foreach (array_values($pieces) as $rank => $piece) {
        $offsets[$piece] = [$rank % $columns, -intdiv($rank, $columns)];
    }

    return Footprint::fromOffsets($offsets);
}

/**
 * A type's pictures in its folder: the whole one, its pieces, their
 * composition — and namesakes (`banque_naine.png`), which is what renaming
 * is for. Each with its size and the size the shape expects of it.
 *
 * @return list<array{file: string, web: string, size: string, expected: string}>
 */
function footprint_type_images(string $type, string $dir, Footprint $figure): array
{
    $root = $_SERVER['DOCUMENT_ROOT'] . '/img/' . $dir;
    $files = array_merge(
        glob($root . '/*' . $type . '*.png') ?: [],
        glob($root . '/_composed/' . $type . '.png') ?: []
    );

    $box = ($figure->width() * 50) . '×' . ($figure->height() * 50);
    $rows = [];

    foreach ($files as $file) {
        $base = basename($file, '.png');
        $info = @getimagesize($file);
        $rows[] = [
            'file'     => substr($file, strlen($root) + 1),
            'web'      => '/img/' . $dir . '/' . substr($file, strlen($root) + 1),
            'size'     => $info ? $info[0] . '×' . $info[1] : '?',
            'expected' => preg_match('/^' . preg_quote($type, '/') . '_\d{1,2}$/', $base) ? '50×50'
                        : ($base === $type ? $box : ''),
        ];
    }

    return $rows;
}

$csrfToken = (new CsrfProtectionService())->generateToken();

$service = new EntityTypeFootprintService();
$deriver = new SceneryFootprintDeriver();
$scenery = new SceneryObjectService();

$catalogue = $service->catalogue();

/* Pieces from every picture folder: a building cut in img/walls/<type>_<n>.png
 * is a figure like a scenery family in img/foregrounds. */
$onDisk = [];
foreach ((new EntitySpriteService())->pieceDirs() as $dir) {
    $onDisk += $deriver->piecesOnDisk($dir);
}

/* Every type that can stand on the board, whatever its kind: the races
 * catalogue (characters, buildings, plants…), the scenery families cut in
 * pieces on disk, and whatever already has a declared cut-out. */
$kinds = [];

foreach (EntityManagerFactory::getEntityManager()->getRepository(Race::class)->findAll() as $race) {
    $kinds[$race->getName()] = TypeEditorFace::of($race)->key;
}

$families = [];

foreach ($onDisk as $family => $pieces) {
    if (count($pieces) > 1) {
        $families[(string) $family] = $pieces;
    }
}

foreach (array_merge(array_keys($catalogue), array_keys($kinds)) as $family) {
    $families[(string) $family] ??= $onDisk[$family] ?? [];
}

$kindOf = static fn(string $family): string => $kinds[$family] ?? TypeEditorFace::SCENERY;

$faces = TypeEditorFace::all();

/* One type's own page (`?type=`), or one kind's (`?kind=`). */
$onlyType = trim((string) ($_GET['type'] ?? ''));
$onlyKind = isset($faces[(string) ($_GET['kind'] ?? '')]) ? (string) $_GET['kind'] : '';
$back = $onlyType !== '' ? '?type=' . urlencode($onlyType) : ($onlyKind !== '' ? '?kind=' . $onlyKind : '');

if ($onlyType !== '') {
    $families = [$onlyType => $families[$onlyType] ?? []];
} elseif ($onlyKind !== '') {
    $families = array_filter($families, static fn(string $f): bool => $kindOf($f) === $onlyKind, ARRAY_FILTER_USE_KEY);
}

/* Unsettled families first: that is the work left to do. */
uksort($families, static function (string $a, string $b) use ($service): int {
    $settled = static fn(string $family): int => $service->sourceOf($family) === 'declared' ? 1 : 0;

    return [$settled($a), $a] <=> [$settled($b), $b];
});

/* The foreground leftovers only concern scenery: the whole list and the
 * Décors page carry them, a scenery type's page only its own figures, any
 * other kind nothing. */
$aboutScenery = $onlyType !== ''
    ? $kindOf($onlyType) === TypeEditorFace::SCENERY
    : ($onlyKind === '' || $onlyKind === TypeEditorFace::SCENERY);

$retirement = $aboutScenery && $onlyType === '' ? (new MapForegroundsRetirement())->status() : null;
$halfErased = $aboutScenery ? $scenery->halfErased() : [];

if ($onlyType !== '') {
    $halfErased = array_values(array_filter(
        $halfErased,
        static fn(array $figure): bool => $figure['family'] === $onlyType
    ));
}

$counts = ['all' => count($families), 'todo' => 0, 'set' => 0];

foreach (array_keys($families) as $family) {
    $counts[$service->sourceOf((string) $family) === 'declared' ? 'set' : 'todo']++;
}

ob_start();
?>

<div class="container">
    <p class="fp-note">
        <strong>Clic sur une case vide</strong> : ajout à la figure.
        <strong>Clic sur une case pleine</strong> : la case passe à l'état suivant — tout passe,
        bloque les personnages, bloque tout, bloque les projectiles.
        <strong>Clic droit</strong> : retrait de la case.
        <strong>Glisser-déposer d'un morceau</strong> sur une case vide : correction de la figure.
        Enregistrer applique la forme aux exemplaires déjà posés.
    </p>

    <?php if ($retirement !== null && $retirement['droppable']): ?>
        <div class="alert alert-success">
            <strong>La table <code>map_foregrounds</code> peut être supprimée.</strong>
            Plus rien ne l'utilise : le jeu dessine les décors à partir des entités, et toutes les
            formes sont définies ici. Elle contient encore <?= $retirement['rows'] ?> ligne<?= $retirement['rows'] > 1 ? 's' : '' ?>,
            inutilisée<?= $retirement['rows'] > 1 ? 's' : '' ?>.
        </div>
    <?php elseif ($retirement !== null): ?>
        <div class="alert alert-warning">
            <strong>La table <code>map_foregrounds</code> est encore utilisée — ne pas la supprimer.</strong>
            <ul class="fp-blockers">
                <?php foreach ($retirement['blockers'] as $blocker): ?>
                    <li><?= htmlspecialchars($blocker, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>
            <?php if ($retirement['shapesFromMap'] !== []): ?>
                <p class="fp-blockers__hint">
                    Formes à définir ici pour ne plus dépendre de la table : <?=
                        htmlspecialchars(implode(', ', array_slice($retirement['shapesFromMap'], 0, 12)), ENT_QUOTES, 'UTF-8')
                    ?><?= count($retirement['shapesFromMap']) > 12 ? '…' : '' ?>.
                </p>
            <?php endif; ?>
            <p class="fp-blockers__hint">
                Ce message passera au vert quand plus rien n'utilisera la table.
            </p>
        </div>
    <?php endif; ?>

    <?php if ($halfErased !== []): ?>
        <section class="alert alert-warning fp-half-erased">
            <strong><?= count($halfErased) ?> décor<?= count($halfErased) > 1 ? 's' : '' ?> à moitié effacé<?= count($halfErased) > 1 ? 's' : '' ?>.</strong>
            En jeu, ces décors occupent toutes leurs cases et sont affichés en entier, mais
            l'éditeur n'en affiche plus qu'une partie — parfois un seul morceau transparent,
            impossible à sélectionner pour l'effacer. Cochez ceux à retirer. Pour compléter un
            décor au lieu de le retirer, utilisez l'info de case dans Tiled.
            <form method="post" action="footprints-save.php" class="fp-half-erased__form">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>" />
                <input type="hidden" name="action" value="remove" />
                <div class="table-responsive">
                    <table class="table table-sm table-striped align-middle">
                        <thead>
                            <tr>
                                <th><input type="checkbox" data-check-all aria-label="Tout cocher" /></th>
                                <th>Décor</th>
                                <th>Case <small class="text-muted">(clic = copie pour <code>tp</code>)</small></th>
                                <th>Cases tenues</th>
                                <th>Morceaux visibles</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($halfErased as $figure): ?>
                            <tr>
                                <td><input type="checkbox" name="ids[]" value="<?= $figure['id'] ?>" /></td>
                                <td><code><?= e($figure['family']) ?></code> <small class="text-muted">#<?= $figure['id'] ?></small></td>
                                <?php $tp = $figure['x'] . ',' . $figure['y'] . ',' . $figure['z'] . ',' . $figure['plan']; ?>
                                <td><button type="button" class="btn btn-sm btn-outline-secondary tp-copy" data-tp="<?= e($tp) ?>"
                                            title="Copier pour la console : tp &lt;nom&gt; <?= e($tp) ?>">
                                    <i class="fas fa-copy"></i> <code><?= e($tp) ?></code></button></td>
                                <td><?= $figure['cells'] ?></td>
                                <td><?= $figure['pieces'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="btn btn-sm btn-danger">Retirer les décors cochés</button>
            </form>
        </section>
    <?php endif; ?>

    <div class="fp-toolbar">
        <input type="search" id="fp-search" class="form-control fp-search"
               placeholder="Chercher un type…" aria-label="Chercher un type" />

        <div class="fp-filters" role="group" aria-label="Filtrer par état">
            <button type="button" class="btn btn-sm btn-secondary active" data-filter="all">
                Tous (<?= $counts['all'] ?>)
            </button>
            <button type="button" class="btn btn-sm btn-secondary" data-filter="todo">
                À définir (<?= $counts['todo'] ?>)
            </button>
            <button type="button" class="btn btn-sm btn-secondary" data-filter="set">
                Définies (<?= $counts['set'] ?>)
            </button>
        </div>

        <?php if ($onlyType === '' && $onlyKind === ''): ?>
        <div class="fp-filters" role="group" aria-label="Filtrer par sorte">
            <?php foreach ($faces as $face): ?>
                <a class="btn btn-sm btn-outline-secondary" href="?kind=<?= e($face->key) ?>"><?= e($face->title) ?></a>
            <?php endforeach; ?>
        </div>
        <?php elseif ($onlyType === ''): ?>
        <a class="btn btn-sm btn-outline-secondary" href="footprints.php">Toutes les sortes</a>
        <?php endif; ?>

        <p class="fp-legend">
            <span class="fp-legend--cover">tout passe</span>
            <span class="fp-legend--fence">bloque les personnages</span>
            <span class="fp-legend--wall">bloque tout</span>
            <span class="fp-legend--screen">bloque les projectiles</span>
        </p>
    </div>

    <?php if ($families === []): ?>
        <p class="text-muted">Aucun type à afficher.</p>
    <?php endif; ?>

    <div class="fp-grid">
    <?php foreach ($families as $family => $pieces): ?>
        <?php
        $name = (string) $family;
        $source = $service->sourceOf($name);
        [$originLabel, $originClass, $originHint] = footprint_origin($source);
        $footprint = $catalogue[$name] ?? null;

        $figure = $footprint ?? footprint_in_a_square(array_keys($pieces));

        /* What a red cell defers to. Without a type, nothing marked here has
         * any effect at all — which is the one thing a cut-out cannot say. */
        $settings = $scenery->typeSettings($name);

        $kind = $kindOf($name);

        /* Each cell as the game treats it TODAY, family default included —
         * an unmarked building cell defers to its type, a resource's is solid. */
        $defaultRole = EntityCellService::defaultRole($kind);
        $roles = [];
        foreach (array_keys($figure->offsets()) as $piece) {
            $role = $figure->roleOf($piece, $defaultRole);
            $roles[$piece] = EntityCellService::roleFor(
                EntityCellService::blocksStep($role, $kind !== TypeEditorFace::CHARACTER, $settings['blocks_passage'] ?? true),
                EntityCellService::blocksShot($role, $settings['blocks_projectiles'] ?? true)
            );
        }

        /* A type without pieces shows its board sprite, stretched over the
         * box and sliced per cell by the editor — the very image the board
         * spans (\App\Board\BoardImages::structureSprite / the race's first avatar). */
        $sheet = $pieces === [] ? BuildingService::resolveAvatar($name) : '';

        $editorJson = (string) json_encode([
            'family'  => $name,
            'w'       => $figure->width(),
            'h'       => $figure->height(),
            'pieces'  => $pieces,
            'sheet'   => $sheet === '' ? null : '/' . $sheet,
            'offsets' => $figure->offsets(),
            'roles'   => (object) $roles,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        ?>
        <section class="fp-card" data-state="<?= $source === 'declared' ? 'set' : 'todo' ?>"
                 data-family="<?= e($name) ?>">
            <header class="fp-card__head">
                <span>
                    <?php /* Its own page carries the images block. */ ?>
                    <a href="?type=<?= e(urlencode($name)) ?>" class="fp-card__name" title="Page du type : forme et images"><code><?= e($name) ?></code></a>
                    <small class="text-muted"><?= e($faces[$kind]->singular) ?></small>
                </span>
                <span class="fp-badge <?= $originClass ?>" title="<?= e($originHint) ?>"><?= e($originLabel) ?></span>
            </header>

            <?php if ($settings === null): ?>
                <p class="fp-warn">
                    Type absent du catalogue : les cases marquées ici n'auront aucun effet avant
                    l'enregistrement, qui créera le type.
                </p>
            <?php endif; ?>

            <form method="post" action="footprints-save.php" class="fp-form">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>" />
                <input type="hidden" name="type" value="<?= e($name) ?>" />
                <?php /* The figure travels once: the editor reads this field,
                         rewrites it on every gesture, and it is what POSTs. */ ?>
                <input type="hidden" name="back" value="<?= e($back) ?>" />
                <input type="hidden" name="figure" class="fp-figure" value="<?= e($editorJson) ?>" />

                <div class="fp-board">
                    <?php /* No-JavaScript fallback: the pieces, without the gestures. */ ?>
                    <?php foreach (array_keys($figure->offsets()) as $piece): ?>
                        <?php if (isset($pieces[$piece])): ?>
                            <img class="fp-fallback" src="<?= e($pieces[$piece]) ?>" alt="" loading="lazy" />
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($sheet !== ''): ?>
                        <img class="fp-fallback" src="/<?= e($sheet) ?>" alt="" loading="lazy" />
                    <?php endif; ?>
                </div>

                <p class="fp-summary">
                    <?= $figure->cells() ?> case<?= $figure->cells() > 1 ? 's' : '' ?><?php
                    if ($pieces === [] && $sheet === ''): ?> — aucune image<?php endif; ?>
                </p>

                <div class="fp-actions">
                    <button type="submit" name="action" value="save" class="btn btn-sm btn-primary">
                        Enregistrer
                    </button>
                    <?php if ($source === 'declared'): ?>
                        <button type="submit" name="action" value="forget" class="btn btn-sm btn-secondary"
                                title="La forme sera de nouveau calculée d'après la carte ou l'image">
                            Revenir au calcul automatique
                        </button>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($onlyType !== '' && ($dirs = (new EntitySpriteService())->dirsOf($name)) !== []): ?>
                <?php /* The type's pictures, on its own page only: folders are
                         globbed per card, which the whole list must not pay.
                         Every folder with a file of that name: the kind's
                         first, then the others (pieces left in
                         img/foregrounds by a type that was scenery). */ ?>
                <div class="fp-images">
                    <?php foreach ($dirs as $dir): ?>
                    <?php $images = footprint_type_images($name, $dir, $figure); ?>
                    <?php if ($images === [] && $dir !== $dirs[0]) { continue; } ?>
                    <h4>Images — <code>img/<?= e($dir) ?>/</code></h4>

                    <?php if ($dir !== $dirs[0] && $images !== []): ?>
                        <form method="post" action="footprints-images.php" class="fp-image">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>" />
                            <input type="hidden" name="type" value="<?= e($name) ?>" />
                            <input type="hidden" name="action" value="move" />
                            <input type="hidden" name="dir" value="<?= e($dir) ?>" />
                            <button type="submit" class="btn btn-sm btn-secondary">Déplacer dans <code>img/<?= e($dirs[0]) ?>/</code></button>
                            <small class="text-muted">Les fichiers <code><?= e($name) ?>.png</code> et <code><?= e($name) ?>_n.png</code> de ce dossier.</small>
                        </form>
                    <?php endif; ?>

                    <?php if ($images === []): ?>
                        <p class="text-muted">Aucune image de ce nom dans le dossier.</p>
                    <?php endif; ?>

                    <?php foreach ($images as $image): ?>
                        <form method="post" action="footprints-images.php" class="fp-image">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>" />
                            <input type="hidden" name="type" value="<?= e($name) ?>" />
                            <input type="hidden" name="dir" value="<?= e($dir) ?>" />
                            <input type="hidden" name="from" value="<?= e($image['file']) ?>" />
                            <img src="<?= e($image['web']) ?>?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . $image['web']) ?>" alt="" loading="lazy" />
                            <span class="fp-image__size <?= $image['expected'] !== '' && $image['expected'] !== $image['size'] ? 'fp-image__size--off' : '' ?>"
                                  title="<?= $image['expected'] !== '' ? 'attendu ' . e($image['expected']) : '' ?>"><?= e($image['size']) ?></span>
                            <?php if (str_starts_with($image['file'], '_composed/')): ?>
                                <code><?= e($image['file']) ?></code>
                            <?php else: ?>
                                <input type="text" name="to" value="<?= e($image['file']) ?>" pattern="[a-z0-9_-]+\.png" required />
                                <button type="submit" name="action" value="rename" class="btn btn-sm btn-secondary">Renommer</button>
                                <button type="submit" name="action" value="delete" class="btn btn-sm btn-outline-danger" formnovalidate
                                        data-confirm="Supprimer définitivement « <?= e($image['file']) ?> » ?">Supprimer</button>
                            <?php endif; ?>
                        </form>
                    <?php endforeach; ?>
                    <?php endforeach; ?>

                    <form method="post" action="footprints-images.php" enctype="multipart/form-data" class="fp-image fp-image--cut">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>" />
                        <input type="hidden" name="type" value="<?= e($name) ?>" />
                        <input type="hidden" name="action" value="cut" />
                        <?php if ($figure->isSingleCell()): ?>
                            <label>Image de la case
                                <input type="file" name="sheet" accept="image/png,image/webp,image/gif,image/jpeg" required />
                            </label>
                            <button type="submit" class="btn btn-sm btn-primary">Envoyer</button>
                            <small class="text-muted">Ramenée à 50×50 et écrite en <code>img/<?= e($dirs[0]) ?>/<?= e($name) ?>.png</code>, à la place de l'actuelle.</small>
                        <?php else: ?>
                            <label>Découper selon la forme
                                <input type="file" name="sheet" accept="image/png,image/webp,image/gif,image/jpeg" />
                            </label>
                            <button type="submit" class="btn btn-sm btn-primary">Découper</button>
                            <small class="text-muted">Morceaux écrits dans <code>img/<?= e($dirs[0]) ?>/</code>. Sans fichier envoyé, la découpe utilise <code><?= e($name) ?>.png</code> de ce dossier et remplace les morceaux existants.</small>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
    </div>
</div>

<?php
$content = ob_get_clean();

$title = 'Formes' . ($onlyType !== '' ? ' — ' . e($onlyType) : ($onlyKind !== '' ? ' — ' . e($faces[$onlyKind]->title) : ''));

echo admin_layout($title, $content, [
    'intro'   => 'Un type — personnage, bâtiment, décor, plante — peut occuper plusieurs cases.
        Cette page définit <strong>les cases occupées par un type</strong> et
        <strong>ce que chaque case bloque</strong> : les personnages, les projectiles, les deux ou rien. Sur le plateau, l\'image d\'un type
        couvre toute son emprise (50 px par case) ; un décor en morceaux est affiché morceau
        par morceau. Quand c\'est possible, la forme est calculée automatiquement à partir d\'un
        exemplaire posé sur la carte ou de l\'image entière ; une forme définie ici a priorité.',
    'styles'  => ['/admin/css/footprints.css'],
    'scripts' => ['/admin/js/footprints.js', '/admin/js/tp-copy.js'],
]);
