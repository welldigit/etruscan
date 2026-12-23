<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

/**
 * Runs one git command and hands back its output, or null when git is
 * missing, the folder is not a repository or the command fails. Every
 * caller treats git as optional evidence: no answer means "say so", never
 * an error.
 */
#[\EtruscanNode('git')]
#[\EtruscanLayer('utility')]
#[\EtruscanContext('evidence')]
final class Git
{
    /**
     * @param  string  $directory  Any folder inside the repository; git finds the root itself.
     * @param  list<string>  $arguments  Arguments after `git -C <directory>`.
     */
    public static function run(string $directory, array $arguments): ?string
    {
        if (! is_dir($directory)) {
            return null;
        }

        $process = @proc_open(
            ['git', '-C', $directory, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            return null;
        }

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && is_string($output) ? $output : null;
    }
}
