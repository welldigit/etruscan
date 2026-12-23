<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

use Symfony\Component\Finder\Finder;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Services\FrontmatterParser;

/**
 * Where knowledge lives when `knowledge_path` is not configured:
 * `.etruscan/knowledge/`, or the `knowledge/` folder at the app root that
 * was the default through 1.7, for as long as the entries are still there.
 * An upgrade must never make a team's words disappear.
 */
#[\EtruscanNode('knowledge-location')]
#[\EtruscanLayer('utility')]
#[\EtruscanContext('knowledge')]
final class KnowledgeLocation
{
    public const string DEFAULT = '.etruscan/knowledge';

    /** The default through 1.7. */
    public const string LEGACY = 'knowledge';

    /**
     * The folder in use. The default folder may exist without holding any
     * entry, as the notes of a map grouped by an axis with a value
     * `knowledge` land there too, so entries decide and not the folder.
     */
    public static function resolve(): string
    {
        $default = base_path(self::DEFAULT);

        return ! self::holdsEntries($default) && self::holdsEntries(base_path(self::LEGACY))
            ? base_path(self::LEGACY)
            : $default;
    }

    /**
     * Whether a folder holds at least one knowledge entry: a project may
     * well have a `knowledge/` folder that has nothing to do with Etruscan.
     */
    public static function holdsEntries(string $directory): bool
    {
        if (! is_dir($directory)) {
            return false;
        }

        $frontmatterParser = new FrontmatterParser;

        foreach (Finder::create()->files()->name('*.md')->in($directory) as $file) {
            $frontmatter = $frontmatterParser($file->getContents())['frontmatter'] ?? [];
            $id = $frontmatter['id'] ?? null;
            $type = $frontmatter['type'] ?? null;

            if (is_string($id) && $id !== '' && is_string($type) && KnowledgeType::tryFrom($type) !== null
                && ! array_key_exists(EtruscanConfig::markerKey(), $frontmatter)) {
                return true;
            }
        }

        return false;
    }
}
