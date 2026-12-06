<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

/**
 * The small, predictable subset of YAML that knowledge frontmatter uses:
 * `key: value`, `key: [a, b]`, `key: { a: b, c: [d] }`, a `- item` list
 * under a bare `key:`, and a `sub: value` map under a bare `key:`.
 * Anything else is kept as a plain string rather than guessed at.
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

        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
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
