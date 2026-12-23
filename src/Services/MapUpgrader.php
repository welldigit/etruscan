<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use Throwable;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Payloads\UpgradeReport;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\LegacyMap;

/**
 * Takes a project from the 1.x map to 2.0 without losing what people wrote:
 * a note's description becomes the comment above its class, anything else
 * written in the note becomes a page about that class, and aliases in the
 * knowledge folder become class names. Only then are the generated notes
 * and the map attributes removed.
 */
final readonly class MapUpgrader
{
    public function __construct(
        private MapSourceEditor $mapSourceEditor,
        private KnowledgeBase $knowledgeBase,
        private KnowledgeWriter $knowledgeWriter,
        private KnowledgeStamper $knowledgeStamper,
    ) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     */
    public function __invoke(array $scannedClasses, bool $dryRun = false): UpgradeReport
    {
        $notes = LegacyMap::notes();
        $known = [];

        foreach ($scannedClasses as $scannedClass) {
            $known[strtolower($scannedClass->fqcn)] = $scannedClass->fqcn;
        }

        $sources = [];

        foreach (array_unique(array_map(static fn (ScannedClass $class): string => $class->sourcePath, $scannedClasses)) as $path) {
            $sources[$path] = File::get($path);
        }

        $aliases = $this->aliases($notes, $sources);
        $entries = $this->rename($aliases, $dryRun);

        // Every witness that still matches moves to this version's hashes
        // while the source is as it was, so only real drift is left.
        if (! $dryRun) {
            $this->knowledgeStamper->stampMissing($scannedClasses);
        }

        $descriptions = [];
        $pages = [];
        $delete = [];
        $kept = [];
        $takenIds = ($this->knowledgeBase)();

        foreach ($notes as $note) {
            $words = $this->words($note['body'], $aliases);
            $fqcn = $known[strtolower($note['fqcn'])] ?? null;

            if ($fqcn === null && ($words['description'] !== '' || $words['manual'] !== '')) {
                $kept[] = $note['path'];

                continue;
            }

            $delete[] = $note['path'];

            // A comment cannot hold the characters that end it.
            if (str_contains($words['description'], '*/')) {
                $words = ['description' => '', 'manual' => trim($words['description']."\n\n".$words['manual'])];
            }

            if ($fqcn === null) {
                continue;
            }

            if ($words['description'] !== '') {
                $descriptions[strtolower($fqcn)] = $words['description'];
            }

            if ($words['manual'] !== '') {
                $id = isset($takenIds[$note['alias']]) ? $note['alias'].'-note' : $note['alias'];
                $pages[EtruscanConfig::knowledgePath().'/notes/'.$id.'.md'] = $this->page($id, $fqcn, $words['manual']);
            }
        }

        $files = 0;

        foreach ($sources as $path => $contents) {
            $edited = ($this->mapSourceEditor)($contents, $descriptions);

            if ($edited === $contents) {
                continue;
            }

            $files++;

            if (! $dryRun) {
                File::replace($path, $edited, fileperms($path) & 0777);
            }
        }

        $delete = [...$delete, ...$this->generatedFiles()];

        if (! $dryRun) {
            foreach ($pages as $path => $content) {
                File::ensureDirectoryExists(dirname($path));
                File::put($path, $content);
            }

            $this->knowledgeStamper->stampMissing($scannedClasses);
            $this->moveBaseline();
            File::delete($delete);
            $this->pruneEmptyFolders(LegacyMap::vaultPath());
        }

        return new UpgradeReport(
            files: $files,
            comments: count($descriptions),
            pages: array_keys($pages),
            entries: $entries,
            removed: count($delete),
            kept: $kept,
        );
    }

    /**
     * Every alias the map gave a class: in its notes, on the classes and in
     * the manifest.
     *
     * @param  list<array{path: string, alias: string, fqcn: string, body: string}>  $notes
     * @param  array<string, string>  $sources
     * @return array<string, string> Lower-cased alias => FQCN.
     */
    private function aliases(array $notes, array $sources): array
    {
        $aliases = [];

        foreach ($notes as $note) {
            $aliases[$note['alias']] = $note['fqcn'];
        }

        try {
            $manifest = is_file(LegacyMap::manifestPath()) ? (static fn (string $file): mixed => require $file)(LegacyMap::manifestPath()) : [];
        } catch (Throwable) {
            $manifest = [];
        }

        $landmarks = is_array($manifest) ? ($manifest['landmarks'] ?? []) : [];

        foreach (is_array($landmarks) ? $landmarks : [] as $alias => $fqcn) {
            if (is_string($alias) && is_string($fqcn)) {
                $aliases[$alias] = ltrim($fqcn, '\\');
            }
        }

        foreach ($sources as $contents) {
            $aliases = [...$aliases, ...$this->mapSourceEditor->aliases($contents)];
        }

        return array_change_key_case($aliases);
    }

    /**
     * @param  array<string, string>  $aliases
     * @return int Entries that named a class by its alias.
     */
    private function rename(array $aliases, bool $dryRun): int
    {
        $renamed = 0;

        foreach (($this->knowledgeBase)() as $entry) {
            $name = static fn (string $reference): string => $aliases[strtolower($reference)] ?? $reference;
            $about = array_values(array_unique(array_map($name, $entry->about)));
            $witness = [];

            foreach ($entry->witness as $reference => $hash) {
                $witness[$name((string) $reference)] = $hash;
            }

            if ($about === $entry->about && $witness === $entry->witness) {
                continue;
            }

            $renamed++;

            if (! $dryRun) {
                $this->knowledgeWriter->writeAbout($entry->path, $about);
                $this->knowledgeWriter->writeWitness($entry->path, $witness);
            }
        }

        return $renamed;
    }

    /**
     * The words a person put in a note: the description, and whatever stands
     * outside the generated sections. Aliases become class names.
     *
     * @param  array<string, string>  $aliases
     * @return array{description: string, manual: string}
     */
    private function words(string $body, array $aliases): array
    {
        $description = [];
        $manual = [];
        $section = null;

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            $line = rtrim($line);

            if (in_array($line, ['## Description', '## References', '## Referenced by'], true)) {
                $section = $line;

                continue;
            }

            if ($section === '## Description' && ! str_starts_with($line, '## ')) {
                $description[] = $line;

                continue;
            }

            if (in_array($section, ['## References', '## Referenced by'], true) && ($line === '' || preg_match('/^- \[\[[^\]]+\]\]$/', $line) === 1)) {
                continue;
            }

            $section = null;

            if (! str_starts_with($line, '%% Manual notes below')) {
                $manual[] = $line;
            }
        }

        $name = static fn (string $alias): ?string => isset($aliases[strtolower($alias)]) ? '`'.class_basename($aliases[strtolower($alias)]).'`' : null;

        // [[alias]] is always a link; `alias` in code marks only counts when
        // it is hyphenated, as a plain word such as `plan` may mean itself.
        $text = static fn (array $lines): string => trim((string) preg_replace_callback(
            ['/`?\[\[([^\]|]+)(?:\|([^\]]+))?\]\]`?/', '/`([a-z0-9]+(?:-[a-z0-9]+)+)`/'],
            static fn (array $match): string => $match[2] ?? $name($match[1]) ?? (str_contains($match[0], '[[') ? $match[1] : $match[0]),
            implode("\n", $lines),
        ));

        return ['description' => $text($description), 'manual' => $text($manual)];
    }

    private function page(string $id, string $fqcn, string $body): string
    {
        return implode("\n", [
            '---',
            'id: '.$id,
            'type: note',
            'title: About '.class_basename($fqcn),
            'status: active',
            'provenance: human',
            'about:',
            '  - '.$fqcn,
            '---',
            '',
            $body,
            '',
        ]);
    }

    /**
     * The exported index and graph, which are the map's own output.
     *
     * @return list<string>
     */
    private function generatedFiles(): array
    {
        $index = LegacyMap::vaultPath().'/map.md';
        $graph = LegacyMap::vaultPath().'/graph.html';

        return array_values(array_filter([
            File::isFile($index) && str_contains(File::get($index), 'Generated by Etruscan') ? $index : null,
            File::isFile($graph) && str_contains(File::get($graph), 'Etruscan') ? $graph : null,
        ]));
    }

    private function moveBaseline(): void
    {
        $old = LegacyMap::vaultPath().'/'.RuleBaseline::FILE_NAME;

        if (File::isFile($old) && ! File::exists(RuleBaseline::path())) {
            File::ensureDirectoryExists(dirname(RuleBaseline::path()));
            File::move($old, RuleBaseline::path());
        }
    }

    private function pruneEmptyFolders(string $folder): void
    {
        if (! is_dir($folder)) {
            return;
        }

        foreach (File::directories($folder) as $child) {
            $this->pruneEmptyFolders($child);
        }

        if (File::isEmptyDirectory($folder)) {
            File::deleteDirectory($folder);
        }
    }
}
