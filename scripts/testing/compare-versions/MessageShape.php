<?php

declare(strict_types=1);

/**
 * What a result looks like once the dice are taken out: one entry per line of
 * text, every number replaced by #, tooltips kept between brackets.
 */
final class MessageShape
{
    /** Makes a character's name unique, and means nothing. */
    private const RANDOM_SUFFIX = '_[0-9a-f]{8}\b';

    /** @return array<string, string> shape => the first real line that had it */
    public static function linesOf(string $html): array
    {
        $html = (string) preg_replace('~<style.*?</style>|' . self::RANDOM_SUFFIX . '~s', '', $html);
        $html = (string) preg_replace_callback(
            '~<script.*?</script>~s',
            static fn (array $m): string => '<br>script: ' . htmlspecialchars(substr((string) preg_replace('~\s+~', ' ', $m[0]), 8, 120)) . '<br>',
            $html
        );
        $html = (string) preg_replace('~<[^>]*\btooltip="([^"]*)"[^>]*>~', '[$1]', $html);
        $html = (string) preg_replace('~<(br|/?div|/?p|/?li|/?tr|/?td)\b[^>]*>~', "\n", $html);

        $lines = [];
        foreach (explode("\n", html_entity_decode(strip_tags($html, '<b><i><u><font>'), ENT_QUOTES)) as $line) {
            $line = trim((string) preg_replace('~\s+~', ' ', $line));
            if ($line !== '') {
                $lines[self::withoutNumbers($line)] ??= $line;
            }
        }

        return $lines;
    }

    private static function withoutNumbers(string $line): string
    {
        // A tooltip lists only the modifiers that applied: its content is dice too.
        $line = (string) preg_replace('~\[[^]]*\d[^]]*\]~', '[#]', $line);

        return (string) preg_replace('~\s*[-−+]?\s*\d+([.,]\d+)?~u', ' #', $line);
    }
}
