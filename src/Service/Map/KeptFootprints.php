<?php

namespace App\Service\Map;

/**
 * The cut-outs guessed from the scenery, kept in a file from one request to
 * the next: guessing reads every piece of every map, and each board needs
 * them. The stamp says what they were guessed from; another one, or an
 * hour, and they are guessed again.
 */
final readonly class KeptFootprints
{
    /** New images may complete a figure without the map changing */
    private const MAX_AGE = 3600;

    public function __construct(private string $file)
    {
    }

    /**
     * @param callable(): array<string, Footprint> $guess
     * @return array<string, Footprint>
     */
    public function get(string $stamp, callable $guess): array
    {
        $kept = $this->read();
        if ($kept !== null && $kept['stamp'] === $stamp) {
            return $kept['footprints'];
        }
        $footprints = $guess();
        // Renamed once whole: another request never reads half of it
        $written = $this->file . '.' . getmypid();
        if (@file_put_contents($written, serialize(['stamp' => $stamp, 'footprints' => $footprints])) !== false) {
            @rename($written, $this->file);
        }

        return $footprints;
    }

    /** @return array{stamp: string, footprints: array<string, Footprint>}|null */
    private function read(): ?array
    {
        if (!is_file($this->file) || filemtime($this->file) < time() - self::MAX_AGE) {
            return null;
        }
        $kept = @unserialize((string) file_get_contents($this->file), ['allowed_classes' => [Footprint::class]]);

        return is_array($kept) && isset($kept['stamp'], $kept['footprints']) ? $kept : null;
    }
}
