<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Utilities;

/**
 * App-relative source paths, so committed and shared files never carry the
 * absolute layout of one developer's machine.
 */
final class SourcePathRelativizer
{
    public static function relativize(string $sourcePath): string
    {
        foreach ([base_path(), getcwd()] as $rootPath) {
            if (! is_string($rootPath) || $rootPath === '') {
                continue;
            }

            $rootPath .= DIRECTORY_SEPARATOR;

            if (str_starts_with($sourcePath, $rootPath)) {
                return substr($sourcePath, strlen($rootPath));
            }
        }

        return $sourcePath;
    }
}
