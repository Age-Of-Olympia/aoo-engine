<?php
/**
 * Materials (admin → Le monde → Matières): what fills a cell one has to
 * dig, painted in Tiled (layer "materials") or the default of a biome type.
 */
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/helpers.php';

use App\Action\Schema\OptionCatalog;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\CsrfProtectionService;
use App\Service\Map\BoardChanges;
use App\Service\Map\MaterialService;
use App\Service\TileAssetService;
use Classes\View;

/** The choice of an item left to the game's default */
const DEFAULT_ITEM = '__default__';

$service = new MaterialService();

/**
 * Saves one material from its posted fields, and its image if one came.
 *
 * @param array<string, mixed> $post
 * @param array{error?: int, tmp_name?: string}|null $image
 */
$saveOne = static function (string $code, array $post, ?array $image) use ($service): void {
    $item = (string) ($post['dig_item'] ?? DEFAULT_ITEM);
    $service->save(
        $code,
        (string) ($post['label'] ?? ''),
        !empty($post['can_dig']),
        trim((string) ($post['dig_refusal'] ?? '')) ?: null,
        $item === DEFAULT_ITEM ? null : $item,
        (string) ($post['dug_tile'] ?? '') ?: null,
        trim((string) ($post['dig_local_max'] ?? '')) === '' ? null : (int) $post['dig_local_max'],
        trim((string) ($post['dig_limit_refusal'] ?? '')) ?: null,
        (int) ($post['dig_square'] ?? 5),
        (int) ($post['dig_wall_bonus'] ?? 2)
    );
    if (($image['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) ($image['tmp_name'] ?? ''))) {
        (new TileAssetService())->add(MaterialService::LAYER, $code, (string) $image['tmp_name'], true);
    }
};

if (isset($_POST['material_create'])) {
    handleAdminPost('materials.php', static function () use ($service, $saveOne): string {
        $code = trim((string) ($_POST['code'] ?? ''));
        if (isset($service->all()[$code])) {
            throw new InvalidArgumentException('Une matière a déjà le code ' . $code . '.');
        }
        $image = $_FILES['image'] ?? null;
        $saveOne($code, $_POST, is_array($image) ? $image : null);
        BoardChanges::world();

        return 'Matière créée.';
    });
}
if (isset($_POST['materials_save'])) {
    handleAdminPost('materials.php', static function () use ($service, $saveOne): string {
        $known = $service->all();
        $posted = array_intersect_key((array) ($_POST['m'] ?? []), $known);
        $files = $_FILES['image'] ?? [];
        // All or nothing: a refused row keeps the others unsaved
        EntityManagerFactory::getEntityManager()->getConnection()->transactional(static function () use ($posted, $files, $saveOne): void {
            foreach ($posted as $code => $fields) {
                $saveOne((string) $code, (array) $fields, [
                    'error' => $files['error'][$code] ?? UPLOAD_ERR_NO_FILE,
                    'tmp_name' => $files['tmp_name'][$code] ?? '',
                ]);
            }
        });
        BoardChanges::world();

        return 'Matières enregistrées.';
    });
}
if (isset($_POST['material_delete'])) {
    handleAdminPost('materials.php', static function () use ($service): string {
        $service->delete((string) ($_POST['code'] ?? ''));

        return 'Matière supprimée.';
    });
}

$csrf = new CsrfProtectionService();
$usage = $service->usage();
$tiles = (new OptionCatalog())->tiles();
$items = array_column(EntityManagerFactory::getEntityManager()->getConnection()->fetchAllAssociative('SELECT name FROM items ORDER BY name'), 'name', 'name');

/**
 * The settings of a material; the creation form's fields are bare, a row's
 * are named m[code][field] for the one save of the table.
 *
 * @param array{code: string, label: string, can_dig: bool, dig_refusal: ?string, dig_item: ?string, dug_tile: ?string, dig_local_max: ?int, dig_square: int, dig_wall_bonus: int, dig_limit_refusal: ?string}|null $material null for the creation form
 */
$fields = static function (?array $material) use ($items, $tiles): string {
    $n = static fn (string $field): string => $material === null ? $field : 'm[' . $material['code'] . '][' . $field . ']';

    return '<div class="form-row">'
    . ($material === null
        ? formField('Code', formInput('code', '', 'required pattern="[a-z0-9_]{1,50}" placeholder="argile"'), 'form-group col-md-3')
        : '')
    . formField('Nom, avec son article', formInput($n('label'), $material['label'] ?? '', 'required maxlength="100" placeholder="L\'argile"'), 'form-group col-md-3')
    . formField('Trouvé en creusant', formSelect($n('dig_item'), [DEFAULT_ITEM => 'Une pierre (défaut)', '' => 'Rien'] + $items, $material['dig_item'] ?? DEFAULT_ITEM), 'form-group col-md-3')
    . formField('Sol de la galerie', formSelect($n('dug_tile'), $tiles, $material['dug_tile'] ?? null, 'caverne (défaut)'), 'form-group col-md-3')
    . '</div><div class="form-row align-items-end">'
    . '<div class="form-group col-md-3">' . formCheckbox($n('can_dig'), $material['can_dig'] ?? true, 'On peut la creuser') . '</div>'
    . formField('Message si on ne peut pas', formInput($n('dig_refusal'), (string) ($material['dig_refusal'] ?? ''), 'maxlength="255" placeholder="On ne peut pas creuser ici."'), 'form-group col-md-6')
    . formField($material === null ? 'Image (50 × 50)' : 'Changer l\'image', '<input type="file" name="' . e($material === null ? 'image' : 'image[' . $material['code'] . ']') . '" accept="image/png,image/webp,image/gif">', 'form-group col-md-3')
    . '</div><div class="form-row align-items-end">'
    . formField('Limite locale', formInput($n('dig_local_max'), (string) ($material['dig_local_max'] ?? ''), 'type="number" min="0" max="225" placeholder="sans limite"'), 'form-group col-md-3',
        'Nombre maximum de cases creusées dans le carré autour de la case.')
    . formField('Côté du carré', formInput($n('dig_square'), (string) ($material['dig_square'] ?? 5), 'type="number" min="1" max="15" step="2" required'), 'form-group col-md-3',
        'Nombre impair : 5 donne un carré de 5 × 5.')
    . formField('Cases gagnées par mur', formInput($n('dig_wall_bonus'), (string) ($material['dig_wall_bonus'] ?? 2), 'type="number" min="0" max="255" required'), 'form-group col-md-3',
        'Chaque mur construit par un joueur dans le carré augmente la limite locale de ce nombre.')
    . '</div><div class="form-row align-items-end">'
    . formField('Message si une limite est atteinte', formInput($n('dig_limit_refusal'), (string) ($material['dig_limit_refusal'] ?? ''), 'maxlength="255" placeholder="Le sol est trop instable pour creuser ici."'), 'form-group col-md-9')
    . '</div>';
};
$create = '<form method="post" enctype="multipart/form-data" class="mb-0">' . $csrf->renderTokenField() . $fields(null)
    . '<button class="btn btn-primary" name="material_create" value="1">Créer</button></form>';

$rows = [];
$deletes = [];
foreach ($service->all() as $code => $material) {
    $image = __DIR__ . '/../' . ltrim(\App\Board\BoardImages::layerImage(MaterialService::LAYER, $code), '/');
    $used = $usage[$code] ?? null;
    $rows[] = '<tr><td>'
        . (is_file($image)
            ? '<img src="/' . e(\App\Board\BoardImages::layerImage(MaterialService::LAYER, $code)) . '" width="50" height="50" alt="">'
            : '<span class="badge badge-warning">sans image</span>')
        . '<br><code>' . e($code) . '</code></td>'
        . '<td>' . $fields($material) . '</td>'
        . '<td>' . ($used === null ? '' : ($used['cells'] > 0 ? $used['cells'] . ' case(s)<br>' : '') . e(implode(', ', $used['types']))) . '</td>'
        // The button belongs to its own form, after the table: forms do not nest
        . '<td>' . ($used !== null ? '' : '<button class="btn btn-sm btn-outline-danger" form="material-delete-' . e($code) . '" name="material_delete" value="1" data-confirm="'
            . e('Supprimer la matière « ' . $material['label'] . ' » ?') . '">Supprimer</button>') . '</td></tr>';
    if ($used === null) {
        $deletes[] = '<form method="post" id="material-delete-' . e($code) . '">' . $csrf->renderTokenField() . '<input type="hidden" name="code" value="' . e($code) . '"></form>';
    }
}

echo admin_layout('Matières', (Modules::used(Module::Materials) ? '' : '<div class="alert alert-warning">Le module Matières à creuser est désactivé : les joueurs ne voient pas les matières.'
        . ' On l\'active dans <a href="/admin/modules.php">Administration › Modules</a>.</div>')
    . formCard('Nouvelle matière', $create)
    . ($rows === [] ? '' : '<form method="post" enctype="multipart/form-data" class="admin-batch">' . $csrf->renderTokenField()
        . renderTable(['Image', 'Réglages', 'Utilisée par', ''], $rows)
        . '<div class="admin-save-bar"><button type="submit" class="btn btn-primary" name="materials_save" value="1">Enregistrer</button></div></form>')
    . implode('', $deletes), [
    'intro' => 'Une matière remplit une case : il faut la creuser pour passer. Peignez-la dans Tiled (couche <code>materials</code>), à n\'importe quel niveau :'
        . ' une montagne en surface, par exemple. Ou choisissez-la comme matière par défaut sous terre d\'un type de biome, page <a href="/admin/biomes.php">Biomes</a>.<br>'
        . 'Un sol peint sous une matière apparaît quand un joueur la creuse.<br>'
        . 'Image de 50 × 50, envoyée ici ou page <a href="/admin/tile-assets.php?layer=materials">Tuiles &amp; images</a>, couche Matières, avec le code comme nom.',
]);
