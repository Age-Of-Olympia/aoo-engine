<?php
/**
 * Admin dashboard: the entry page, plus the settings that hold for the
 * whole game.
 *
 * Each setting is one form, posted here and redirected after (CSRF, PRG:
 * a refresh must not resubmit), and stored in admin_settings through
 * AdminSettingsService:
 *   - World (SeasonService, PlanService): current season, main plan
 *     carrying the world map, plan the dead land on.
 *   - Date format (DateFormatService): followed by every display going
 *     through format(); legacy date() calls move over as they are touched.
 *   - Life of a harvestable resource (HarvestDefaultsService): a default
 *     read at creation, never applied back to placed types.
 *   - Minimum Tiled extension version (TiledExtensionService): raising it
 *     after an extension release is an edit here, not a deployment.
 *
 * A setting that belongs to a map goes on that map's page, not here: cell
 * shade lives in Cartes → Ombres (admin/tile-shade.php).
 *
 * The banners above the forms watch what would otherwise break in
 * silence — a plan carrying resources with no yields, a table left over
 * from a finished chantier.
 */

require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/layout.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Service\AdminAuthorizationService;
use App\Service\AdminSettingsService;
use App\Service\CsrfProtectionService;
use App\Service\DateFormatService;
use App\Service\GameLanguageService;
use App\Service\EffectService;
use App\Service\Map\HarvestDefaultsService;
use App\Service\PlanService;
use App\Service\PlayerCaracsService;
use App\Service\SeasonService;
use App\Service\TiledExtensionService;

$csrf = new CsrfProtectionService();
$dateFormat = new DateFormatService();
$gameLanguage = new GameLanguageService();
$harvestDefaults = new HarvestDefaultsService();
$decayDefaults = new \App\Service\Decay\DecayDefaultsService();
$repairSettings = new \App\Service\AdminSettingsService();
$seasonService = new SeasonService();
$tiledExtension = new TiledExtensionService();

/* Each form posts its own marker field; the first one present picks the
 * setting saved. */
$settingForms = [
    'world_settings' => function () use ($seasonService): string {
        $season = (int) ($_POST['game_season'] ?? 0);
        if ($season < 1) {
            throw new \RuntimeException('Saison invalide (numéro attendu, 1 ou plus).');
        }

        // Both slugs must be real plans: the world map and the death
        // teleport point at them.
        $settings = new AdminSettingsService();
        foreach ([PlanService::SETTING_WORLD => 'plan principal', PlanService::SETTING_DEATH => 'plan des morts'] as $key => $label) {
            $slug = trim((string) ($_POST[$key] ?? ''));
            if (!plans()->exists($slug)) {
                throw new \RuntimeException("Plan inconnu pour le {$label} : {$slug}");
            }
            $settings->set($key, $slug);
        }

        // Empty = no effect on death; otherwise a catalog effect
        $deathEffect = trim((string) ($_POST[EffectService::SETTING_DEATH_EFFECT] ?? ''));
        if ($deathEffect !== '' && !(new EffectService())->exists($deathEffect)) {
            throw new \RuntimeException("Effet inconnu pour la mort : {$deathEffect}");
        }
        $settings->set(EffectService::SETTING_DEATH_EFFECT, $deathEffect);

        $seasonService->setCurrent($season);
        PlanService::forget();

        return 'Réglages du monde enregistrés.';
    },
    'repair_full_share' => function () use ($repairSettings): string {
        foreach (array_keys(\App\Service\RepairService::SETTINGS) as $name) {
            $percent = max(0, (int) ($_POST[$name] ?? 0));
            $repairSettings->set($name, (string) ($name === 'recycle_share' ? min(100, $percent) : $percent));
        }

        return 'Atelier : réglages enregistrés.';
    },
    'reassign_settings' => function (): string {
        $free = isset($_POST[PlayerCaracsService::SETTING_FREE_REASSIGN]);
        (new AdminSettingsService())->set(PlayerCaracsService::SETTING_FREE_REASSIGN, $free ? '1' : '0');

        return $free ? 'Réassignation gratuite activée.' : 'Réassignation au prix normal.';
    },
    'harvest_default_pv' => function () use ($harvestDefaults): string {
        $harvestDefaults->setPv((int) $_POST['harvest_default_pv']);

        return 'Points de vie par défaut d\'une ressource : ' . $harvestDefaults->pv() . '.';
    },
    'loot_rules' => function (): string {
        $rules = new \App\Service\LootRulesService();
        foreach (array_keys(\App\Service\LootRulesService::DEFAULTS) as $name) {
            $rules->set($name, (int) ($_POST[$name] ?? 0));
        }

        return 'Butin : réglages enregistrés.';
    },
    'fall_rules' => function (): string {
        $rules = new \App\Service\Map\FallRulesService();
        foreach (array_keys(\App\Service\Map\FallRulesService::DEFAULTS) as $name) {
            $rules->set($name, (int) ($_POST[$name] ?? 0));
        }

        return 'Chutes : réglages enregistrés.';
    },
    'decay_rate_default' => function () use ($decayDefaults): string {
        $decayDefaults->setRate((int) $_POST['decay_rate_default']);
        $decayDefaults->setGraceTurns((int) ($_POST['decay_grace_turns'] ?? 0));

        return 'Décrépitude : ' . $decayDefaults->rate() . ' PV par tour après '
            . $decayDefaults->graceTurns() . ' tour(s) sans usage.';
    },
    'tiled_min_extension' => function () use ($tiledExtension): string {
        $tiledExtension->setMinimum((string) $_POST['tiled_min_extension']);

        return 'Extension Tiled : version minimale portée à ' . $tiledExtension->minimum() . '.';
    },
    'import_bundle_max_mb' => function (): string {
        $mb = (int) $_POST['import_bundle_max_mb'];
        if ($mb < 1) {
            throw new \RuntimeException('Taille invalide (1 Mo ou plus).');
        }
        (new AdminSettingsService())->set('import_bundle_max_mb', (string) $mb);

        return 'Import de bundle : taille maximale portée à ' . $mb . ' Mo.';
    },
    'date_format' => function () use ($dateFormat): string {
        $dateFormat->set((string) $_POST['date_format']);

        return 'Format des dates enregistré.';
    },
    'game_language' => function () use ($gameLanguage): string {
        $gameLanguage->set((string) $_POST['game_language']);

        return 'Langue du jeu enregistrée.';
    },
];
/* The settings hold for the whole game: an admin sees the alerts, only a
 * super-admin changes what is below them. */
