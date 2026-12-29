<?php
/**
 * Admin dashboard: the entry page, plus the settings that hold for the
 * whole game.
 *
 * One form carries every setting, posted here and redirected after (CSRF,
 * PRG: a refresh must not resubmit), saved in one transaction, and stored
 * in admin_settings through AdminSettingsService:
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

/* One save per setting group, all run by the page's single form */
$settingForms = [
    'world_settings' => function () use ($seasonService): string {
        $season = (int) ($_POST['game_season'] ?? 0);
        if ($season < 1) {
            throw new \RuntimeException('Saison invalide (numéro attendu, 1 ou plus).');
        }

        // Both slugs must be real plans: the world map and the death
        // teleport point at them.
        $settings = new AdminSettingsService();
        // Unchanged, a missing plan stays as it is (the banner above says so) and blocks nothing else
        $current = [PlanService::SETTING_WORLD => plans()->worldPlan(), PlanService::SETTING_DEATH => plans()->deathPlan()];
        foreach ([PlanService::SETTING_WORLD => 'plan principal', PlanService::SETTING_DEATH => 'plan des morts'] as $key => $label) {
            $slug = trim((string) ($_POST[$key] ?? ''));
            if ($slug === $current[$key]) {
                continue;
            }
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
        $settings->set(
            EffectService::SETTING_DEATH_EFFECT_DEGRESSIVE,
            isset($_POST[EffectService::SETTING_DEATH_EFFECT_DEGRESSIVE]) ? '1' : '0'
        );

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
    'death_arrival' => function (): string {
        $keys = [\App\Service\DeathArrivalService::LEVEL, \App\Service\DeathArrivalService::CENTER_X, \App\Service\DeathArrivalService::CENTER_Y,
            \App\Service\DeathArrivalService::MIN, \App\Service\DeathArrivalService::MAX];
        (new \App\Service\DeathArrivalService())->save(array_map('strval', array_intersect_key($_POST, array_flip($keys))));

        return 'Arrivée des morts enregistrée.';
    },
    'death_screen' => function (): string {
        $keys = [\App\Service\DeathScreenTextService::LEAD, \App\Service\DeathScreenTextService::GUIDE, \App\Service\DeathScreenTextService::FATE_LOW,
            \App\Service\DeathScreenTextService::FATE_HIGH, \App\Service\DeathScreenTextService::FATE_RANK];
        (new \App\Service\DeathScreenTextService())->save(array_map('strval', array_intersect_key($_POST, array_flip($keys))));

        return 'Écran de mort enregistré.';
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
    'decay_perfect_turns' => function () use ($decayDefaults): string {
        // An emptied field keeps its figure: read as 0, it would make constructions collapse at once.
        $posted = static fn (string $field, int $current): int =>
            is_numeric($_POST[$field] ?? null) ? (int) $_POST[$field] : $current;
        $curve = $decayDefaults->curve();
        $decayDefaults->setCurve(new \App\Service\Decay\DecayCurve(
            $posted('decay_perfect_turns', $curve->perfect),
            $posted('decay_slow_turns', $curve->slow),
            $posted('decay_steady_turns', $curve->steady),
            $posted('decay_blocked_turns', $curve->blocked)
        ));
        $decayDefaults->setGraceTurns($posted('decay_grace_turns', $decayDefaults->graceTurns()));
        $decayDefaults->setRate($posted('decay_rate_default', $decayDefaults->rate()));

        return 'Décrépitude : réglages enregistrés.';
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

if ($canChangeSettings && isset($_POST['settings_save'])) {
    handleAdminPost('/admin/index.php', static function () use ($settingForms): string {
        // All or nothing: one refused value keeps every other setting as it was
        db()->transactional(static function () use ($settingForms): void {
            foreach ($settingForms as $save) {
                $save();
            }
        });

        return 'Réglages enregistrés.';
    });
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
    <?php
    // Every configured plan except the ephemeral tutorial instances, labeled with its season
    $planChoices = [];
    foreach (plans()->all() as $slug => $planData) {
        if (str_starts_with($slug, 'tut_')) {
            continue;
        }
        $planChoices[$slug] = ($planData->name ?? $slug) . ' (' . $slug . ') — ' . (isset($planData->season) ? 'S' . $planData->season : 'toutes saisons');
    }
    $settings = new AdminSettingsService();
    $lootRules = new \App\Service\LootRulesService();
    $fallRules = new \App\Service\Map\FallRulesService();

    /* One setting: a short label, its control, one line of help; the long
     * explanation goes in the label's tooltip */
    $row = static fn (string $label, string $control, string $help = '', string $more = ''): string => '<div class="settings-field">'
        . '<label' . ($more !== '' ? ' class="settings-more" title="' . e($more) . '"' : '') . '>' . e($label) . '</label>'
        . '<div>' . $control . '</div>'
        . ($help !== '' ? '<small class="text-muted">' . $help . '</small>' : '')
        . '</div>';
    $number = static fn (string $name, int $value, string $unit = '', string $attrs = 'min="0" max="1000"'): string => '<span class="settings-number">'
        . '<input type="number" name="' . e($name) . '" class="form-control form-control-sm" ' . $attrs . ' value="' . $value . '">'
        . ($unit !== '' ? '<span class="text-muted small">' . e($unit) . '</span>' : '') . '</span>';
    $select = static fn (string $name, array $choices, ?string $current, ?string $placeholder = null): string => '<select name="' . e($name) . '" class="form-select form-select-sm">'
        . renderSelectOptions($choices, $current, $placeholder) . '</select>';
    $card = static fn (string $title, string $body): string => '<div class="card settings-card"><div class="card-header py-2"><strong>' . e($title) . '</strong></div>'
        . '<div class="card-body py-2">' . $body . '</div></div>';
    $group = static fn (string $title): string => '<p class="settings-group">' . e($title) . '</p>';
    $decayCurve = $decayDefaults->curve();
    $phaseBounds = 'min="0" max="' . \App\Service\Decay\DecayDefaultsService::MAX_PHASE . '"';
    $repair = static fn (string $name): int => (int) $repairSettings->get($name, (string) \App\Service\RepairService::SETTINGS[$name]);
    ?>
    <form method="post" action="index.php" class="admin-batch mt-3">
        <?= $csrf->renderTokenField() ?>
        <div class="settings-grid">
        <?= $card('Monde',
            $row('Saison courante', $number('game_season', $seasonService->current(), '', 'min="1" step="1"'),
                '', 'La saison par défaut des listes de plans (carte du monde, pages Cartes).')
            . $row('Plan principal', $select(PlanService::SETTING_WORLD, $planChoices, plans()->worldPlan()),
                'Le plan de la carte du monde. On ne peut pas supprimer un plan choisi ici.')
            . $row('Plan des morts', $select(PlanService::SETTING_DEATH, $planChoices, plans()->deathPlan()),
                '', 'Les personnages morts sont envoyés sur ce plan.')
            . $row('Effet reçu à la mort', $select(EffectService::SETTING_DEATH_EFFECT, (new \App\Action\Schema\OptionCatalog())->effects(), $settings->get(EffectService::SETTING_DEATH_EFFECT), 'Aucun'),
                'Pour les personnages des joueurs. Intensité et durée : le rang du personnage avant sa mort.')
            . $row('Effet de mort dégressif', '<label class="d-flex align-items-center gap-1 mb-0"><input type="checkbox" name="' . e(EffectService::SETTING_DEATH_EFFECT_DEGRESSIVE) . '" value="1"'
                . ($settings->get(EffectService::SETTING_DEATH_EFFECT_DEGRESSIVE, '0') === '1' ? ' checked' : '') . '> Dégressif</label>',
                'Son intensité baisse de 1 à chaque tour.')) ?>
        <?= $card('Affichage',
            $row('Format des dates', $select('date_format', DateFormatService::FORMATS, $dateFormat->current()),
                'Aujourd\'hui : « ' . e($dateFormat->format($today)) . ' ».',
                'Sert aux dates affichées aux joueurs (chroniques de l\'accueil...) ; la saisie dans l\'admin reste en JJ/MM/AAAA.')
            . $row('Langue du jeu', $select('game_language', GameLanguageService::LANGUAGES, $gameLanguage->current()), '', 'Langue indiquée dans chaque page du jeu.')) ?>
        <?= $card('Outils',
            $row('Version minimale de l\'extension Tiled', '<input type="text" name="tiled_min_extension" pattern="v?[0-9]+(\.[0-9]+){0,2}" class="form-control form-control-sm settings-version" value="' . e($tiledExtension->minimum()) . '">',
                'Le jeu refuse les versions plus anciennes. À changer seulement <strong>après</strong> la <a href="' . e(TiledExtensionService::DOWNLOAD_URL) . '">publication de l\'extension</a>.',
                'Une extension trop ancienne ne parle pas le même protocole et provoque des erreurs sans message. Tant que le zip n\'est pas en ligne, plus personne ne peut utiliser Tiled. Les extensions antérieures à la v' . TiledExtensionService::FIRST_VERSIONED . ' n\'indiquent pas leur version : le jeu les refuse toujours.')
            . $row('Taille maximale d\'un bundle', $number('import_bundle_max_mb', (int) $settings->get('import_bundle_max_mb', '200'), 'Mo', 'min="1" step="1"'),
                'Le serveur accepte au plus ' . e(iniSizeLabel((string) ini_get('upload_max_filesize'))) . ' par fichier et ' . e(iniSizeLabel((string) ini_get('post_max_size'))) . ' par envoi.',
                'Pour le fichier .json de la page Administration → Import / export. Au-delà de la limite du serveur, ce réglage ne sert à rien.')) ?>
        <?= $card('Mort et chutes',
            $group('Butin à la mort')
            . $row('Chance par défaut', $number(\App\Service\LootRulesService::DEFAULT_CHANCE, $lootRules->get(\App\Service\LootRulesService::DEFAULT_CHANCE), '%', 'min="0" max="100"'),
                'Pour un objet qui n\'a pas sa propre chance.',
                'À la mort d\'un joueur, chaque objet tombe selon sa chance : celle de l\'objet (menu des objets), sinon la chance par défaut. Un coffre détruit répand son contenu de la même façon.')
            . $row('Objet équipé (joueur)', $number(\App\Service\LootRulesService::PLAYER_EQUIPPED_SHARE, $lootRules->get(\App\Service\LootRulesService::PLAYER_EQUIPPED_SHARE), '% de cette chance', 'min="0" max="100"'),
                '', 'Avec 30 % et 50 %, une épée équipée tombe 15 fois sur 100.')
            . $row('PNJ : non équipé', $number(\App\Service\LootRulesService::NPC_CARRIED_CHANCE, $lootRules->get(\App\Service\LootRulesService::NPC_CARRIED_CHANCE), '%', 'min="0" max="100"'),
                '', 'Pour un PNJ, seules ces deux valeurs comptent, quelle que soit la chance de l\'objet.')
            . $row('PNJ : équipé', $number(\App\Service\LootRulesService::NPC_EQUIPPED_CHANCE, $lootRules->get(\App\Service\LootRulesService::NPC_EQUIPPED_CHANCE), '%', 'min="0" max="100"'))
            . $group('Chutes')
            . $row('Dégâts par niveau', $number(\App\Service\Map\FallRulesService::DAMAGE_PER_LEVEL, $fallRules->get(\App\Service\Map\FallRulesService::DAMAGE_PER_LEVEL)),
                'Le jeu retire un jet d\'Agilité et l\'Endurance.',
                'Module « Niveaux : chutes ». Avec 40, une chute de 1 niveau fait peu de mal à un personnage agile, 2 niveaux font très mal, 3 laissent rarement debout, 4 tuent. Le champ « Dégâts de chute » d\'un effet modifie ensuite les dégâts.')
            . $group('Arrivée des morts')
            . $row('Niveau et centre', $number(\App\Service\DeathArrivalService::LEVEL, (int) $settings->get(\App\Service\DeathArrivalService::LEVEL, '0'), 'niveau', 'min="-20" max="20"')
                . ' ' . $number(\App\Service\DeathArrivalService::CENTER_X, (int) $settings->get(\App\Service\DeathArrivalService::CENTER_X, '0'), 'x', 'min="-999" max="999"')
                . ' ' . $number(\App\Service\DeathArrivalService::CENTER_Y, (int) $settings->get(\App\Service\DeathArrivalService::CENTER_Y, '0'), 'y', 'min="-999" max="999"'))
            . $row('Distance du centre', $number(\App\Service\DeathArrivalService::MIN, (int) $settings->get(\App\Service\DeathArrivalService::MIN, '0'), 'à', 'min="0" max="999"')
                . ' ' . $number(\App\Service\DeathArrivalService::MAX, (int) $settings->get(\App\Service\DeathArrivalService::MAX, '0'), 'cases', 'min="0" max="999"'),
                'Sur le plan des morts, le jeu pose le mort au hasard dans cette bande, loin de tout élément (lave…). Distance maximale à 0 : l\'arrivée d\'origine.')
            . $group('Écran de mort')
            . $row('Accroche', '<textarea name="' . \App\Service\DeathScreenTextService::LEAD . '" rows="2" class="form-control form-control-sm">' . e($settings->get(\App\Service\DeathScreenTextService::LEAD)) . '</textarea>',
                'Vide : l\'écran garde son texte d\'origine.')
            . $row('Conseils', '<textarea name="' . \App\Service\DeathScreenTextService::GUIDE . '" rows="3" class="form-control form-control-sm">' . e($settings->get(\App\Service\DeathScreenTextService::GUIDE)) . '</textarea>',
                'Un paragraphe par ligne.')
            . $row('Pour les rangs moins élevés', '<textarea name="' . \App\Service\DeathScreenTextService::FATE_LOW . '" rows="2" class="form-control form-control-sm">' . e($settings->get(\App\Service\DeathScreenTextService::FATE_LOW)) . '</textarea>')
            . $row('À partir du rang', $number(\App\Service\DeathScreenTextService::FATE_RANK, (int) $settings->get(\App\Service\DeathScreenTextService::FATE_RANK, '0'), '', 'min="0" max="99"')
                . '<textarea name="' . \App\Service\DeathScreenTextService::FATE_HIGH . '" rows="2" class="form-control form-control-sm mt-1">' . e($settings->get(\App\Service\DeathScreenTextService::FATE_HIGH)) . '</textarea>')
            . $row('Si on tombe sur quelqu\'un', $number(\App\Service\Map\FallRulesService::LANDED_ON, $fallRules->get(\App\Service\Map\FallRulesService::LANDED_ON), '% pour lui, en moins pour celui qui tombe'))) ?>
        <?= $card('Ressources et artisanat',
            $row('PV d\'une ressource', $number('harvest_default_pv', $harvestDefaults->pv(), '', 'min="1" max="10000"'),
                'Valeur proposée quand on crée un type récoltable.', 'Nombre de coups pour abattre un arbre. Un type existant garde sa valeur.')
            . $group('Décrépitude des constructions')
            . $row('Parfait état', $number('decay_perfect_turns', $decayCurve->perfect, 'tours', $phaseBounds),
                'Seulement les constructions des joueurs. Un tour dure 18 h.',
                'Celles posées avec Tiled ne s\'usent pas. Utiliser ou réparer une construction intacte relance cette période. La longévité de chaque type (bois, pierre, fer), sur sa fiche, multiplie ces quatre durées.')
            . $row('De 100 à 50 % des PV', $number('decay_slow_turns', $decayCurve->slow, 'tours', $phaseBounds))
            . $row('De 50 à 10 % des PV', $number('decay_steady_turns', $decayCurve->steady, 'tours', $phaseBounds))
            . $row('À 10 % des PV', $number('decay_blocked_turns', $decayCurve->blocked, 'tours, puis la construction disparaît', $phaseBounds))
            . $row('Pause après usage', $number('decay_grace_turns', $decayDefaults->graceTurns(), 'tours'),
                'Pour une construction abîmée ou une route.')
            . $row('Usure des routes', $number('decay_rate_default', $decayDefaults->rate(), 'PV par tour', 'min="1" max="1000"'),
                '', 'Marcher sur une route la répare.')
            . $group('Atelier')
            . $row('Réparation', $number('repair_full_share', $repair('repair_full_share'), '% de la valeur, pour un objet à 1 PV'),
                '', 'Le prix suit les PV qui manquent. Prix des ressources : le prix de chaque objet. Le jeu relit ces valeurs à chaque devis.')
            . $row('Paiement en or', $number('repair_gold_margin', $repair('repair_gold_margin'), '% de la facture, si tout est payé en or'))
            . $row('Recyclage', $number('recycle_share', $repair('recycle_share'), '% des ingrédients rendus', 'min="0" max="100"'), '', 'Quand on recycle un objet brisé.')
            . $row('École de guerre', '<label class="mb-0"><input type="checkbox" name="' . e(PlayerCaracsService::SETTING_FREE_REASSIGN) . '" '
                . ($settings->get(PlayerCaracsService::SETTING_FREE_REASSIGN) === '1' ? 'checked' : '') . '> Réassignation gratuite</label>',
                '', 'Cochée : réassigner un rang ne coûte aucune pièce d\'or, par exemple en début de saison.')) ?>
        </div>
        <div class="admin-save-bar"><button type="submit" class="btn btn-primary" name="settings_save" value="1">Enregistrer</button></div>
    </form>
    <?php endif; ?>

</div>

<?php
$content = ob_get_clean();
echo admin_layout('Tableau de bord', $content, [
    'intro' => $canChangeSettings
        ? 'Ce qui demande votre attention, puis les réglages qui valent pour tout le jeu.'
        : 'Ce qui demande votre attention. Les réglages du jeu sont réservés aux super-admins.',
]);
