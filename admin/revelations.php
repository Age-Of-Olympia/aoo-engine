<?php

require_once __DIR__.'/layout.php';

use App\Service\CsrfProtectionService;
use App\Service\CultService;
use App\Service\RevelationAdminService as Editor;
use App\Service\RevelationService;

$gods = CultService::getGods();
if (!$gods) {
    exit(admin_layout('Révélations', '<p>Créez un culte avant de rédiger une anecdote.</p>'));
}
$god = (int) filter_var($_GET['god'] ?? array_key_first($gods), FILTER_VALIDATE_INT);
$id = filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
if (!isset($gods[$god]) || $id === false || $id < 0) {
    http_response_code(404);
    exit('Divinité ou anecdote inconnue.');
}
if (isset($_GET['image'])) {
    RevelationService::sendImage(Editor::illustration($god, $id));
}

$url = '/admin/revelations.php?god='.$god;
$editUrl = $url.'&id='.$id;
$catalogue = Editor::catalogue($god);
$positions = array_column($catalogue, 'display_order');
$entry = $id ? Editor::find($god, $id) : [
    'title'=>'', 'body'=>'', 'threshold'=>0, 'published'=>0, 'image_alt'=>null,
    'display_order'=>min(999999, 1 + ($positions ? (int) max($positions) : 0)),
];
if (!$entry) {
    http_response_code(404);
    exit('Anecdote introuvable.');
}
$hasImage = $entry['image_alt'] !== null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdminPost($editUrl);
    $operation = optionalString('operation');
    try {
        if ($operation === 'publish' || $operation === 'withdraw') {
            Editor::publish($god, $id, $operation === 'publish');
            setFlash('success', $operation === 'publish' ? 'Anecdote publiée.' : 'Anecdote retirée de la diffusion.');
        } elseif ($operation === 'save') {
            foreach (['title', 'body', 'threshold', 'display_order', 'image_alt'] as $field) {
                $entry[$field] = optionalString($field) ?? '';
            }
            $upload = $_FILES['illustration'] ?? null;
            $bytes = null;
            if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > Editor::MAX_BYTES
                    || !is_uploaded_file($upload['tmp_name']) || ($bytes = file_get_contents($upload['tmp_name'])) === false) {
                    throw new InvalidArgumentException('Envoi de l’illustration impossible. Vérifiez le fichier et sa taille (2 Mo maximum).');
                }
            }
            $id = Editor::save($god, $id, $entry + array_intersect_key($_POST, ['remove_image'=>true]), $bytes);
            setFlash('success', 'Anecdote enregistrée.');
        } else {
            throw new InvalidArgumentException('Action inconnue.');
        }
        redirectTo($url.'&id='.$id);
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    }
}

$csrf = (new CsrfProtectionService())->renderTokenField();
ob_start();
?>
<form method="get" class="d-flex flex-wrap gap-2 align-items-center mb-3">
    <label for="god">Divinité</label>
    <select id="god" name="god" class="form-select w-auto">
        <?php foreach ($gods as $key=>$name): ?>
            <option value="<?= (int) $key ?>" <?= $god === (int) $key ? 'selected' : '' ?>><?= e($name) ?></option>
        <?php endforeach ?>
    </select>
    <button class="btn btn-primary">Afficher</button>
    <a class="btn btn-outline-primary" href="<?= e($url) ?>">Nouvelle anecdote</a>
