<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * The rule violations a team has accepted for now, committed next to the
 * notes so a rule can be switched on in CI before the old code is fixed:
 * only new violations fail. Each entry is `rule-id|class:From|class:To`.
 */
#[\EtruscanNode('rule-baseline')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('check')]
#[\EtruscanContext('knowledge')]
final readonly class RuleBaseline
{
    public const string FILE_NAME = 'rules-baseline.json';

    public const int VERSION = 1;

    public static function path(): string
    {
        return EtruscanConfig::vaultPath().'/'.self::FILE_NAME;
    }

    /**
     * @return array<string, true>
     */
    public function read(): array
    {
        $path = self::path();

        if (! File::isFile($path)) {
            return [];
        }

        $data = json_decode(File::get($path), true);

        if (! is_array($data) || ($data['version'] ?? null) !== self::VERSION || ! is_array($data['violations'] ?? null)) {
            return [];
        }

        $keys = [];

        foreach ($data['violations'] as $key) {
            if (is_string($key)) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    /**
     * @param  list<string>  $violations
     */
    public function write(array $violations): void
    {
        $violations = array_values(array_unique($violations));
        sort($violations);

        File::ensureDirectoryExists(dirname(self::path()));
        File::put(
            self::path(),
            json_encode(['version' => self::VERSION, 'violations' => $violations], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        );
    }
}
