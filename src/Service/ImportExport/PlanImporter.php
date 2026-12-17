<?php

namespace App\Service\ImportExport;

use App\Service\Map\BiomeBundleService;
use App\Service\PlanAdminService;
use App\Service\TiledMapService;
use Classes\Db;
use Doctrine\DBAL\Connection;
use LogicException;
use RuntimeException;

/**
 * Imports plan bundles ({@see PlanExporter}) as create-or-replace: a missing
 * plan is created, an existing one is replaced — but only its authored
 * content. Player-built rows (player_id) and map_items (runtime loot) are
 * never touched, existing coords are kept (the FKs pointing at them —
 * players, logs — stay valid), missing ones are created.
 *
 * map_* writes go through Classes\Db, which wraps the same native
 * connection as DBAL: the skeleton's transaction covers them.
 *
 * The plan's JSON file is replaced AFTER the commit: a database imported
 * without its JSON is fixed by importing again, the reverse is not.
 */
final class PlanImporter extends AbstractDbalImporter
{
    private ?Db $db;
    private ?PlanAdminService $planAdmin;

    public function __construct(?Db $db = null, ?PlanAdminService $planAdmin = null)
    {
        parent::__construct();
        // Lazy: instantiation must not open a DB connection
        $this->db = $db;
        $this->planAdmin = $planAdmin;
    }

    public function objectType(): string
    {
        return 'plan';
    }

