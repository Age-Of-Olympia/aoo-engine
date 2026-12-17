<?php

/**
 * Runs every action of the catalogue through the workbench simulator.
 *
 *   php simulate-actions.php <code folder> <output.json>
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/MessageShape.php';

$panel = new App\View\Action\SimulationPanelView();
$actions = new App\Service\ActionService();
$report = [];
foreach ($db->fetchFirstColumn('SELECT name FROM actions ORDER BY name') as $name) {
    $report[$name] = ['crash' => null, 'lines' => []];
    try {
        // Each call details one roll only: several, to see hits, misses and critical hits.
        for ($i = 0; $i < 10; $i++) {
            $report[$name]['lines'] += MessageShape::linesOf($panel->result($actions->getActionByName($name), ['runs' => 1]));
        }
    } catch (Throwable $e) {
        $report[$name]['crash'] = $e->getMessage();
    }
}
file_put_contents($argv[2], json_encode($report, JSON_THROW_ON_ERROR));
echo count($report), " actions simulated\n";
