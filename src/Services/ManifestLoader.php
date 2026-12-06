<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Throwable;
use WellDigit\Etruscan\Payloads\Manifest;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * Reads the manifest — a plain PHP file returning an array — into a typed
 * Manifest. A missing file is an empty manifest, not an error: the inventory
 * works with no configuration at all. A malformed entry is skipped and
 * reported, so one typo never blanks the whole classification.
 */
#[\EtruscanNode('manifest-loader')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('inventory')]
final readonly class ManifestLoader
{
    /**
     * The hash a manifest at this path would be recorded with, without
     * loading it — what freshness compares against the generation snapshot.
     */
    public static function hashOf(string $path): string
    {
        return is_file($path) ? hash('sha256', (string) file_get_contents($path)) : 'none';
    }

    public function __invoke(?string $path = null): Manifest
    {
        $path ??= EtruscanConfig::manifestPath();

        if (! is_file($path)) {
            return new Manifest;
        }

        $hash = self::hashOf($path);

        try {
            $data = (static fn (string $file): mixed => require $file)($path);
        } catch (Throwable $throwable) {
            return new Manifest(issues: ['Manifest could not be loaded: '.$throwable->getMessage()], hash: $hash);
        }

        if (! is_array($data)) {
            return new Manifest(issues: ['Manifest must return an array: '.$path], hash: $hash);
        }

        $issues = [];

        return new Manifest(
            rules: $this->rules($data['rules'] ?? [], $issues),
            items: $this->items($data['items'] ?? [], $issues),
            landmarks: $this->stringMap($data['landmarks'] ?? [], 'landmarks', $issues),
            kinds: $this->stringMap($data['kinds'] ?? [], 'kinds', $issues),
            issues: $issues,
            hash: $hash,
        );
    }

    /**
     * @param  list<string>  $issues
     * @return list<array{pattern: string, axes: array<string, list<string>>}>
     */
    private function rules(mixed $rules, array &$issues): array
    {
        if (! is_array($rules)) {
            $issues[] = 'Manifest [rules] must be an array of pattern => axes.';

            return [];
        }

        $parsed = [];

        foreach ($rules as $pattern => $axes) {
            $normalized = is_string($pattern) ? $this->axes($axes) : null;

            if ($normalized === null) {
                $issues[] = sprintf('Manifest rule [%s] is skipped: expected pattern => [axis => value(s)].', (string) $pattern);

                continue;
            }

            $parsed[] = ['pattern' => ltrim($pattern, '\\'), 'axes' => $normalized];
        }

        return $parsed;
    }

    /**
     * @param  list<string>  $issues
     * @return array<string, array<string, list<string>>>
     */
    private function items(mixed $items, array &$issues): array
    {
        if (! is_array($items)) {
            $issues[] = 'Manifest [items] must be an array of FQCN => axes.';

            return [];
        }

        $parsed = [];

        foreach ($items as $fqcn => $axes) {
            $normalized = is_string($fqcn) ? $this->axes($axes) : null;

            if ($normalized === null) {
                $issues[] = sprintf('Manifest item [%s] is skipped: expected FQCN => [axis => value(s)].', (string) $fqcn);

                continue;
            }

            $parsed[ltrim($fqcn, '\\')] = $normalized;
        }

        return $parsed;
    }

    /**
     * @param  list<string>  $issues
     * @return array<string, string>
     */
    private function stringMap(mixed $map, string $section, array &$issues): array
    {
        if (! is_array($map)) {
            $issues[] = sprintf('Manifest [%s] must be an array of strings.', $section);

            return [];
        }

        $parsed = [];

        foreach ($map as $key => $value) {
            if (! is_string($key) || ! is_string($value) || $key === '' || $value === '') {
                $issues[] = sprintf('Manifest [%s] entry [%s] is skipped: expected a string key and value.', $section, (string) $key);

                continue;
            }

            $parsed[ltrim($key, '\\')] = ltrim($value, '\\');
        }

        return $parsed;
    }

    /**
     * @return array<string, list<string>>|null
     */
    private function axes(mixed $axes): ?array
    {
        if (! is_array($axes)) {
            return null;
        }

        $normalized = [];

        foreach ($axes as $key => $values) {
            if (! is_string($key) || $key === '') {
                return null;
            }

            $values = is_array($values) ? $values : [$values];

            if ($values === [] || ! array_all($values, static fn (mixed $value): bool => is_string($value) && $value !== '')) {
                return null;
            }

            /** @var list<string> $values */
            $normalized[$key] = array_values(array_unique($values));
        }

        return $normalized;
    }
}
