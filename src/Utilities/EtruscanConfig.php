<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

/**
 * The typed reading of `config/etruscan.php`. Every key is read here and
 * nowhere else, so a default lives in exactly two places — the published config
 * file and this class — instead of being retyped at each call site, where one
 * stale literal is enough to send a command and a tool to different vaults.
 * Returning settled types also keeps `mixed` from leaking out of `config()`
 * into the rest of the package.
 */
#[\EtruscanNode('etruscan-config')]
#[\EtruscanLayer('utility')]
#[\EtruscanContext('cli')]
#[\EtruscanContext('mcp')]
#[\EtruscanContext('usage')]
final class EtruscanConfig
{
    /** Scanned when `scanned_folders` is left unset, each only where it exists. */
    private const array CONVENTIONAL_ROOTS = ['app', 'src'];

    /** Tokens the orientation index may cost in every session, by default. */
    public const int DEFAULT_ORIENTATION_BUDGET = 1500;

    /** History is opt-in: on a young repository change counts are noise. */
    public const int DEFAULT_HISTORY_COMMITS = 0;

    /**
     * Absolute path to the vault, resolved against the app base path when the
     * configured value is relative.
     */
    public static function vaultPath(?string $override = null): string
    {
        if ($override !== null && $override !== '') {
            return AbsolutePathResolver::resolve($override);
        }

        return AbsolutePathResolver::resolve(self::string('vault_path', '.etruscan'));
    }

    /**
     * Absolute path to the inventory manifest, `etruscan.php` at the app root
     * unless configured. The file is optional: without it every class is
     * still inventoried, classified only by its own attributes and its kind.
     */
    public static function manifestPath(): string
    {
        return AbsolutePathResolver::resolve(self::string('manifest_path', 'etruscan.php'));
    }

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
     * Token budget for the orientation index (map.md), the one Etruscan file
     * loaded into every session. Zero or less switches the cap off.
     */
    public static function orientationBudget(): int
    {
        $budget = config('etruscan.orientation_budget', self::DEFAULT_ORIENTATION_BUDGET);

        return is_numeric($budget) ? (int) $budget : self::DEFAULT_ORIENTATION_BUDGET;
    }

    /**
     * The frontmatter key marking a note as generated — the flag that tells the
     * writer what it may rewrite and the readers what belongs to the map.
     */
    public static function markerKey(): string
    {
        return self::string('generated_marker', 'generated_by');
    }

    public static function markerValue(): string
    {
        return self::string('generated_value', 'etruscan');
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
        // empty scan would let generation sweep every note without human words.
        if ($scannedFolders !== null && ! (is_string($scannedFolders) && trim($scannedFolders) === '')) {
            return ScannedFolderResolver::resolve($scannedFolders);
        }

        $conventional = ScannedFolderResolver::resolve(self::CONVENTIONAL_ROOTS);
        $existing = array_values(array_filter($conventional, is_dir(...)));

        return $existing !== [] ? $existing : [$conventional[0]];
    }

    public static function exportAxis(): string
    {
        $groupBy = self::groupBy();

        return $groupBy === null || trim($groupBy) === '' ? 'context' : trim(explode(',', $groupBy)[0]);
    }

    public static function groupBy(): ?string
    {
        $groupBy = config('etruscan.group_by');

        if (is_array($groupBy)) {
            return implode(',', array_filter($groupBy, is_string(...)));
        }

        return is_string($groupBy) ? $groupBy : null;
    }

    /**
     * @return array<string, list<string>>
     */
    public static function vocabulary(): array
    {
        /** @var array<string, list<string>> $vocabulary */
        $vocabulary = (array) config('etruscan.vocabulary', []);

        return $vocabulary;
    }

    /**
     * Defaults to on, and a null stays on: an unset key and an explicitly-null
     * one are the same statement of "not configured", and silently switching
     * measurement off is the wrong reading of silence.
     */
    public static function usageTracking(): bool
    {
        $usageTracking = config('etruscan.usage_tracking', true);

        return $usageTracking === null || (bool) $usageTracking;
    }

    /**
     * Characters per token for the usage report's estimate. Clamped to at
     * least one so a mistyped zero cannot divide by itself.
     */
    public static function charsPerToken(): int
    {
        $charsPerToken = config('etruscan.chars_per_token', TokenEstimator::DEFAULT_CHARS_PER_TOKEN);

        return is_numeric($charsPerToken) ? max((int) $charsPerToken, 1) : TokenEstimator::DEFAULT_CHARS_PER_TOKEN;
    }

    /**
     * Absolute path to a Clover coverage report, or null when none is
     * configured. When set, test traces carry line coverage per class.
     */
    public static function coverageReport(): ?string
    {
        $value = config('etruscan.coverage_report');

        return is_string($value) && $value !== '' ? AbsolutePathResolver::resolve($value) : null;
    }

    /**
     * Absolute path to a PHP coverage report (`--coverage-php`), or null.
     * When set, each class is tied to the test files that executed it.
     */
    public static function testCoverageReport(): ?string
    {
        $value = config('etruscan.test_coverage_report');

        return is_string($value) && $value !== '' ? AbsolutePathResolver::resolve($value) : null;
    }

    /**
     * Whether the map tools are served at all. Off, neither the standalone
     * server nor Laravel Boost offers them: the bare arm of etruscan:eval
     * switches them off this way, through ETRUSCAN_TOOLS=false.
     */
    public static function serveTools(): bool
    {
        return (bool) config('etruscan.serve_tools', true);
    }

    /**
     * Whether tests that request a route count as tests of its controller.
     */
    public static function linkRoutes(): bool
    {
        return (bool) config('etruscan.link_routes', true);
    }

    /**
     * How many recent commits the history evidence reads; zero or less
     * switches it off.
     */
    public static function historyCommits(): int
    {
        $commits = config('etruscan.history_commits', self::DEFAULT_HISTORY_COMMITS);

        return is_numeric($commits) ? (int) $commits : self::DEFAULT_HISTORY_COMMITS;
    }

    private static function string(string $key, string $default): string
    {
        $value = config('etruscan.'.$key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