$canChangeSettings = AdminAuthorizationService::isSuperAdmin();

foreach ($settingForms as $marker => $save) {
    if ($canChangeSettings && isset($_POST[$marker])) {
        handleAdminPost('/admin/index.php', $save);
    }
}

$today = date('Y-m-d');

ob_start();
?>

<div class="container">

    <?php
    /* Ce qui casse en silence si personne ne regarde : un plan qui porte des
       ressources sans rendement réglé n'en donne aucune. Le tableau de bord le
       dit, faute de quoi il faudrait penser à ouvrir la bonne page. */
    $missingYields = (new \App\Service\Map\HarvestCatalogService())->plansMissingYields();
    ?>
    <?php if ($missingYields !== []): ?>
        <div class="alert alert-danger mt-3">
            <strong>Fouiller ne rapporte rien sur <?= count($missingYields) ?> plan(s).</strong>
            Ils contiennent des ressources récoltables dont le type n'a aucun rendement défini.
            <a href="/admin/harvest-seed.php" class="alert-link">Régler les rendements</a>.
        </div>
    <?php endif; ?>

    <?php foreach ([plans()->worldPlan() => 'Le plan principal', plans()->deathPlan() => 'Le plan des morts'] as $slug => $role): ?>
        <?php if (!plans()->exists($slug)): ?>
            <div class="alert alert-danger mt-3">
                <strong><?= e($role) ?> « <?= e($slug) ?> » n'a pas de configuration.</strong>
                Choisissez un plan existant dans les réglages du monde, ou créez ce plan.
            </div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($canChangeSettings): ?>
    <div class="row mt-3">
    <div class="col-md-6">
    <div class="card">
        <div class="card-header"><strong>Réglages du monde</strong></div>
        <div class="card-body">
            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <input type="hidden" name="world_settings" value="1">
                <?php
                // Every configured plan except the ephemeral tutorial
                // instances, labeled with its season.
                $planChoices = [];
                foreach (plans()->all() as $slug => $planData) {
                    if (str_starts_with($slug, 'tut_')) {
                        continue;
                    }
                    $seasonLabel = isset($planData->season) ? 'S' . $planData->season : 'toutes saisons';
                    $planChoices[$slug] = ($planData->name ?? $slug) . ' (' . $slug . ') — ' . $seasonLabel;
                }
                ?>
                <div class="d-flex gap-3 flex-wrap align-items-end">
                    <div>
                        <label class="form-label mb-0">Saison courante</label><br />
                        <input type="number" name="game_season" min="1" step="1" class="form-select" style="max-width: 100px;"
                               value="<?= (int) $seasonService->current() ?>" />
                    </div>
                    <div>
                        <label class="form-label mb-0">Plan principal (carte du monde)</label>
                        <select name="<?= e(PlanService::SETTING_WORLD) ?>" class="form-select" style="max-width: 340px;">
                            <?= renderSelectOptions($planChoices, plans()->worldPlan()) ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label mb-0">Plan des morts</label>
                        <select name="<?= e(PlanService::SETTING_DEATH) ?>" class="form-select" style="max-width: 340px;">
                            <?= renderSelectOptions($planChoices, plans()->deathPlan()) ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label mb-0">Effet reçu à la mort</label>
                        <select name="<?= e(EffectService::SETTING_DEATH_EFFECT) ?>" class="form-select" style="max-width: 340px;">
                            <?= renderSelectOptions((new \App\Action\Schema\OptionCatalog())->effects(), $repairSettings->get(EffectService::SETTING_DEATH_EFFECT), 'Aucun') ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <small class="form-text text-muted">
                    La saison courante est la saison par défaut des listes de plans (carte du monde,
                    pages Cartes). Le plan principal est celui de la carte du monde ; les personnages
                    morts sont envoyés sur le plan des morts. Un plan référencé ici ne peut pas être supprimé.
                    L'effet reçu à la mort ne touche que les personnages des joueurs : intensité et durée
                    (en tours) valent le rang du personnage avant sa mort.
                </small>
            </form>
        </div>
    </div>

    </div>
    <div class="col-md-6">
    <div class="card">
        <div class="card-header"><strong>Options générales</strong></div>
        <div class="card-body">
            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <label class="form-label mb-0">Format d'affichage des dates dans le jeu</label>
                <div class="d-flex gap-2 align-items-center">
                    <select name="date_format" class="form-select" style="max-width: 340px;">
                        <?= renderSelectOptions(DateFormatService::FORMATS, $dateFormat->current()) ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <div class="form-text">
                    Aujourd'hui s'affiche : « <?= e($dateFormat->format($today)) ?> ».
                    Sert aux dates affichées aux joueurs (chroniques de l'accueil…) ;
                    la saisie dans l'admin reste en JJ/MM/AAAA.
                   <code class="tech-name">DateFormatService</code>
                </div>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <label class="form-label mb-0">Langue du jeu</label>
                <div class="d-flex gap-2 align-items-center">
                    <select name="game_language" class="form-select" style="max-width: 340px;">
                        <?= renderSelectOptions(GameLanguageService::LANGUAGES, $gameLanguage->current()) ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <div class="form-text">
                    Déclarée par chaque page du jeu.
                   <code class="tech-name">GameLanguageService</code>
                </div>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <label class="form-label mb-0">Points de vie d'une ressource récoltable</label>
                <div class="d-flex gap-2 align-items-center">
                    <input type="number" name="harvest_default_pv" min="1" max="10000"
                           class="form-select" style="max-width: 120px;"
                           value="<?= (int) $harvestDefaults->pv() ?>" />
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <small class="form-text text-muted">
                    Nombre de coups pour abattre un arbre. Valeur par défaut à la
                    <strong>création</strong> d'un type récoltable ; un type existant conserve sa valeur.
                </small>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <input type="hidden" name="loot_rules" value="1" />
                <label class="form-label mb-0">Butin à la mort</label>
                <?php $lootRules = new \App\Service\LootRulesService(); ?>
                <?php foreach ([
                    \App\Service\LootRulesService::DEFAULT_CHANCE => '% : chance par défaut qu\'un objet tombe',
                    \App\Service\LootRulesService::PLAYER_EQUIPPED_SHARE => '% de cette chance pour un objet équipé (joueur)',
                    \App\Service\LootRulesService::NPC_CARRIED_CHANCE => '% : objet non équipé d\'un PNJ',
                    \App\Service\LootRulesService::NPC_EQUIPPED_CHANCE => '% : objet équipé d\'un PNJ',
                ] as $name => $label): ?>
                    <div class="d-flex gap-2 align-items-center">
                        <input type="number" name="<?= $name ?>" min="0" max="100"
                               class="form-select" style="max-width: 100px;"
                               value="<?= $lootRules->get($name) ?>" />
                        <span class="text-muted"><?= e($label) ?></span>
                    </div>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-sm btn-primary mt-2">Enregistrer</button>
                <small class="form-text text-muted">
                    À la mort d'un <strong>joueur</strong>, chaque objet tombe selon sa chance : celle de
                    l'objet (menu des objets), sinon la chance par défaut. Un objet équipé n'en garde que
                    le pourcentage indiqué : avec 30 % et 50 %, une épée équipée tombe 15 fois sur 100.
                    Pour un <strong>PNJ</strong>, seules les deux dernières valeurs comptent, quelle que
                    soit la chance de l'objet. Un coffre détruit répand son contenu selon la chance des
                    objets, comme un joueur.
                </small>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <input type="hidden" name="fall_rules" value="1" />
                <label class="form-label mb-0">Chutes</label>
                <?php $fallRules = new \App\Service\Map\FallRulesService(); ?>
                <?php foreach ([
                    \App\Service\Map\FallRulesService::DAMAGE_PER_LEVEL => 'dégâts par niveau de chute',
                    \App\Service\Map\FallRulesService::LANDED_ON => '% des dégâts pour celui qui reçoit le personnage, en moins pour celui qui tombe',
                ] as $name => $label): ?>
                    <div class="d-flex gap-2 align-items-center">
                        <input type="number" name="<?= $name ?>" min="0" max="1000"
                               class="form-select" style="max-width: 100px;"
                               value="<?= $fallRules->get($name) ?>" />
                        <span class="text-muted"><?= e($label) ?></span>
                    </div>
                <?php endforeach; ?>
                <button type="submit" class="btn btn-sm btn-primary mt-2">Enregistrer</button>
                <small class="form-text text-muted">
                    Avec le module « Niveaux : chutes ». Le personnage subit ces dégâts par niveau, moins un jet
                    d'Agilité et son Endurance : avec 40, une chute de 1 niveau fait peu de mal à un personnage agile,
                    2 niveaux font très mal, 3 laissent rarement debout, 4 tuent. Les effets portés modifient ensuite
                    les dégâts (champ « Dégâts de chute » d'un effet : Léger à 50 % les divise par deux).
                    Tomber sur quelqu'un partage les dégâts : avec 50 %, chacun en prend la moitié.
                </small>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <label class="form-label mb-0">Décrépitude des constructions</label>
                <div class="d-flex gap-2 align-items-center flex-wrap">
                    <input type="number" name="decay_rate_default" min="1" max="1000"
                           class="form-select" style="max-width: 100px;"
                           value="<?= (int) $decayDefaults->rate() ?>" />
                    <span class="text-muted">PV par tour, après</span>
                    <input type="number" name="decay_grace_turns" min="0" max="1000"
                           class="form-select" style="max-width: 100px;"
                           value="<?= (int) $decayDefaults->graceTurns() ?>" />
                    <span class="text-muted">tour(s) sans usage</span>
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <small class="form-text text-muted">
                    Les constructions des <strong>joueurs</strong> se dégradent ; celles posées avec Tiled, non.
                    Utiliser une construction repousse le début de l'usure ; marcher sur une route la
                    répare. Un mur ne s'entretient qu'en le réparant. Un type peut définir ses propres
                    valeurs. À zéro PV, la construction est détruite.
                    <strong>Lu à chaque usage</strong> : un changement s'applique progressivement,
                    sans migration.
                </small>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <label class="form-label mb-0">Atelier : réparation et recyclage</label>
                <?php $repairField = static function (string $name, string $label) use ($repairSettings): void { ?>
                    <div class="d-flex gap-2 align-items-center">
                        <input type="number" name="<?= $name ?>" min="0" max="1000"
                               class="form-select" style="max-width: 100px;"
                               value="<?= (int) $repairSettings->get($name, (string) \App\Service\RepairService::SETTINGS[$name]) ?>" />
                        <span class="text-muted"><?= $label ?></span>
                    </div>
                <?php }; ?>
                <?php $repairField('repair_full_share', '% de la valeur de l\'objet pour le réparer à 1 PV (au prorata des PV manquants)'); ?>
                <?php $repairField('repair_gold_margin', '% de la facture (ressources + ressource raciale) quand tout est payé en or'); ?>
                <?php $repairField('recycle_share', '% des ingrédients rendus au recyclage d\'un objet brisé (100 au maximum)'); ?>
                <button type="submit" class="btn btn-sm btn-primary mt-2">Enregistrer</button>
                <small class="form-text text-muted">
                    Prix des ressources : le prix de chaque objet<code class="tech-name">price</code>.
                    Points de vie d'un objet : sa durabilité maximale<code class="tech-name">durability_max</code>.
                    <strong>Lu à chaque devis.</strong>
                </small>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <input type="hidden" name="reassign_settings" value="1" />
                <label class="form-label mb-0">École de guerre : réassignation</label>
                <div class="d-flex gap-2 align-items-center">
                    <div class="form-check mb-0">
                        <input type="checkbox" class="form-check-input" id="reassign-free"
                               name="<?= PlayerCaracsService::SETTING_FREE_REASSIGN ?>"
                               <?= (new AdminSettingsService())->get(PlayerCaracsService::SETTING_FREE_REASSIGN) === '1' ? 'checked' : '' ?> />
                        <label class="form-check-label" for="reassign-free">Réassignation gratuite</label>
                    </div>
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <small class="form-text text-muted">
                    Cochée : réassigner un rang ne coûte aucune pièce d'or, par exemple en début de saison.
                    Décochée : le joueur paie le prix du rang.
                </small>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <label class="form-label mb-0">Version minimale de l'extension Tiled</label>
                <div class="d-flex gap-2 align-items-center">
                    <input type="text" name="tiled_min_extension" pattern="v?[0-9]+(\.[0-9]+){0,2}"
                           class="form-select" style="max-width: 120px;"
                           value="<?= e($tiledExtension->minimum()) ?>" />
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <small class="form-text text-muted">
                    Les extensions plus anciennes que ce numéro sont refusées par les endpoints Tiled, avec un
                    message qui indique quoi télécharger : une extension trop ancienne utilise un protocole
                    différent et produit des erreurs silencieuses. À relever <strong>après</strong> la publication de la
                    <a href="<?= e(TiledExtensionService::DOWNLOAD_URL) ?>">release correspondante</a>,
                    jamais avant : tant que le zip n'est pas en ligne, tout le monde est bloqué.
                    Avant la v<?= e(TiledExtensionService::FIRST_VERSIONED) ?>, une extension
                    n'annonçait pas sa version : elle est refusée dans tous les cas.
                </small>
            </form>

            <hr />

            <form method="post" action="index.php">
                <?= $csrf->renderTokenField() ?>
                <label class="form-label mb-0">Taille maximale d'un bundle importé (Mo)</label>
                <div class="d-flex gap-2 align-items-center">
                    <input type="number" name="import_bundle_max_mb" min="1" step="1"
                           class="form-select" style="max-width: 120px;"
                           value="<?= (int) (new AdminSettingsService())->get('import_bundle_max_mb', '200') ?>" />
                    <button type="submit" class="btn btn-sm btn-primary">Enregistrer</button>
                </div>
                <small class="form-text text-muted">
                    Taille maximale du fichier .json accepté par Administration → Import / export.
                    Le serveur accepte au plus <?= e(iniSizeLabel((string) ini_get('upload_max_filesize'))) ?> par fichier
                   <code class="tech-name">upload_max_filesize</code> et
                    <?= e(iniSizeLabel((string) ini_get('post_max_size'))) ?> par envoi
                   <code class="tech-name">post_max_size</code> ; un réglage plus élevé n'a pas d'effet.
                </small>
            </form>
        </div>
    </div>
    </div>
    </div>
    <?php endif; ?>

</div>

<?php
$content = ob_get_clean();
echo admin_layout('Tableau de bord', $content, [
    'intro' => $canChangeSettings
        ? 'Ce qui demande votre attention, puis les réglages qui valent pour tout le jeu.'
        : 'Ce qui demande votre attention. Les réglages du jeu sont réservés aux super-admins.',
]);
