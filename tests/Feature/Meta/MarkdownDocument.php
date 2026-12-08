<?php

namespace Tests\Feature\Meta;

use RuntimeException;

/**
 * A small Markdown reader for ReadmeTest (task 19): headings, sections, fenced code blocks, inline
 * code spans and links, with fenced code kept apart from the text. A `# comment` line inside a
 * fence is never a heading, and a link inside a fence is never a link.
 */
final class MarkdownDocument
{
    /** @var list<string> */
    private array $lines;

    /** @var list<bool> whether each line is part of a fenced code block (fence lines included) */
    private array $fenced = [];

    /** @var list<array{info: string, line: int, lines: list<string>}> */
    private array $blocks = [];

    public function __construct(public readonly string $markdown)
    {
        $this->lines = preg_split('/\R/', $markdown) ?: [];

        $open = null;
        $block = null;
        foreach ($this->lines as $i => $line) {
            $isFence = preg_match('/\A\s*(`{3,}|~{3,})(.*)\z/', $line, $match) === 1;

            if ($open === null && $isFence) {
                $open = $match[1];
                $block = ['info' => trim($match[2]), 'line' => $i + 1, 'lines' => []];
                $this->fenced[] = true;
            } elseif ($open !== null && $isFence && str_starts_with($match[1], $open) && trim($match[2]) === '') {
                $this->blocks[] = $block;
                $open = $block = null;
                $this->fenced[] = true;
            } elseif ($open !== null) {
                $block['lines'][] = $line;
                $this->fenced[] = true;
            } else {
                $this->fenced[] = false;
            }
        }
    }

    /** The text with every fenced line blanked, so line numbers stay the same. */
    public function prose(): string
    {
        $lines = [];
        foreach ($this->lines as $i => $line) {
            $lines[] = $this->fenced[$i] ? '' : $line;
        }

        return implode("\n", $lines);
    }

    /** @return list<array{level: int, title: string, line: int}> line is 0-based */
    public function headings(): array
    {
        $headings = [];
        foreach ($this->lines as $i => $line) {
            if (! $this->fenced[$i] && preg_match('/\A(#{1,6})\s+(.+?)\s*#*\s*\z/', $line, $match) === 1) {
                $headings[] = ['level' => strlen($match[1]), 'title' => $match[2], 'line' => $i];
            }
        }

        return $headings;
    }

    /** GitHub-style heading anchors, as the 18b link script builds them. @return list<string> */
    public function anchors(): array
    {
        return array_map(
            static fn (array $heading): string => str_replace(' ', '-', (string) preg_replace('/[^a-z0-9 -]/', '', strtolower(trim($heading['title'])))),
            $this->headings(),
        );
    }

    /**
     * The one section at this level whose title matches the pattern, as a document of its own: from
     * the heading to the next heading of the same or a higher level (subsections included).
     */
    public function section(int $level, string $titlePattern): self
    {
        $headings = $this->headings();
        $matches = array_values(array_filter(
            array_keys($headings),
            static fn (int $k): bool => $headings[$k]['level'] === $level && preg_match($titlePattern, $headings[$k]['title']) === 1,
        ));

        if (count($matches) !== 1) {
            throw new RuntimeException(sprintf('Expected one level-%d heading matching %s, found %d.', $level, $titlePattern, count($matches)));
        }

        $start = $headings[$matches[0]]['line'];
        $end = count($this->lines);
        foreach (array_slice($headings, $matches[0] + 1) as $heading) {
            if ($heading['level'] <= $level) {
                $end = $heading['line'];
                break;
            }
        }

        return new self(implode("\n", array_slice($this->lines, $start, $end - $start)));
    }

    /**
     * The text before the first subheading (the section's own lines, without its subsections).
     */
    public function intro(): self
    {
        $headings = $this->headings();
        $end = isset($headings[1]) ? $headings[1]['line'] : count($this->lines);

        return new self(implode("\n", array_slice($this->lines, 0, $end)));
    }

    /**
     * The content lines of every fenced code block, with the fence's info string and the 0-based
     * line of the first content line.
     *
     * @return list<array{info: string, line: int, lines: list<string>}>
     */
    public function fences(): array
    {
        return $this->blocks;
    }

    /** Inline code spans outside fences. @return list<string> */
    public function codeSpans(): array
    {
        preg_match_all('/`([^`\n]+)`/', $this->prose(), $matches);

        return $matches[1];
    }

    /**
     * Every inline link `[text](target)` outside fences, with the 1-based line it starts on.
     *
     * @return list<array{text: string, target: string, line: int}>
     */
    public function links(): array
    {
        $prose = $this->prose();
        preg_match_all('/\[((?:[^\[\]]|\[[^\]]*\])*)\]\(([^)\s]+)\)/', $prose, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $m): array => [
            'text' => $m[1][0],
            'target' => $m[2][0],
            'line' => substr_count($prose, "\n", 0, $m[0][1]) + 1,
        ], $matches);
    }
}
