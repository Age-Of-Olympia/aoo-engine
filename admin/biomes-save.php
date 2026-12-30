<?php
/** Biome admin mutations (POST only). */
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
require_once($_SERVER['DOCUMENT_ROOT'] . '/admin/helpers.php');

use App\Factory\EntityManagerFactory;
use App\Service\AdminMenuAccessService;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\BiomeAutoRulesService;
use App\Service\Map\BiomeBrushService;
use App\Service\TerrainTransitionService;

(new AdminMenuAccessService())->enforce('maps.biomes');

$filter = (string) ($_POST['plan_filter'] ?? '');
$back = array_filter([
    'plan' => $filter,
    'edit' => (string) ($_POST['edit'] ?? ''),
    'palette' => (string) ($_POST['palette'] ?? ''),
    'crossing' => (string) ($_POST['crossing'] ?? ''),
    'levels' => (string) ($_POST['levels'] ?? ''),
    'rules' => (string) ($_POST['rules'] ?? ''),
]);
$anchor = match (true) {
    isset($back['palette']) => '#palette',
    isset($back['crossing']) => '#crossing',
    isset($back['levels']) => '#levels',
    isset($back['rules']) => '#rules',
    ($_POST['action'] ?? '') === 'save_biome_crossing' => '#biome-crossing',
    ($_POST['action'] ?? '') === 'save_auto_rules' => '#biome-auto',
    isset($back['edit']) => '#populations',
    default => '',
};
$redirect = '/admin/biomes.php' . ($back !== [] ? '?' . http_build_query($back) : '') . $anchor;

