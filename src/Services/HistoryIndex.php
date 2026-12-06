<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\ReportsDirectoryPreparer;

/**
 * What git remembers about each inventory item over the recent commits:
 * how often it changed, when it last changed, how many people changed it,
 * and which items tend to change with it. Read with one `git log`, written
 * to `.reports/history.json`, machine-local like the inventory. Author
 * identities are counted, never stored.
 *
 * @phpstan-type HistoryItem array{changes: int, last: string, authors: int, partners: array<string, int>}
 * @phpstan-type HistoryData array{version: int, commits: int, items: array<string, HistoryItem>}
 */
#[\EtruscanNode('history-index')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('evidence')]
final class HistoryIndex
{
    public const string FILE_NAME = 'history.json';

    public const int VERSION = 1;

    /** Commits touching more items than this are sweeping changes, left out of co-change. */
    public const int SWEEP_LIMIT = 30;

    /** Partners kept per item. */
    public const int PARTNER_LIMIT = 3;

    /** A pair must change together at least this often to count as partners. */
    public const int PARTNER_MINIMUM = 2;

    /** @var array{key: string, data: HistoryData|null}|null */
    private ?array $memo = null;

    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @return int|null Commits read, or null when history is off or git is unavailable.
     */
    public function write(string $vaultPath, array $scannedClasses, ?string $root = null): ?int
    {
        $limit = EtruscanConfig::historyCommits();
        $root = realpath($root ?? base_path());

        if ($limit <= 0 || $root === false) {
            return null;
        }

        $log = $this->gitLog($root, $limit);

        if ($log === null) {
            return null;
        }

        $idsByPath = [];

        foreach ($scannedClasses as $scannedClass) {
            if (str_starts_with($scannedClass->sourcePath, $root.DIRECTORY_SEPARATOR)) {
                $idsByPath[str_replace(DIRECTORY_SEPARATOR, '/', substr($scannedClass->sourcePath, strlen($root) + 1))][] = $scannedClass->itemId();
            }
        }

        $stats = [];
        $pairs = [];
        $commits = 0;

        foreach (explode("\x1e", $log) as $chunk) {
            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $chunk)), static fn (string $line): bool => $line !== ''));

            if ($lines === []) {
                continue;
            }

            $commits++;
            [$date, $author] = array_pad(explode("\x1f", array_shift($lines), 2), 2, '');
            $ids = [];

            foreach ($lines as $path) {
                foreach ($idsByPath[$path] ?? [] as $id) {
                    $ids[$id] = true;
                }
            }

            foreach (array_keys($ids) as $id) {
                $stats[$id] ??= ['changes' => 0, 'last' => substr($date, 0, 10), 'authors' => []];
                $stats[$id]['changes']++;
                $stats[$id]['authors'][hash('xxh3', strtolower($author))] = true;
            }

            if (count($ids) > 1 && count($ids) <= self::SWEEP_LIMIT) {
                foreach (array_keys($ids) as $id) {
                    foreach (array_keys($ids) as $other) {
                        if ($id !== $other) {
                            $pairs[$id][$other] = ($pairs[$id][$other] ?? 0) + 1;
                        }
                    }
                }
            }
        }

        $items = [];

        foreach ($stats as $id => $stat) {
            $partners = array_filter($pairs[$id] ?? [], static fn (int $count): bool => $count >= self::PARTNER_MINIMUM);
            uksort($partners, static fn (string $a, string $b): int => [$partners[$b], $a] <=> [$partners[$a], $b]);

            $items[$id] = [
                'changes' => $stat['changes'],
                'last' => $stat['last'],
                'authors' => count($stat['authors']),
                'partners' => array_slice($partners, 0, self::PARTNER_LIMIT, preserve_keys: true),
            ];
        }

        ksort($items);

        ReportsDirectoryPreparer::prepare($vaultPath.'/.reports');
        File::replace(
            $this->path($vaultPath),
            json_encode(['version' => self::VERSION, 'commits' => $commits, 'items' => (object) $items], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
            0666 & ~umask(),
        );

        return $commits;
    }

    /**
     * @return HistoryItem|null
     */
    public function item(string $vaultPath, string $id): ?array
    {
        return $this->read($vaultPath)['items'][$id] ?? null;
    }

    /**
     * @return HistoryData|null
     */
    public function read(string $vaultPath): ?array
    {
        $path = $this->path($vaultPath);

        if (! File::isFile($path)) {
            return null;
        }

        clearstatcache(true, $path);
        $key = $path.'|'.filemtime($path).'|'.filesize($path);

        if ($this->memo === null || $this->memo['key'] !== $key) {
            $this->memo = ['key' => $key, 'data' => $this->decode($path)];
        }

        return $this->memo['data'];
    }

    /**
     * Newest first: the first time an item is seen is its last change.
     */
    private function gitLog(string $root, int $limit): ?string
    {
        $process = @proc_open(
            ['git', '-C', $root, 'log', '--no-merges', '-n', (string) $limit, '--relative', '--name-only', '--format=%x1e%aI%x1f%ae'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (! is_resource($process)) {
            return null;
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && is_string($output) ? $output : null;
    }

    /** @return HistoryData|null */
    private function decode(string $path): ?array
    {
        $data = json_decode(File::get($path), true);

        if (! is_array($data) || ($data['version'] ?? null) !== self::VERSION || ! is_array($data['items'] ?? null)) {
            return null;
        }

        foreach ($data['items'] as $item) {
            if (! is_array($item) || ! is_int($item['changes'] ?? null) || ! is_string($item['last'] ?? null) || ! is_array($item['partners'] ?? null)) {
                return null;
            }
        }

        /** @var HistoryData $data */
        return $data;
    }

    private function path(string $vaultPath): string
    {
        return $vaultPath.'/.reports/'.self::FILE_NAME;
    }
}
