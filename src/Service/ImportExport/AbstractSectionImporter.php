<?php

namespace App\Service\ImportExport;

use App\Interface\ObjectExporterInterface;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/**
 * Imports a configuration made of several lists that name one another. Each
 * object of the bundle is a section: `values` (settings) or `lines` (a list).
 * A section left out of the bundle is not touched.
 *
 * The lists are only valid together, so the preview writes them all, then rolls
 * back: what it accepts is what the import accepts.
 *
 * @phpstan-type Section array{values?: array<string, string>, lines?: list<array<string, mixed>>}
 */
abstract class AbstractSectionImporter extends AbstractDbalImporter
{
    /** The same sections as they are here, to tell what changes. */
    abstract protected function exporter(): ObjectExporterInterface;

    /** @return array<string, string> section => its title in the report */
    abstract protected function titles(): array;

    /** Is a line missing from the bundle removed here? */
    abstract protected function replaces(string $section): bool;

    /**
     * The lines to import, once those that do not apply here are set aside.
     *
     * @param list<array<string, mixed>> $lines
     * @param array<int|string, mixed> $before the same section as it is here
     * @return list<array<string, mixed>>
     */
    protected function accept(ImportReport $report, string $section, array $lines, array $before): array
    {
        return $lines;
    }

    /**
     * @param array<string, Section> $sections
     * @throws InvalidArgumentException when the sections do not hold together
     */
    abstract protected function writeLists(Connection $conn, array $sections): void;

    /** @param array<string, string> $values */
    abstract protected function writeSettings(array $values): void;

    /**
     * @param array<int, mixed> $objects
     * @return array<int, array<string, mixed>> one payload: every section
     */
    final protected function collect(array $objects, ImportReport $report): array
    {
        $current = array_column($this->exporter()->exportAll(), null, 'name');
        $sections = [];
        $seen = [];
        foreach ($objects as $index => $object) {
            $name = is_array($object) && is_string($object['name'] ?? null) ? $object['name'] : '';
            if (!isset($this->titles()[$name])) {
                $report->reject($name ?: '#' . $index, 'Partie inconnue.');
                continue;
            }
            if ($this->isDuplicate($report, $seen, $name)) {
                continue;
            }
            $key = isset($current[$name]['values']) ? 'values' : 'lines';
            $content = $object[$key] ?? null;
            if (!is_array($content) || ($key === 'lines' && array_filter($content, is_array(...)) !== $content)) {
                $report->reject($name, "« {$key} » manquant ou mal formé.");
                continue;
            }
            $content = $key === 'values' ? $content : $this->accept($report, $name, array_values($content), $current[$name][$key]);
            $sections[$name] = [$key => $key === 'values' ? self::strings($content) : $content];
            $this->compare($report, $name, $current[$name][$key], $content);
        }
        if ($report->hasRejections() || $sections === []) {
            return [];
        }

        $conn = $this->connection();
        $conn->beginTransaction();
        try {
            $this->writeLists($conn, $sections);
        } catch (InvalidArgumentException $e) {
            $report->reject($this->objectType(), $e->getMessage());

            return [];
        } finally {
            $conn->rollBack();
        }

        return [$sections];
    }

    protected function apply(Connection $conn, array $payload, ImportReport $report): void
    {
        /** @var array<string, Section> $payload */
        $this->writeLists($conn, $payload);
        foreach ($payload as $section) {
            if (isset($section['values'])) {
                $this->writeSettings($section['values']);
            }
        }
    }

    /**
     * Report only what changes.
     *
     * @param array<int|string, mixed> $before
     * @param array<int|string, mixed> $after
     */
    private function compare(ImportReport $report, string $section, array $before, array $after): void
    {
        $before = self::byName($before);
        $after = self::byName($after);
        $title = $this->titles()[$section];
        foreach ($after as $name => $line) {
            if (!array_key_exists($name, $before)) {
                $report->addCreated($title . ' : ' . $name);
            } elseif (!self::same($line, $before[$name])) {
                $report->addUpdated($title . ' : ' . $name);
            }
        }
        if ($this->replaces($section)) {
            foreach (array_keys(array_diff_key($before, $after)) as $name) {
                $report->warn($title . ' : ' . $name, 'absent du bundle, sera retiré.');
            }
        }
    }

    /** The same once in a file: the order of the keys aside, but null is not ''. */
    final protected static function same(mixed $a, mixed $b): bool
    {
        $sorted = static function (mixed $value) use (&$sorted): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map($sorted, $value);
        };

        return json_encode($sorted($a)) === json_encode($sorted($b));
    }

    /**
     * @param array<int|string, mixed> $content
     * @return array<int|string, mixed> settings are already under their name
     */
    private static function byName(array $content): array
    {
        $named = [];
        foreach ($content as $key => $line) {
            $name = is_array($line) ? $line['name'] ?? $line['code'] ?? $line['distance'] ?? $key : $key;
            $named[is_scalar($name) ? (string) $name : $key] = $line;
        }

        return $named;
    }

    /**
     * What a form would have sent.
     *
     * @param array<int|string, mixed> $values
     * @return array<string, string>
     */
    final protected static function strings(array $values): array
    {
        $strings = [];
        foreach ($values as $key => $value) {
            $strings[(string) $key] = is_scalar($value) ? trim((string) $value) : '';
        }

        return $strings;
    }
}
