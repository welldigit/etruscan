<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

/**
 * The small, predictable subset of YAML that knowledge frontmatter uses:
 * `key: value`, `key: [a, b]`, `key: { a: b, c: [d] }`, a `- item` list
 * under a bare `key:`, and a `sub: value` map under a bare `key:`.
 * A flow collection may span lines, as YAML formatters (Prettier, oxfmt)
 * write it once it grows long, with or without trailing commas; it is read
 * exactly as if it were on one line. Anything else is kept as a plain
 * string rather than guessed at.
 *
 * @phpstan-type FrontmatterValue string|list<string>|array<string, string|list<string>>
 */
#[\EtruscanNode('frontmatter-parser')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final readonly class FrontmatterParser
{
    /**
     * @return array{frontmatter: array<string, FrontmatterValue>, body: string}|null Null when the content has no frontmatter.
     */
    public function __invoke(string $content): ?array
    {
        if (preg_match('/\A---\R(.*?)\R---(?:\R|\z)(.*)\z/s', $content, $matches) !== 1) {
            return null;
        }

        return ['frontmatter' => $this->parse($matches[1]), 'body' => $matches[2]];
    }

    /**
     * @return array<string, FrontmatterValue>
     */
    private function parse(string $raw): array
    {
        $frontmatter = [];
        $currentKey = null;

        foreach ($this->joinFlowCollections(preg_split('/\R/', $raw) ?: []) as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }

            if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $matches) === 1) {
                $value = trim($matches[2]);
                $currentKey = $value === '' ? $matches[1] : null;
                $frontmatter[$matches[1]] = $value === '' ? [] : $this->value($value);

                continue;
            }

            if ($currentKey === null) {
                continue;
            }

            /** @var list<string>|array<string, string|list<string>> $collection */
            $collection = is_array($frontmatter[$currentKey]) ? $frontmatter[$currentKey] : [];

            if (preg_match('/^\s+-\s+(.*)$/', $line, $matches) === 1 && array_is_list($collection)) {
                $collection[] = $this->scalar($matches[1]);
            } elseif (preg_match('/^\s+("[^"]*"|\'[^\']*\'|\S.*?):(?:\s+(.*))?$/', $line, $matches) === 1) {
                $nested = $this->value(trim($matches[2] ?? ''));
                $collection[$this->scalar($matches[1])] = is_array($nested) && ! array_is_list($nested) ? trim($matches[2] ?? '') : $nested;
            }

            /** @var list<string>|array<string, string|list<string>> $collection */
            $frontmatter[$currentKey] = $collection;
        }

        return $frontmatter;
    }

    /**
     * Folds a flow collection written across several lines back onto the
     * line of its key: `forbid:` followed by an indented `{ … }` block, or
     * `forbid: {` whose brackets close lines later.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function joinFlowCollections(array $lines): array
    {
        $joined = [];
        $count = count($lines);

        for ($index = 0; $index < $count; $index++) {
            $line = $lines[$index];

            if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $matches) !== 1) {
                $joined[] = $line;

                continue;
            }

            $value = trim($matches[2]);
            $next = $index + 1;

            if ($value === '') {
                // A bare key whose indented block opens a flow collection.
                while ($next < $count && trim($lines[$next]) === '') {
                    $next++;
                }

                if ($next >= $count || preg_match('/^\s+[\[{]/', $lines[$next]) !== 1) {
                    $joined[] = $line;

                    continue;
                }

                $value = trim($lines[$next]);
                $index = $next;
            }

            if (! str_starts_with($value, '[') && ! str_starts_with($value, '{')) {
                $joined[] = $line;

                continue;
            }

            while ($this->depth($value) > 0 && $index + 1 < $count && preg_match('/^\s/', $lines[$index + 1]) === 1) {
                $index++;
                $value .= ' '.trim($lines[$index]);
            }

            $joined[] = $matches[1].': '.$value;
        }

        return $joined;
    }

    /**
     * How many brackets are still open, ignoring any inside quotes.
     */
    private function depth(string $value): int
    {
        $depth = 0;
        $quote = null;

        foreach (str_split($value) as $character) {
            if ($quote !== null) {
                $quote = $character === $quote ? null : $quote;
            } elseif ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '[' || $character === '{') {
                $depth++;
            } elseif ($character === ']' || $character === '}') {
                $depth--;
            }
        }

        return $depth;
    }

    /**
     * @return FrontmatterValue
     */
    private function value(string $value): string|array
    {
        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
            return $this->list(substr($value, 1, -1));
        }

        if (str_starts_with($value, '{') && str_ends_with($value, '}')) {
            $map = [];

            foreach ($this->splitTopLevel(substr($value, 1, -1)) as $pair) {
                if (preg_match('/^\s*([^:]+?)\s*:\s*(.*?)\s*$/', $pair, $matches) === 1) {
                    $map[$this->scalar($matches[1])] = str_starts_with($matches[2], '[') && str_ends_with($matches[2], ']')
                        ? $this->list(substr($matches[2], 1, -1))
                        : $this->scalar($matches[2]);
                }
            }

            return $map;
        }

        return $this->scalar($value);
    }

    /**
     * @return list<string>
     */
    private function list(string $inner): array
    {
        return array_values(array_filter(
            array_map($this->scalar(...), $this->splitTopLevel($inner)),
            static fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * @return list<string>
     */
    private function splitTopLevel(string $inner): array
    {
        $parts = [];
        $depth = 0;
        $current = '';

        foreach (str_split($inner) as $character) {
            if ($character === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $depth += match ($character) {
                '[', '{' => 1,
                ']', '}' => -1,
                default => 0,
            };
            $current .= $character;
        }

        if (trim($current) !== '') {
            $parts[] = $current;
        }

        return $parts;
    }

    private function scalar(string $value): string
    {
        $value = trim($value);

        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            return substr($value, 1, -1);
        }

        return $value;
    }
}
