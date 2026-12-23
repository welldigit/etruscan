<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Utilities\Git;

/**
 * What changed in a class since a person last checked the knowledge about
 * it. The witness hash says *that* the code moved; git says *how*: the
 * commit that wrote the witness into the entry is the moment of the check,
 * so the commits and the diff of the class since then are exactly what the
 * reviewer has to read. A witness not committed yet is compared with HEAD.
 *
 * @phpstan-type Change array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}
 */
#[\EtruscanNode('witness-history')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('evidence')]
final readonly class WitnessHistory
{
    /** Commits listed per class. */
    public const int COMMIT_LIMIT = 5;

    /**
     * @param  string  $entryPath  Absolute path to the knowledge file holding the witness.
     * @param  string  $witness  The hash recorded when a person last checked the words.
     * @param  string  $sourcePath  Absolute path to the code the witness is about.
     * @return Change|null Null when git cannot tell (no git, not a repository, file outside it).
     */
    public function since(string $entryPath, string $witness, string $sourcePath): ?array
    {
        $directory = dirname($sourcePath);
        // --follow, so moving the entry to another folder is not mistaken for a check.
        $stamp = Git::run(dirname($entryPath), ['log', '--follow', '-n', '1', '--format=%H%x1f%as', '-S'.$witness, '--', $entryPath]);

        if ($stamp === null) {
            return null;
        }

        [$base, $since] = array_pad(explode("\x1f", trim($stamp), 2), 2, null);

        if ($base === null || $base === '') {
            [$base, $since] = ['HEAD', null];
        }

        $numstat = Git::run($directory, ['diff', '--numstat', $base, '--', $sourcePath]);

        if ($numstat === null) {
            return null;
        }

        $added = 0;
        $removed = 0;

        foreach (array_filter(explode("\n", $numstat)) as $line) {
            [$plus, $minus] = array_pad(explode("\t", $line), 2, '0');
            $added += (int) $plus;
            $removed += (int) $minus;
        }

        $log = $base === 'HEAD' ? '' : (Git::run($directory, ['log', '-n', (string) self::COMMIT_LIMIT, '--format=%h %as %s', $base.'..HEAD', '--', $sourcePath]) ?? '');

        return [
            'since' => $since,
            'base' => $base,
            'commits' => array_values(array_filter(explode("\n", trim($log)))),
            'added' => $added,
            'removed' => $removed,
            'diff' => Git::run($directory, ['diff', '--no-color', $base, '--', $sourcePath]) ?? '',
        ];
    }

    /**
     * Paths changed between a ref and the working tree, absolute, for
     * narrowing the review to what a pull request touched.
     *
     * @return list<string>|null Null when git cannot tell.
     */
    public function changedSince(string $ref, string $directory): ?array
    {
        $root = Git::run($directory, ['rev-parse', '--show-toplevel']);
        $names = Git::run($directory, ['diff', '--name-only', $ref]);
        $untracked = Git::run($directory, ['ls-files', '--others', '--exclude-standard', '--full-name']);

        if ($root === null || $names === null) {
            return null;
        }

        $root = trim($root);

        return array_values(array_unique(array_map(
            static fn (string $path): string => $root.'/'.$path,
            array_filter([...explode("\n", $names), ...explode("\n", $untracked ?? '')]),
        )));
    }
}