    /**
     * Validates and classifies each payload (create/update/reject/warn)
     * without writing anything.
     *
     * @param array<int, mixed> $objects
     * @return list<array{plan: string, config: ?array, coords: list<array{0:int,1:int,2:int}>, layers: array<string, list<array<string, mixed>>>, buildings: ?list<array<string, mixed>>}>
     */
    protected function collect(array $objects, ImportReport $report): array
    {
        $payloads = [];
        $seen = [];

        foreach ($objects as $index => $object) {
            $label = is_array($object) && is_string($object['plan'] ?? null)
                ? $object['plan']
                : 'objet #' . $index;

            try {
                $payload = $this->validate($object);
            } catch (RuntimeException $e) {
                $report->reject($label, $e->getMessage());
                continue;
            }

            if ($this->isDuplicate($report, $seen, $payload['plan'])) {
                continue;
            }

            $this->classify($payload, $report);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    /**
     * @return array{plan: string, config: ?array, coords: list<array{0:int,1:int,2:int}>, layers: array<string, list<array<string, mixed>>>, buildings: ?list<array<string, mixed>>, biomes: ?list<array<string, mixed>>, materials: array<mixed>}
     * @throws RuntimeException user-facing message (French)
     */
    private function validate(mixed $object): array
    {
        if (!is_array($object)) {
            throw new RuntimeException('Le payload doit être un objet.');
        }

        $plan = $object['plan'] ?? null;
        if (!is_string($plan) || !preg_match(TiledMapService::PLAN_NAME_PATTERN, $plan)) {
            throw new RuntimeException('Nom de plan invalide (attendu : minuscules, chiffres, _ ou -, 64 max).');
        }

        $config = $object['config'] ?? null;
        if ($config !== null && !is_array($config)) {
            throw new RuntimeException('« config » doit être le JSON du plan (objet) ou null.');
        }

        $coords = [];
        foreach ((array) ($object['coords'] ?? []) as $triple) {
            if (!is_array($triple) || count($triple) !== 3
                || !is_numeric($triple[0]) || !is_numeric($triple[1]) || !is_numeric($triple[2])
            ) {
                throw new RuntimeException('« coords » doit être une liste de triplets [x, y, z].');
            }
            $coords[] = [(int) $triple[0], (int) $triple[1], (int) $triple[2]];
        }

        $layers = $object['layers'] ?? [];
        if (!is_array($layers)) {
            throw new RuntimeException('« layers » doit être un objet couche => lignes.');
        }
        // Bundles exported before the map_walls → map_resources rename
        $layers = TiledMapService::normalizeLegacyLayerKeys($layers);

        // Absent from a bundle exported before buildings travelled: left alone.
        $buildings = $layers[TiledMapService::BUILDINGS_LAYER] ?? null;
        unset($layers[TiledMapService::BUILDINGS_LAYER]);
        if ($buildings !== null) {
            if (!is_array($buildings)) {
                throw new RuntimeException('Les lignes de la couche buildings doivent être une liste.');
            }
            foreach ($buildings as $row) {
                TiledMapService::validateIncomingRow(TiledMapService::BUILDINGS_LAYER, $row);
                if (!isset($row['z']) || !is_numeric($row['z'])) {
                    throw new RuntimeException('Ligne sans z dans la couche buildings en ' . $row['x'] . ',' . $row['y']);
                }
            }
        }

        foreach ($layers as $layer => $rows) {
            if (!isset(TiledMapService::AUTHORABLE_LAYERS[$layer])) {
                throw new RuntimeException('Couche inconnue : ' . $layer);
            }
            if (!is_array($rows)) {
                throw new RuntimeException('Les lignes de la couche ' . $layer . ' doivent être une liste.');
            }
            foreach ($rows as $row) {
                TiledMapService::validateIncomingRow($layer, $row);
                if (!isset($row['z']) || !is_numeric($row['z'])) {
                    throw new RuntimeException('Ligne sans z dans la couche ' . $layer . ' en ' . $row['x'] . ',' . $row['y']);
                }
            }
        }
        // A layer missing from the bundle is an empty layer: the bundle carries the whole state
        foreach (array_keys(TiledMapService::AUTHORABLE_LAYERS) as $layer) {
            $layers[$layer] ??= [];
        }

        // Absent from a bundle exported before biomes travelled: the plan keeps its own
        $biomes = array_key_exists('biomes', $object) ? BiomeBundleService::validate($object['biomes']) : null;

        return [
            'plan' => $plan, 'config' => $config, 'coords' => $coords, 'layers' => $layers, 'buildings' => $buildings,
            'biomes' => $biomes, 'materials' => (array) ($object['materials'] ?? []),
        ];
    }

    /** @param array{plan: string, layers: array<string, array>, buildings: ?list<array<string, mixed>>} $payload */
    private function classify(array $payload, ImportReport $report): void
    {
        $plan = $payload['plan'];
        $planAdmin = $this->planAdmin ??= new PlanAdminService();

        foreach (array_keys(TiledMapService::ENTITY_LAYERS) as $layer) {
            $unknown = TiledMapService::reconcilerFor($layer)->unknownTypes($payload['layers'][$layer]);
            if ($unknown !== []) {
                $report->warn($plan, 'Types absents du catalogue, non posés (' . $layer . ') : ' . implode(', ', $unknown) . '.');
            }
        }

        if (!$planAdmin->planExists($plan)) {
            $report->addCreated($plan);
            return;
        }

        $report->addUpdated($plan);

        $characters = $planAdmin->countCharactersOnPlan($plan);
        if ($characters['players'] > 0) {
            $report->warn($plan, $characters['players'] . ' joueur(s) se trouvent sur ce plan — son contenu va changer sous leurs pieds.');
        }

        $playerBuilt = $this->countPlayerBuiltRows($plan);
        if ($playerBuilt > 0) {
            $report->warn($plan, $playerBuilt . ' construction(s) de joueurs sur ce plan (préservées, hors import).');
        }
    }

    /**
     * Imports the batch step by step instead of in one transaction: a big
     * plan no longer needs one request, and an interrupted import resumes
     * where it stopped ({@see PlanImportRun}).
     */
    public function import(array $objects): ImportReport
    {
        $report = new ImportReport();
        $payloads = $this->collect($objects, $report);

        if ($report->hasRejections()) {
            return $report;
        }

        $this->drive(array_map(fn(array $payload): PlanImportRun => $this->runFor($payload, $report), $payloads), INF);

        return $report;
    }

    /**
     * The run for one plan payload.
     *
     * @param array<string, mixed> $payload
     */
    public function runFor(array $payload, ImportReport $report): PlanImportRun
    {
        return PlanImportRun::stage($payload, $report, $this->connection());
    }

    /**
     * Stores the steps of every plan of the bundle, so the requests that
     * follow load one step at a time instead of the bundle.
     *
     * @param array<int, mixed> $objects the bundle's plan objects
     * @return list<array{0: string, 1: string}> [fingerprint, plan] for {@see advanceStaged()}
     */
    public function stage(array $objects, ImportReport $report): array
    {
        return array_map(
            fn(mixed $object): array => [($run = $this->runFor($this->payloadFor($object), $report))->fingerprint(), $run->plan()],
            $objects
        );
    }

    /**
     * {@see advance()} on a bundle stage() already stored.
     *
     * @param list<array{0: string, 1: string}> $jobs
     * @param callable(PlanImportRun, string): void|null $onStep
     */
    public function advanceStaged(array $jobs, ImportReport $report, float $deadline, ?callable $onStep = null): ?PlanImportRun
    {
        return $this->drive(
            array_map(fn(array $job): PlanImportRun => new PlanImportRun($job[0], $job[1], $report, $this->connection()), $jobs),
            $deadline,
            $onStep
        );
    }

    /**
     * Works on the bundle until $deadline, plan after plan, each resuming
     * where it stopped — the console command and the admin page drive it
     * on their own budget.
     *
     * Returns the run left unfinished — null when the whole bundle is done.
     * $onStep is called with the run and the label of the step that ran,
     * for a caller that reports as it goes.
     *
     * @param array<int, mixed> $objects the bundle's plan objects
     * @param callable(PlanImportRun, string): void|null $onStep
     */
    public function advance(array $objects, ImportReport $report, float $deadline, ?callable $onStep = null): ?PlanImportRun
    {
        return $this->advanceStaged($this->stage($objects, $report), $report, $deadline, $onStep);
    }

    /**
     * Validates one bundle object and returns the payload a run works on.
     *
     * @return array{plan: string, config: ?array, coords: list<array{0:int,1:int,2:int}>, layers: array<string, list<array<string, mixed>>>, buildings: ?list<array<string, mixed>>}
     */
    public function payloadFor(mixed $object): array
    {
        return $this->validate($object);
    }

    /** Unused: {@see import()} writes each plan through its run. */
    protected function apply(Connection $conn, array $payload, ImportReport $report): void
    {
        throw new LogicException('A plan is written by its PlanImportRun.');
    }

    /**
     * @param list<PlanImportRun> $runs
     * @param callable(PlanImportRun, string): void|null $onStep
     */
    private function drive(array $runs, float $deadline, ?callable $onStep = null): ?PlanImportRun
    {
        foreach ($runs as $run) {
            while (!$run->isDone() && microtime(true) < $deadline) {
                $label = $run->label();
                $run->next();
                if ($onStep !== null) {
                    $onStep($run, $label);
                }
            }

            if (!$run->isDone()) {
                return $run;
            }
        }

        // Only now: a cursor cleared per plan would restart a finished plan on the next call
        foreach ($runs as $run) {
            $run->finish();
        }

        return null;
    }

    private function countPlayerBuiltRows(string $plan): int
    {
        /* What a player built is a building entity, not a layer row: without
         * this count the "préservées, hors import" warning would stay silent
         * on the only constructions left. */
        $built = $this->db()->exe(
            'SELECT COUNT(*) n FROM buildings b
               JOIN players p ON p.id = b.player_id
               JOIN coords c ON c.id = p.coords_id
              WHERE c.plan = ? AND p.owner_id IS NOT NULL AND p.owner_id <> 0',
            array($plan)
        );

        $total = (int) ($built->fetch_assoc()['n'] ?? 0);

        foreach (TiledMapService::AUTHORABLE_LAYERS as $layer => $spec) {
            if (isset(TiledMapService::ENTITY_LAYERS[$layer]) || !in_array('player_id', $spec['columns'], true)) {
                continue;
            }
            $res = $this->db()->exe(
                'SELECT COUNT(*) n FROM map_' . $layer . ' m
                 JOIN coords c ON c.id = m.coords_id
                 WHERE c.plan = ? AND m.player_id IS NOT NULL AND m.player_id <> 0',
                array($plan)
            );
            $total += (int) ($res->fetch_assoc()['n'] ?? 0);
        }

        return $total;
    }

    private function db(): Db
    {
        return $this->db ??= new Db();
    }
}
