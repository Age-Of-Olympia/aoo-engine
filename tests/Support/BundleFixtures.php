<?php

namespace Tests\Support;

use App\Service\ImportExport\BundleEnvelope;
use App\Service\ImportExport\ImporterRegistry;
use RuntimeException;

/**
 * Test content of tests/Fixtures, brought in by the importers the admin uses:
 * the real content lives in the game data repository.
 */
final class BundleFixtures
{
    /** @var array<string, true> */
    private static array $loaded = [];

    /** Once per run; the files of a folder go in by name, what they refer to first. */
    public static function load(string ...$folders): void
    {
        foreach ($folders as $folder) {
            if (isset(self::$loaded[$folder])) {
                continue;
            }
            foreach (glob(__DIR__ . "/../Fixtures/{$folder}/*.json") ?: throw new RuntimeException("No fixtures in {$folder}.") as $file) {
                $bundle = BundleEnvelope::parse((string) file_get_contents($file));
                $report = (new ImporterRegistry())->importerFor($bundle->objectType)?->import($bundle->objects);
                if ($report === null || $report->hasRejections()) {
                    throw new RuntimeException(basename($file) . ' refused: ' . json_encode($report?->rejected(), JSON_UNESCAPED_UNICODE));
                }
            }
            self::$loaded[$folder] = true;
        }
    }
}
