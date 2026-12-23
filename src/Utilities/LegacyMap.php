<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

use Symfony\Component\Finder\Finder;
use WellDigit\Etruscan\Services\FrontmatterParser;

/**
 * Where a 1.x project kept its map: the generated notes, their marker and
 * the manifest. Read from the keys a published 1.x config may still hold,
 * with the 1.x defaults behind them. Only the upgrade and the check that
 * points at it look here.
 */
final class LegacyMap
{
    public static function vaultPath(): string
    {
        return AbsolutePathResolver::resolve(self::string('vault_path', '.etruscan'));
    }

    public static function manifestPath(): string
    {
        return AbsolutePathResolver::resolve(self::string('manifest_path', 'etruscan.php'));
    }

    /**
     * The frontmatter key 1.x stamped on every generated note.
     */
    public static function markerKey(): string
    {
        return self::string('generated_marker', 'generated_by');
    }

    /**
     * The generated notes still in the vault, with what identifies them.
     *
     * @return list<array{path: string, alias: string, fqcn: string, body: string}>
     */
    public static function notes(): array
    {
        $vaultPath = self::vaultPath();

        if (! is_dir($vaultPath)) {
            return [];
        }

        $frontmatterParser = new FrontmatterParser;
        $notes = [];

        foreach (Finder::create()->files()->name('*.md')->in($vaultPath)->sortByName() as $file) {
            $parsed = $frontmatterParser($file->getContents());
            $alias = $parsed['frontmatter']['alias'] ?? null;
            $fqcn = $parsed['frontmatter']['fqcn'] ?? null;

            if ($parsed !== null && is_string($alias) && is_string($fqcn) && array_key_exists(self::markerKey(), $parsed['frontmatter'])) {
                $notes[] = ['path' => $file->getPathname(), 'alias' => $alias, 'fqcn' => $fqcn, 'body' => $parsed['body']];
            }
        }

        return $notes;
    }

    private static function string(string $key, string $default): string
    {
        $value = config('etruscan.'.$key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
