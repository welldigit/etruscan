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
 * The commit that adds a file is not an edit of it: on a young repository
 * every class was created in the window, and counting that commit made
 * "changes" measure how new a class is. So each item keeps its edits after
 * creation apart, co-change only counts commits that edit both classes, and
 * the history as a whole says when it is too thin to mean much (one author,
 * few commits, most classes new), instead of serving noise as signal.
 *
 * @phpstan-type HistoryItem array{changes: int, edits: int, created: bool, last: string, authors: int, partners: array<string, int>}
 * @phpstan-type HistoryData array{version: int, commits: int, authors: int, first: string|null, items: array<string, HistoryItem>}
 */
#[\EtruscanNode('history-index')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('evidence')]
final class HistoryIndex
{
    public const string FILE_NAME = 'history.json';

    public const int VERSION = 2;

    /** Commits touching more items than this are sweeping changes, left out of co-change. */
    public const int SWEEP_LIMIT = 30;

    /** Partners kept per item. */
    public const int PARTNER_LIMIT = 3;

    /** A pair must change together at least this often to count as partners. */
    public const int PARTNER_MINIMUM = 2;

    /** Below this many commits the history is thin. */
    public const int THIN_COMMITS = 100;

    /** Below this many authors the history is thin: nobody's changes can be told from anybody's. */
    public const int THIN_AUTHORS = 2;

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
        $authors = [];
        $first = null;

        foreach (explode("\x1e", $log) as $chunk) {
            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $chunk)), static fn (string $line): bool => $line !== ''));

            if ($lines === []) {
                continue;
            }

            $commits++;
            [$date, $author] = array_pad(explode("\x1f", array_shift($lines), 2), 2, '');
            $authorKey = hash('xxh3', strtolower($author));
            $authors[$authorKey] = true;
            $first = substr($date, 0, 10);
            $touched = [];

            foreach ($lines as $line) {
                $fields = explode("\t", $line);
                $path = (string) end($fields);
                $added = str_starts_with($fields[0], 'A') && count($fields) > 1;

                foreach ($idsByPath[$path] ?? [] as $id) {
                    $touched[$id] = ($touched[$id] ?? false) || $added;
                }
            }

            foreach ($touched as $id => $added) {
                $stats[$id] ??= ['changes' => 0, 'edits' => 0, 'created' => false, 'last' => substr($date, 0, 10), 'authors' => []];
                $stats[$id]['changes']++;
                $stats[$id]['edits'] += $added ? 0 : 1;
                $stats[$id]['created'] = $stats[$id]['created'] || $added;
                $stats[$id]['authors'][$authorKey] = true;
            }

            $edited = array_keys(array_filter($touched, static fn (bool $added): bool => ! $added));

            if (count($edited) > 1 && count($touched) <= self::SWEEP_LIMIT) {
                foreach ($edited as $id) {
                    foreach ($edited as $other) {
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
                'edits' => $stat['edits'],
                'created' => $stat['created'],
                'last' => $stat['last'],
                'authors' => count($stat['authors']),
                'partners' => array_slice($partners, 0, self::PARTNER_LIMIT, preserve_keys: true),
            ];
        }

        ksort($items);

        ReportsDirectoryPreparer::prepare($vaultPath.'/.reports');
        File::replace(
            $this->path($vaultPath),
            json_encode(['version' => self::VERSION, 'commits' => $commits, 'authors' => count($authors), 'first' => $first, 'items' => (object) $items], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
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
     * Why the history is too thin to rank by, or an empty list when it is
     * not: one author means change counts say nothing about ownership or
     * spread, few commits mean they say little at all, and a window in which
     * most classes were created mostly measures how new each class is. The
     * caller says so beside the numbers rather than hiding them.
     *
     * @param  HistoryData  $history
     * @return list<string>
     */
    public static function thinness(array $history): array
    {
        $created = count(array_filter($history['items'], static fn (array $item): bool => $item['created']));

        return array_values(array_filter([
            $history['authors'] < self::THIN_AUTHORS ? sprintf('%d author', $history['authors']) : null,
            $history['commits'] < self::THIN_COMMITS ? sprintf('%d commit(s)', $history['commits']) : null,
            $history['items'] !== [] && $created * 2 > count($history['items']) ? sprintf('%d of %d changed classes were created in it', $created, count($history['items'])) : null,
        ]));
    }

    /**
     * Newest first: the first time an item is seen is its last change.
     */
    private function gitLog(string $root, int $limit): ?string
    {
        $process = @proc_open(
            ['git', '-C', $root, 'log', '--no-merges', '-n', (string) $limit, '--relative', '--name-status', '--format=%x1e%aI%x1f%ae'],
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

        if (! is_int($data['commits'] ?? null) || ! is_int($data['authors'] ?? null)) {
            return null;
        }

        foreach ($data['items'] as $item) {
            if (! is_array($item) || ! is_int($item['changes'] ?? null) || ! is_int($item['edits'] ?? null) || ! is_string($item['last'] ?? null) || ! is_array($item['partners'] ?? null)) {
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
