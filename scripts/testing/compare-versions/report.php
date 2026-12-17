<?php

/**
 * Says what two reports do not have in common. Exit code 1 when they differ.
 *
 *   php report.php <old.json> <new.json>
 */

declare(strict_types=1);

// Deployed with scripts/: never from a browser.
if (PHP_SAPI !== 'cli') {
    exit;
}

[$old, $new] = array_map(
    static fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR),
    [$argv[1], $argv[2]]
);

/** @return array<string, string> shape => "action: example" */
function allLines(array $report): array
{
    $all = [];
    foreach ($report as $action => $result) {
        foreach ($result['lines'] as $shape => $example) {
            $all[$shape] ??= "$action: $example";
        }
    }

    return $all;
}

$differences = [];
/* A line counts as missing when NO action of the other version shows it. Per
 * action, ten rolls may simply never have given a critical hit. */
foreach (array_diff_key(allLines($old), allLines($new)) as $example) {
    $differences[] = "only before  $example";
}
foreach (array_diff_key(allLines($new), allLines($old)) as $example) {
    $differences[] = "only after   $example";
}
foreach ($old as $action => $result) {
    $after = $new[$action] ?? null;
    if ($after === null) {
        $differences[] = "gone         $action";
        continue;
    }
    if (($result['played'] ?? true) !== ($after['played'] ?? true)) {
        $differences[] = "playable     $action: " . json_encode($result['played']) . ' -> ' . json_encode($after['played']);
    }
    if (($result['crash'] === null) !== ($after['crash'] === null)) {
        $differences[] = "crash        $action: " . ($after['crash'] ?? 'fixed, was ' . $result['crash']);
    }
}
foreach (array_diff_key($new, $old) as $action => $result) {
    $differences[] = "added        $action";
}

foreach ($new as $action => $result) {
    if ($result['crash'] !== null && ($old[$action]['crash'] ?? null) !== null) {
        echo "crashes in both: $action: ", mb_substr($result['crash'], 0, 160), "\n";
    }
}
$notPlayed = array_keys(array_filter($new, static fn (array $r): bool => ($r['played'] ?? true) === false));
echo $notPlayed === [] ? '' : 'never played: ' . implode(', ', $notPlayed) . "\n";
echo $differences === [] ? "no difference\n" : count($differences) . " difference(s)\n  " . implode("\n  ", array_map(static fn (string $d): string => mb_substr($d, 0, 300), $differences)) . "\n";
exit($differences === [] ? 0 : 1);
