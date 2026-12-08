<?php

namespace Tests\Feature\Meta;

/**
 * The README link check of tasks 18a and 18b (scratchpad script links2.py), ported for ReadmeTest
 * (task 19). For every relative link:
 *
 *  - `#heading` must name a heading of the document;
 *  - the path must stay inside the base directory and exist;
 *  - a `#Lnn` or `#Lnn-Lmm` anchor must be in that form, inside the file, and the anchored lines
 *    must contain the link's first `code` span: as written minus a trailing "()", or else the part
 *    after its last "::". An anchor on a link with no code span cannot be checked and is reported.
 *
 * Links to a path under one of the out-of-image prefixes (files the test image does not contain,
 * ADR-33) are not checked here; they are returned in `skipped`, to be checked at the gate.
 */
final class ReadmeLinkChecker
{
    /**
     * @param  list<string>  $outOfImagePrefixes  a directory ("dir/") or an exact file path
     * @return array{relative: int, external: int, problems: list<string>, skipped: list<string>, skippedPrefixes: list<string>}
     */
    public static function check(MarkdownDocument $document, string $baseDirectory, array $outOfImagePrefixes): array
    {
        $base = rtrim(str_replace('\\', '/', $baseDirectory), '/');
        $anchors = $document->anchors();

        $result = ['relative' => 0, 'external' => 0, 'problems' => [], 'skipped' => [], 'skippedPrefixes' => []];

        foreach ($document->links() as ['text' => $text, 'target' => $target, 'line' => $line]) {
            if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $target) === 1) {
                $result['external']++;

                continue;
            }

            $result['relative']++;
            $where = "line {$line}: {$target}";

            if (str_starts_with($target, '#')) {
                if (! in_array(substr($target, 1), $anchors, true)) {
                    $result['problems'][] = "{$where}: no such heading";
                }

                continue;
            }

            [$path, $fragment] = array_pad(explode('#', $target, 2), 2, null);

            if (str_starts_with($path, '/') || in_array('..', explode('/', $path), true)) {
                $result['problems'][] = "{$where}: path leaves the repository";

                continue;
            }

            $prefix = self::outOfImagePrefix($path, $outOfImagePrefixes);
            if ($prefix !== null) {
                $result['skipped'][] = $target;
                $result['skippedPrefixes'][$prefix] = $prefix;

                continue;
            }

            $file = "{$base}/{$path}";
            if (! file_exists($file)) {
                $result['problems'][] = "{$where}: file not found";

                continue;
            }

            if ($fragment === null) {
                continue;
            }

            if (preg_match('/\AL(\d+)(?:-L(\d+))?\z/', $fragment, $range) !== 1 || ! is_file($file)) {
                $result['problems'][] = "{$where}: not a #Lnn or #Lnn-Lmm line anchor on a file";

                continue;
            }

            $lines = preg_split('/\R/', (string) file_get_contents($file)) ?: [];
            if (end($lines) === '') {
                array_pop($lines);
            }

            $from = (int) $range[1];
            $to = isset($range[2]) ? (int) $range[2] : $from;
            if ($from < 1 || $from > $to || $to > count($lines)) {
                $result['problems'][] = sprintf('%s: lines %d-%d outside the file (%d lines)', $where, $from, $to, count($lines));

                continue;
            }

            if (preg_match('/`([^`]+)`/', $text, $code) !== 1) {
                $result['problems'][] = "{$where}: line anchor on a link with no code span to check";

                continue;
            }

            $symbol = str_ends_with($code[1], '()') ? substr($code[1], 0, -2) : $code[1];
            $parts = explode('::', $symbol);
            $alternative = end($parts);
            $block = implode("\n", array_slice($lines, $from - 1, $to - $from + 1));

            if (! str_contains($block, $symbol) && ! str_contains($block, $alternative)) {
                $result['problems'][] = "{$where}: lines {$from}-{$to} do not contain `{$symbol}`";
            }
        }

        $result['skippedPrefixes'] = array_values($result['skippedPrefixes']);

        return $result;
    }

    /** @param  list<string>  $prefixes */
    private static function outOfImagePrefix(string $path, array $prefixes): ?string
    {
        foreach ($prefixes as $prefix) {
            if (str_ends_with($prefix, '/') ? str_starts_with($path, $prefix) : $path === $prefix) {
                return $prefix;
            }
        }

        return null;
    }
}