</form>
<?php if ($error !== ''): ?><p class="alert alert-warning" role="alert"><?= e($error) ?></p><?php endif ?>
<div class="row g-3">
    <div class="col-lg-5">
        <section class="card card-body">
            <h2 class="h5">Anecdotes de <?= e($gods[$god]) ?></h2>
            <?php if (!$catalogue): ?>
                <p>Aucune anecdote enregistrée.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead><tr><th>Ordre</th><th>Titre</th><th>Seuil</th><th>Diffusion</th></tr></thead>
                        <tbody>
                        <?php foreach ($catalogue as $key=>$row): ?>
                            <tr <?= $id === (int) $key ? 'class="table-active"' : '' ?>>
                                <td><?= (int) $row['display_order'] ?></td>
                                <td class="text-break"><a href="<?= e($url.'&id='.$key) ?>"><?= e($row['title']) ?></a></td>
                                <td><?= (int) $row['threshold'] ?></td>
                                <td><?= $row['published'] ? 'Publiée' : 'Hors diffusion' ?></td>
                            </tr>
                        <?php endforeach ?>
                        </tbody>
                    </table>
                </div>
                <p class="small mb-0">Sélectionnez un titre pour le modifier. Les positions les plus basses apparaissent en premier. À position égale, la plus ancienne anecdote passe en premier.</p>
            <?php endif ?>
        </section>
    </div>
    <div class="col-lg-7">
        <section class="card card-body">
            <h2 class="h5"><?= $id ? 'Modifier l’anecdote' : 'Nouvelle anecdote' ?></h2>
            <form id="revelation-editor" method="post" enctype="multipart/form-data" action="<?= e($editUrl) ?>">
                <?= $csrf ?>
                <input type="hidden" name="operation" value="save">
                <label class="form-label w-100">Titre
                    <input class="form-control" name="title" maxlength="160" required value="<?= e($entry['title']) ?>">
                </label>
                <div class="row">
                    <label class="col-sm-6 form-label">Seuil d’affinité inclus
                        <input class="form-control" type="number" name="threshold" required value="<?= e($entry['threshold']) ?>">
                    </label>
                    <label class="col-sm-6 form-label">Position
                        <input class="form-control" type="number" name="display_order" min="0" max="999999" required value="<?= e($entry['display_order']) ?>">
                    </label>
                </div>
                <label class="form-label w-100">Récit
                    <textarea class="form-control" name="body" rows="8" maxlength="15000" required><?= e($entry['body']) ?></textarea>
                </label>
                <label class="form-label w-100">Illustration facultative (JPEG, PNG ou WebP, 2 Mo maximum)
                    <input class="form-control" type="file" name="illustration" accept="image/jpeg,image/png,image/webp">
                </label>
                <?php if ($hasImage): ?>
                    <label class="d-block mb-2"><input type="checkbox" name="remove_image" value="1"> Retirer l’illustration actuelle</label>
                <?php endif ?>
                <label class="form-label w-100">Texte alternatif requis pour toute illustration
                    <input class="form-control" name="image_alt" maxlength="255" value="<?= e($entry['image_alt']) ?>">
                </label>
                <details id="revelation-preview" class="border rounded p-3 my-3 text-break" open>
                    <summary>Prévisualisation</summary>
                    <h3 class="h5 mt-3"></h3>
                    <img alt="" class="img-fluid mb-2" style="width:min(100%,360px);aspect-ratio:1;object-fit:contain;background:#f4ead8" hidden
                         data-original="<?= $hasImage ? e($editUrl.'&image=1') : '' ?>">
                    <p class="mb-0" style="white-space:pre-wrap"></p>
                </details>
                <button class="btn btn-primary"><?= $id ? 'Enregistrer les modifications' : 'Créer le brouillon' ?></button>
            </form>
            <?php if ($id): ?>
                <form method="post" action="<?= e($editUrl) ?>" class="mt-3 border-top pt-3">
                    <?= $csrf ?>
                    <p>La publication ou une baisse du seuil débloque le récit pour les personnages dont le record suffit. Le retrait empêche les nouveaux déblocages. Les lecteurs qui ont acquis le récit conservent l’accès à sa dernière version enregistrée.</p>
                    <button class="btn btn-outline-primary" name="operation" value="<?= $entry['published'] ? 'withdraw' : 'publish' ?>">
                        <?= $entry['published'] ? 'Retirer de la diffusion' : 'Publier la version enregistrée' ?>
                    </button>
                </form>
            <?php endif ?>
        </section>
    </div>
</div>
<script>
(() => {
    const form = document.querySelector('#revelation-editor');
    const preview = document.querySelector('#revelation-preview');
    const image = preview.querySelector('img');
    let url;
    function update() {
        const fields = form.elements;
        const title = fields.namedItem('title').value;
        preview.querySelector('h3').textContent = title ? fields.display_order.value + ' - ' + title : '';
        preview.querySelector('p').textContent = fields.namedItem('body').value;
        const source = fields.remove_image?.checked ? '' : (url || image.dataset.original);
        if (source && image.getAttribute('src') !== source) image.src = source;
        image.hidden = !source;
        image.alt = fields.image_alt.value;
        fields.image_alt.required = Boolean(source);
    }
    form.elements.illustration.addEventListener('change', event => {
        if (url) URL.revokeObjectURL(url);
        const file = event.target.files[0];
        url = file ? URL.createObjectURL(file) : null;
        if (file && form.elements.remove_image) form.elements.remove_image.checked = false;
        update();
    });
    form.addEventListener('input', update);
    update();
})();
</script>
<?php
echo admin_layout('Révélations', (string) ob_get_clean(), [
    'intro'=>'Chaque anecdote se débloque définitivement dès que le personnage a atteint le seuil indiqué avec ce Dieu.',
]);
