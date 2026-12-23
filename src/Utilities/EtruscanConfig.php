<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

/**
 * The typed reading of `config/etruscan.php`. Every key is read here and
 * nowhere else, so a default lives in exactly two places: the published
 * config file and this class.
 */
final class EtruscanConfig
{
    /** Scanned when `scanned_folders` is left unset, each only where it exists. */
    private const array CONVENTIONAL_ROOTS = ['app', 'src'];

    /**
     * Absolute path to the knowledge folder. A configured path is taken as
     * written; left unset, KnowledgeLocation picks `.etruscan/knowledge/`, or
     * the old `knowledge/` while the entries are still there.
     */
    public static function knowledgePath(): string
    {
        return self::knowledgeIsConfigured()
            ? AbsolutePathResolver::resolve(self::string('knowledge_path', KnowledgeLocation::DEFAULT))
            : KnowledgeLocation::resolve();
    }

    public static function knowledgeIsConfigured(): bool
    {
        return self::string('knowledge_path', '') !== '';
    }

    /**
     * Absolute path to the tests folder, `tests/` at the app root unless
     * configured: where spec ids are looked up as test groups.
     */
    public static function testsPath(): string
    {
        return AbsolutePathResolver::resolve(self::string('tests_path', 'tests'));
    }

    /**
     * An explicit list is taken as written, missing entries included, so a
     * mistyped root is reported rather than silently skipped. Left unset, the
     * conventional roots are scanned where they exist: a stock Laravel app has
     * no `src/`, and absence it never asked about must not mark its scan
     * incomplete. When neither exists, `app` is kept so the gap is still reported.
     *
     * @return list<string>
     */
    public static function scannedFolders(): array
    {
        $scannedFolders = config('etruscan.scanned_folders');

        // A blank `ETRUSCAN_SCANNED_FOLDERS=` is unset, not "scan nothing": an
        // empty scan would report every entry as broken.
        if ($scannedFolders !== null && ! (is_string($scannedFolders) && trim($scannedFolders) === '')) {
            return ScannedFolderResolver::resolve($scannedFolders);
        }

        $conventional = ScannedFolderResolver::resolve(self::CONVENTIONAL_ROOTS);
        $existing = array_values(array_filter($conventional, is_dir(...)));

        return $existing !== [] ? $existing : [$conventional[0]];
    }

    private static function string(string $key, string $default): string
    {
        $value = config('etruscan.'.$key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
