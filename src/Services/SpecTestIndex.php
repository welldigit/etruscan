<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Symfony\Component\Finder\Finder;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * Which test files cover which spec, read from the group tags people already
 * write: Pest's ->group('refund-cap'), PHPUnit's #[Group('refund-cap')] and
 * the @group annotation. A text scan, not a test run: it says a test is
 * tagged with the spec, not that it passes.
 */
#[\EtruscanNode('spec-test-index')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final readonly class SpecTestIndex
{
    private const string GROUP_CALL = '/->group\(([^)]*)\)/';

    private const string GROUP_ATTRIBUTE = '/#\[\s*(?:[\w\\\\]*\\\\)?Group\(\s*([^)]*)\)/';

    private const string GROUP_ANNOTATION = '/@group\s+([\w.:-]+)/';

    private const string QUOTED = '/[\'"]([^\'"]+)[\'"]/';

    /**
     * @return array<string, list<string>> Group name => app-relative test files tagged with it.
     */
    public function __invoke(?string $path = null): array
    {
        $path ??= EtruscanConfig::testsPath();

        if (! is_dir($path)) {
            return [];
        }

        $groups = [];

        foreach (Finder::create()->files()->name('*.php')->in($path)->sortByName() as $file) {
            $relative = SourcePathRelativizer::relativize($file->getRealPath() ?: $file->getPathname());

            foreach ($this->groupsIn($file->getContents()) as $group) {
                $groups[$group][$relative] = true;
            }
        }

        return array_map(array_keys(...), $groups);
    }

    /**
     * @return list<string>
     */
    private function groupsIn(string $contents): array
    {
        $groups = [];

        foreach ([self::GROUP_CALL, self::GROUP_ATTRIBUTE] as $pattern) {
            preg_match_all($pattern, $contents, $calls);

            foreach ($calls[1] as $arguments) {
                preg_match_all(self::QUOTED, $arguments, $names);
                $groups = [...$groups, ...$names[1]];
            }
        }

        preg_match_all(self::GROUP_ANNOTATION, $contents, $annotations);

        return array_values(array_unique([...$groups, ...$annotations[1]]));
    }
}