handleAdminPost($redirect, static function () use ($filter): string {
    $service = new BiomeAdminService();
    $id = (int) ($_POST['id'] ?? 0);

    switch ((string) ($_POST['action'] ?? '')) {
        case 'save_type':
            $service->saveType(
                $id,
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['label'] ?? ''),
                (string) ($_POST['color'] ?? ''),
                (int) ($_POST['patch_scale'] ?? BiomeAdminService::DEFAULT_PATCH_SCALE),
                (int) ($_POST['edge_width'] ?? BiomeAdminService::DEFAULT_EDGE_WIDTH)
            );
            return 'Type enregistré.';
        case 'save_types':
            $posted = (array) ($_POST['type'] ?? []);
            // All or nothing: a refused row keeps the others unsaved
            EntityManagerFactory::getEntityManager()->getConnection()->transactional(static function () use ($service, $posted): void {
                foreach ($posted as $typeId => $fields) {
                    $fields = (array) $fields;
                    if ((int) $typeId <= 0) {
                        continue;
                    }
                    $service->saveType(
                        (int) $typeId,
                        (string) ($fields['name'] ?? ''),
                        (string) ($fields['label'] ?? ''),
                        (string) ($fields['color'] ?? ''),
                        (int) ($fields['patch_scale'] ?? BiomeAdminService::DEFAULT_PATCH_SCALE),
                        (int) ($fields['edge_width'] ?? BiomeAdminService::DEFAULT_EDGE_WIDTH)
                    );
                }
            });
            return 'Types enregistrés.';
        case 'save_palette':
            $shares = [];
            foreach ((array) ($_POST['terrain'] ?? []) as $line => $terrain) {
                $terrain = (string) $terrain;
                if ($terrain === '') {
                    continue;
                }
                if (isset($shares[$terrain])) {
                    throw new InvalidArgumentException('Le terrain ' . $terrain . ' figure deux fois dans la palette.');
                }
                $shares[$terrain] = (int) ($_POST['share'][$line] ?? 0);
            }
            $service->saveGrounds($id, $shares);
            if (count($shares) < 2) {
                return 'Palette enregistrée.';
            }
            // The brush needs every transition between the palette's terrains
            try {
                $generated = count((new TerrainTransitionService())->generateForTerrains(array_keys($shares)));
            } catch (\RuntimeException $e) {
                return 'Palette enregistrée, mais les transitions entre ses sols n\'ont pas pu être générées : ' . $e->getMessage();
            }
            return 'Palette enregistrée' . ($generated > 0
                ? ', ' . $generated . ' transition(s) générée(s). Repeignez le biome pour les voir.'
                : ', ses transitions existent déjà.');
        case 'save_type_crossing':
        case 'save_biome_crossing':
            $effect = (string) ($_POST['enter_effect'] ?? '');
            $turns = trim((string) ($_POST['enter_effect_turns'] ?? ''));
            $weather = (string) ($_POST['weather'] ?? BiomeAdminService::NOT_SET);
            $service->saveCrossing($_POST['action'] === 'save_type_crossing' ? 'biome_types' : 'biomes', $id, [
                'weather' => $weather === BiomeAdminService::NOT_SET ? null : $weather,
                'enter_message' => (string) ($_POST['enter_message'] ?? ''),
                'exit_message' => (string) ($_POST['exit_message'] ?? ''),
                'enter_effect' => $effect === BiomeAdminService::NOT_SET ? null : $effect,
                'enter_effect_turns' => $turns === '' ? null : (int) $turns,
                'enter_effect_value' => (int) ($_POST['enter_effect_value'] ?? 1),
                'enter_effect_ends_on_exit' => !empty($_POST['enter_effect_ends_on_exit']),
            ]);
            return 'Météo, entrée et sortie enregistrées.';
        case 'save_rules':
            $text = static fn (string $field): ?string => trim((string) ($_POST[$field] ?? '')) ?: null;
            $canBuild = (string) ($_POST['can_build'] ?? BiomeAdminService::NOT_SET);
            $freeMoves = (string) ($_POST['free_moves'] ?? BiomeAdminService::NOT_SET);
            $compass = (string) ($_POST['compass'] ?? BiomeAdminService::NOT_SET);
            // First: it checks the names, before anything is saved
            $service->saveAllowedActions($id, empty($_POST['actions_limited']) ? null : [
                'actions' => array_map('strval', (array) ($_POST['allowed_actions'] ?? [])),
                'types' => array_map('strval', (array) ($_POST['allowed_types'] ?? [])),
            ]);
            $service->saveRules($id, [
                'material' => $text('material'),
                'can_build' => $canBuild === BiomeAdminService::NOT_SET ? null : $canBuild,
                'build_refusal' => $text('build_refusal'),
                'free_moves' => $freeMoves === BiomeAdminService::NOT_SET ? null : (int) $freeMoves,
                'compass' => $compass === BiomeAdminService::NOT_SET ? null : (int) $compass,
                'dig_share_max' => $text('dig_share_max') === null ? null : max(0, min(100, (int) $text('dig_share_max'))),
            ]);
            return 'Matière, construction, déplacements, boussole, creusage et actions enregistrés.';
        case 'save_levels':
            $levels = [];
            foreach ((array) ($_POST['level_type'] ?? []) as $line => $typeId) {
                if ((string) $typeId !== '') {
                    $levels[] = [
                        'z_min' => BiomeAdminService::level($_POST['level_min'][$line] ?? null),
                        'z_max' => BiomeAdminService::level($_POST['level_max'][$line] ?? null),
                        'type_id' => (int) $typeId,
                    ];
                }
            }
            $service->saveLevels($id, $levels);
            return 'Niveaux enregistrés.';
        case 'delete_type':
            $service->deleteType($id);
            return 'Type supprimé.';
        case 'save_biome':
            $saved = $service->saveBiome(
                $id,
                (string) ($_POST['plan'] ?? ''),
                (int) ($_POST['type_id'] ?? 0),
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['zone'] ?? ''),
                (int) ($_POST['stack_order'] ?? 0),
                ($_POST['seed'] ?? '') === '' ? null : (int) $_POST['seed'],
                BiomeAdminService::level($_POST['z_min'] ?? null),
                BiomeAdminService::level($_POST['z_max'] ?? null),
                !empty($_POST['is_default'])
            );
            return 'Biome enregistré : ' . $saved['cells'] . ' case(s).';
        case 'save_population':
            $service->savePopulation(
                $id,
                (int) ($_POST['race_id'] ?? 0),
                (int) ($_POST['chance'] ?? 0),
                (float) str_replace(',', '.', (string) ($_POST['density'] ?? 0)),
                (int) ($_POST['z_min'] ?? 0),
                (int) ($_POST['z_max'] ?? 0)
            );
            return 'Pousse enregistrée.';
        case 'save_type_populations':
            $populations = [];
            foreach ((array) ($_POST['race_id'] ?? []) as $line => $raceId) {
                if ((string) $raceId === '') {
                    continue;
                }
                if (isset($populations[(int) $raceId])) {
                    throw new InvalidArgumentException('La même plante figure deux fois dans la liste.');
                }
                $populations[(int) $raceId] = [
                    'chance' => (int) ($_POST['chance'][$line] ?? 0),
                    'density' => (float) str_replace(',', '.', (string) ($_POST['density'][$line] ?? 0)),
                ];
            }
            $service->saveTypePopulations($id, $populations);
            return 'Pousse du type enregistrée.';
        case 'save_nothing_grows':
            $service->saveNothingGrows($id, !empty($_POST['nothing_grows']));
            return 'Réglage enregistré.';
        case 'delete_population':
            $service->deletePopulation((int) ($_POST['population_id'] ?? 0));
            return 'Pousse retirée.';
        case 'reseed_biome':
            $seed = (new BiomeBrushService())->reseed($id);
            return 'Nouvelle graine : ' . $seed . '. Repeignez le biome avec le pinceau de biome du Tiled de l\'admin pour voir le nouveau dessin.';
        case 'save_auto_rules':
            // Last field of the form: PHP drops what goes past max_input_vars, and those rules would be lost
            if (empty($_POST['whole'])) {
                throw new InvalidArgumentException('Formulaire reçu incomplet (max_input_vars) : rien n\'a été enregistré.');
            }
            $rules = [];
            foreach ((array) ($_POST['rule'] ?? []) as $kind => $named) {
                foreach ((array) $named as $rule) {
                    $type = (string) ($rule['type'] ?? '');
                    if ($type !== '') {
                        $rules[(string) $kind][(string) ($rule['name'] ?? '')] = ['type' => (int) $type ?: null, 'trees' => !empty($rule['trees'])];
                    }
                }
            }
            EntityManagerFactory::getEntityManager()->getConnection()->transactional(static function () use ($service, $rules, $filter): void {
                (new BiomeAutoRulesService())->save($filter, $rules);
                if ($filter === BiomeAutoRulesService::EVERY_PLAN) {
                    $service->saveAutoSettings((array) ($_POST['auto'] ?? []));
                }
            });
            return 'Règles de Biome auto enregistrées.';
        case 'delete_biome':
            $service->deleteBiome($id);
            return 'Biome supprimé.';
    }

    throw new InvalidArgumentException('Action inconnue.');
});
