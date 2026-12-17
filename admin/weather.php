<?php
/**
 * Weathers (admin → Le monde → Météo): the list the plans choose from, and
 * the marks meteo_<code> Tiled paints by zone.
 */

require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\CsrfProtectionService;
use App\Service\Map\WeatherService;
use App\Service\TileCatalogService;
use App\View\WeatherView;

$csrf = new CsrfProtectionService();
$weathers = new WeatherService();

if (isset($_POST['weather_save'])) {
    handleAdminPost('weather.php', static function () use ($weathers): string {
        $code = trim((string) ($_POST['code'] ?? ''));
        if (isset($_POST['new']) && $weathers->byCode($code) !== null) {
            throw new InvalidArgumentException('Le code « ' . $code . ' » existe déjà.');
        }
        $inTiled = $weathers->save(
            $code,
            (string) ($_POST['label'] ?? ''),
            (string) ($_POST['image'] ?? ''),
            (string) ($_POST['direction'] ?? ''),
            (float) str_replace(',', '.', (string) ($_POST['seconds'] ?? 0))
        );

        return 'Météo enregistrée.' . ($inTiled ? '' : ' Le serveur n\'a pas pu créer son icône. Pour utiliser cette météo dans Tiled, ajoutez une image de 50 × 50 pixels nommée « '
            . WeatherService::MARK_PREFIX . $code . ' » dans Tuiles & images, couche Marques.');
    });
}
if (isset($_POST['weather_delete'])) {
    handleAdminPost('weather.php', static function () use ($weathers): string {
        $weathers->delete((string) ($_POST['code'] ?? ''));

        return 'Météo supprimée.';
    });
}

$images = [];
foreach ((new TileCatalogService())->backgroundChoices() as $path) {
    $images[$path] = pathinfo($path, PATHINFO_FILENAME);
}
$usage = $weathers->usage();

/** @param array{code: string, label: string, image: string, direction: string, seconds: float}|null $weather null for the creation form */
$form = static function (?array $weather) use ($csrf, $images): string {
    $image = $weather['image'] ?? '';
    // A saved image outside the list stays selectable
    $choices = $images + ($image !== '' ? [$image => $image] : []);

    return '<form method="post" class="d-flex flex-wrap align-items-end gap-2 mb-0">' . $csrf->renderTokenField()
        . ($weather === null
            ? '<input type="hidden" name="new" value="1">'
                . formField('Code', formInput('code', '', 'required pattern="[a-z0-9_]+" maxlength="50" placeholder="pluie_fine" style="width:10em"'), 'mb-0')
            : '<input type="hidden" name="code" value="' . e($weather['code']) . '">')
        . formField('Nom', formInput('label', $weather['label'] ?? '', 'required maxlength="100" style="width:14em"'), 'mb-0')
        . formField('Image', formSelect('image', $choices, $image !== '' ? $image : null, $weather === null ? '(choisir)' : null, 'required style="width:12em"'), 'mb-0')
        . formField('Défilement', formSelect('direction', WeatherService::DIRECTIONS, $weather['direction'] ?? WeatherService::STILL), 'mb-0')
        . formField('Durée (s)', formInput('seconds', (string) ($weather['seconds'] ?? 0), 'type="number" min="0" max="600" step="any" style="width:6em"'
            . ' title="Durée d\'un défilement complet de l\'image. Plus elle est courte, plus la météo est rapide. Inutile pour une météo immobile."'), 'mb-0')
        . '<button class="btn btn-sm btn-primary" name="weather_save" value="1">' . ($weather === null ? 'Créer' : 'Enregistrer') . '</button>'
        . '</form>';
};

$rows = [];
foreach ($weathers->all() as $code => $weather) {
    $used = $usage[$code] ?? WeatherService::UNUSED;
    $problems = ($weathers->hasImage($weather['image']) ? '' : '<span class="badge badge-danger" title="' . e($weather['image']) . '">image introuvable</span> ')
        . ($weathers->hasIcon($code) ? '' : '<span class="badge badge-warning" title="Tiled a besoin d\'une icône pour cette météo. Enregistrez-la pour la créer.">sans icône</span>');

    $rows[] = '<tr>'
        . '<td><div class="weather-preview checker">' . WeatherView::render($weather) . '</div></td>'
        . '<td><code>' . e($code) . '</code><br>' . $problems . '</td>'
        . '<td>' . $form($weather) . '</td>'
        . '<td>' . ($used['plans'] !== [] ? '<span title="' . e(implode(', ', $used['plans'])) . '">' . count($used['plans']) . ' plan(s)</span><br>' : '')
            . ($used['biomes'] !== [] ? '<span title="' . e(implode(', ', $used['biomes'])) . '">' . count($used['biomes']) . ' biome(s)</span><br>' : '')
            . ($used['cells'] > 0 ? $used['cells'] . ' case(s)' : '') . '</td>'
        . '<td>' . ($used === WeatherService::UNUSED
            ? '<form method="post" class="mb-0">' . $csrf->renderTokenField() . '<input type="hidden" name="code" value="' . e($code) . '">'
                . '<button class="btn btn-sm btn-outline-danger" name="weather_delete" value="1" data-confirm="' . e('Supprimer la météo « ' . $weather['label'] . ' » ?') . '">Supprimer</button></form>'
            : '') . '</td>'
        . '</tr>';
}

echo admin_layout('Météo', '<style>.weather-preview{position:relative;width:150px;height:100px;overflow:hidden;border-radius:4px}</style>'
    . formCard('Nouvelle météo', $form(null))
    . '<div class="d-flex align-items-center gap-2 mb-2"><span>Aperçu</span>' . groundPreviewSelect() . '</div>'
    . renderTable(['Aperçu', 'Code', 'Réglages', 'Utilisée par', ''], $rows), [
        'intro' => 'Une météo est une image qui recouvre tout le damier, sauf sous terre. Pour en donner une à un plan,'
            . ' ouvrez la fiche du plan dans la page <a href="/admin/plans.php">Plans</a>.<br>'
            . 'Un biome peut avoir la sienne : page <a href="/admin/biomes.php">Biomes</a>, lien « Météo, entrée et sortie » du type.<br>'
            . 'Pour changer la météo d\'une partie du plan seulement, ouvrez sa carte dans Tiled et posez la marque de cette météo'
            . ' (<code>meteo_rain</code> pour le code <code>rain</code>) sur les cases voulues.<br>'
            . 'Les joueurs lisent le nom de la météo sous le damier, quand ils n\'ont sélectionné aucune case.',
    ]);
