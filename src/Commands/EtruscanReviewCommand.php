<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Payloads\ReviewItem;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\KnowledgeReviewQueue;
use WellDigit\Etruscan\Services\KnowledgeStamper;
use WellDigit\Etruscan\Services\KnowledgeWriter;
use WellDigit\Etruscan\Services\WitnessHistory;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;
use WellDigit\Etruscan\Utilities\TextClipper;

/**
 * The review queue: every knowledge entry that waits for a person, why, what
 * changed in its code since it was last checked, and the command that
 * clears it. With --walk it steps through the queue and acts on each answer;
 * with --format it speaks markdown for a job summary, GitHub annotations for
 * a pull request, or JSON for anything else; with --fail-on it is a CI gate.
 */
#[Description('List the knowledge waiting for a person (unapproved, drifted, broken) and review it')]
#[Signature('etruscan:review
        {--walk : Step through the queue and approve, verify or reject each entry}
        {--diff : Print the code diff behind each drifted entry}
        {--changed= : Only entries whose file or code changed since this git ref (for a pull request: origin/main)}
        {--format=text : text, markdown, github or json}
        {--fail-on= : Fail when the queue holds these: unapproved, drifted, broken (comma-separated), or any}')]
final class EtruscanReviewCommand extends Command
{
    private const array FORMATS = ['text', 'markdown', 'github', 'json'];

    private const array GATES = [ReviewItem::UNAPPROVED, ReviewItem::DRIFTED, ReviewItem::BROKEN];

    /** Diff lines printed per class before the rest is cut. */
    private const int DIFF_LINES = 60;

    public function handle(
        CodebaseScanner $codebaseScanner,
        KnowledgeReviewQueue $knowledgeReviewQueue,
        WitnessHistory $witnessHistory,
        KnowledgeWriter $knowledgeWriter,
        KnowledgeStamper $knowledgeStamper,
    ): int {
        $format = $this->stringOption('format') ?? 'text';

        if (! in_array($format, self::FORMATS, true)) {
            $this->error(sprintf('Unknown format [%s]; use one of: %s.', $format, implode(', ', self::FORMATS)));

            return self::FAILURE;
        }

        $gates = $this->gates();

        if ($gates === null) {
            $this->error('--fail-on takes unapproved, drifted, broken (comma-separated) or any.');

            return self::FAILURE;
        }

        $changedPaths = null;
        $ref = $this->stringOption('changed');

        if ($ref !== null) {
            $changedPaths = $witnessHistory->changedSince($ref, EtruscanConfig::knowledgePath());

            if ($changedPaths === null) {
                $this->error(sprintf('Could not compare with [%s]: is this a git repository, and does the ref exist?', $ref));

                return self::FAILURE;
            }
        }

        $scannedClasses = $codebaseScanner(EtruscanConfig::scannedFolders());
        $items = $knowledgeReviewQueue($scannedClasses, $changedPaths);
        $changes = $this->changes($items, $witnessHistory);

        match ($format) {
            'json' => $this->line(json_encode($this->json($items, $changes), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)),
            'markdown' => $this->line($this->markdown($items, $changes, $ref)),
            'github' => $this->github($items, $changes),
            default => $this->text($items, $changes, $ref),
        };

        if ($format === 'text' && $this->option('walk') && $items !== []) {
            $this->walk($items, $changes, $scannedClasses, $knowledgeWriter, $knowledgeStamper);
        }

        $failing = array_filter($items, static fn (ReviewItem $item): bool => array_intersect($item->reasons, $gates) !== []);

        return $failing === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<ReviewItem>  $items
     * @return array<string, array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>> Entry id => drifted reference => change.
     */
    private function changes(array $items, WitnessHistory $witnessHistory): array
    {
        $changes = [];

        foreach ($items as $item) {
            foreach ($item->drifted as $reference => $source) {
                $witness = $item->entry->witness[$reference] ?? null;
                $changes[$item->entry->id][$reference] = $witness === null || $source === ''
                    ? null
                    : $witnessHistory->since($item->entry->path, $witness, $source);
            }
        }

        return $changes;
    }

    /**
     * @param  list<ReviewItem>  $items
     * @param  array<string, array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>>  $changes
     */
    private function text(array $items, array $changes, ?string $ref): void
    {
        if ($items === []) {
            $this->info($ref === null
                ? 'Nothing waits for review: every entry is approved and current.'
                : sprintf('Nothing waits for review among the entries this change touches since %s.', $ref));

            return;
        }

        $this->line($this->summary($items, $ref));

        foreach ($items as $item) {
            $this->line('');
            $this->line($this->heading($item));
            $this->line('  '.SourcePathRelativizer::relativize($item->entry->path));

            foreach ($this->details($item, $changes[$item->entry->id] ?? []) as $detail) {
                $this->line('  '.$detail);
            }

            if ($this->option('diff')) {
                foreach ($changes[$item->entry->id] ?? [] as $change) {
                    if ($change !== null && $change['diff'] !== '') {
                        $this->line($this->clippedDiff($change['diff']));
                    }
                }
            }

            $this->line('  → '.$item->suggestion());
        }
    }

    /**
     * @param  list<ReviewItem>  $items
     */
    private function summary(array $items, ?string $ref): string
    {
        $count = static fn (string $reason): int => count(array_filter($items, static fn (ReviewItem $item): bool => $item->has($reason)));

        return sprintf(
            'Knowledge waiting for a person%s: %d entr%s (%d unapproved, %d drifted, %d broken).',
            $ref === null ? '' : ' in this change since '.$ref,
            count($items),
            count($items) === 1 ? 'y' : 'ies',
            $count(ReviewItem::UNAPPROVED),
            $count(ReviewItem::DRIFTED),
            $count(ReviewItem::BROKEN),
        );
    }

    private function heading(ReviewItem $item): string
    {
        return sprintf(
            '[%s] %s%s — %s',
            $item->entry->id,
            $item->entry->type->value,
            $item->entry->title === '' ? '' : ' · '.$item->entry->title,
            implode(', ', $item->reasons),
        );
    }

    /**
     * @param  array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>  $changes
     * @return list<string>
     */
    private function details(ReviewItem $item, array $changes): array
    {
        $details = [];

        if ($item->has(ReviewItem::UNAPPROVED)) {
            $details[] = 'drafted by an agent; nobody has approved the words yet';
        }

        foreach ($item->drifted as $reference => $source) {
            $change = $changes[$reference] ?? null;
            $where = $source === '' ? '' : ' ('.SourcePathRelativizer::relativize($source).')';

            if ($change === null) {
                $details[] = sprintf('%s%s changed since it was last checked; git cannot say how', $reference, $where);

                continue;
            }

            $details[] = sprintf(
                '%s%s changed %s: +%d −%d line(s)%s',
                $reference,
                $where,
                $change['since'] === null ? 'since the last commit (the check is not committed yet)' : 'since the check on '.$change['since'],
                $change['added'],
                $change['removed'],
                $change['added'] + $change['removed'] === 0 ? ' (the change is already committed under it, or is a rename)' : '',
            );

            foreach ($change['commits'] as $commit) {
                $details[] = '    '.$commit;
            }
        }

        foreach ($item->gone as $reference) {
            $details[] = sprintf('%s is gone: renamed, moved or deleted since the last check', $reference);
        }

        foreach ($item->broken as $reference) {
            $details[] = sprintf('%s names no scanned class and no config key', $reference);
        }

        foreach ($item->unstamped as $reference) {
            $details[] = sprintf('%s has no witness yet', $reference);
        }

        return $details;
    }

    private function clippedDiff(string $diff): string
    {
        $lines = explode("\n", rtrim($diff));

        if (count($lines) <= self::DIFF_LINES) {
            return implode("\n", $lines);
        }

        return implode("\n", array_slice($lines, 0, self::DIFF_LINES))."\n".sprintf('… %d more diff line(s)', count($lines) - self::DIFF_LINES);
    }

    /**
     * @param  list<ReviewItem>  $items
     * @param  array<string, array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>>  $changes
     */
    private function markdown(array $items, array $changes, ?string $ref): string
    {
        $lines = ['## Knowledge review', ''];

        if ($items === []) {
            $lines[] = 'Nothing waits for review: every entry this covers is approved and current.';

            return implode("\n", $lines);
        }

        $lines[] = $this->summary($items, $ref);
        $lines[] = '';
        $lines[] = '| Entry | Type | Why | What to do |';
        $lines[] = '| ----- | ---- | --- | ---------- |';

        foreach ($items as $item) {
            $why = $item->reasons;

            foreach ($item->drifted as $reference => $source) {
                $change = $changes[$item->entry->id][$reference] ?? null;
                $why[] = sprintf(
                    '`%s` %s',
                    $reference,
                    $change === null ? 'moved' : sprintf('+%d −%d%s', $change['added'], $change['removed'], $change['since'] === null ? '' : ' since '.$change['since']),
                );
            }

            foreach ($item->gone as $reference) {
                $why[] = sprintf('`%s` is gone', $reference);
            }

            $lines[] = sprintf(
                '| `%s` %s | %s | %s | `%s` |',
                $item->entry->id,
                str_replace('|', '\\|', $item->entry->title),
                $item->entry->type->value,
                str_replace('|', '\\|', implode(', ', $why)),
                str_replace('php artisan ', '', $item->suggestion()),
            );
        }

        $lines[] = '';
        $lines[] = 'Read each entry beside its code, then approve, verify or reject it: `php artisan etruscan:review --walk`.';

        return implode("\n", $lines);
    }

    /**
     * @param  list<ReviewItem>  $items
     * @param  array<string, array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>>  $changes
     */
    private function github(array $items, array $changes): void
    {
        foreach ($items as $item) {
            $message = implode('; ', $this->details($item, $changes[$item->entry->id] ?? [])).'. Next: '.$item->suggestion();

            $this->line(sprintf(
                '::%s file=%s,title=%s::%s',
                $item->has(ReviewItem::BROKEN) ? 'error' : 'warning',
                $this->escapeProperty(SourcePathRelativizer::relativize($item->entry->path)),
                $this->escapeProperty(sprintf('Knowledge [%s] %s', $item->entry->id, implode(', ', $item->reasons))),
                str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $message),
            ));
        }
    }

    private function escapeProperty(string $value): string
    {
        return str_replace(['%', "\r", "\n", ':', ','], ['%25', '%0D', '%0A', '%3A', '%2C'], $value);
    }

    /**
     * @param  list<ReviewItem>  $items
     * @param  array<string, array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>>  $changes
     * @return list<array<string, mixed>>
     */
    private function json(array $items, array $changes): array
    {
        return array_map(fn (ReviewItem $item): array => [
            'id' => $item->entry->id,
            'type' => $item->entry->type->value,
            'title' => $item->entry->title,
            'path' => SourcePathRelativizer::relativize($item->entry->path),
            'provenance' => $item->entry->provenance->value,
            'status' => $item->status,
            'reasons' => $item->reasons,
            'drifted' => array_map(
                static fn (?array $change): ?array => $change === null ? null : [
                    'since' => $change['since'],
                    'commits' => $change['commits'],
                    'added' => $change['added'],
                    'removed' => $change['removed'],
                ],
                $changes[$item->entry->id] ?? [],
            ),
            'gone' => $item->gone,
            'broken' => $item->broken,
            'unstamped' => $item->unstamped,
            'next' => $item->suggestion(),
        ], $items);
    }

    /**
     * @param  list<ReviewItem>  $items
     * @param  array<string, array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>>  $changes
     * @param  list<ScannedClass>  $scannedClasses
     */
    private function walk(array $items, array $changes, array $scannedClasses, KnowledgeWriter $knowledgeWriter, KnowledgeStamper $knowledgeStamper): void
    {
        $done = ['approved' => 0, 'verified' => 0, 'rejected' => 0, 'skipped' => 0];

        foreach ($items as $position => $item) {
            $entry = $item->entry;

            $this->line('');
            $this->line(sprintf('(%d/%d) %s', $position + 1, count($items), $this->heading($item)));
            $this->line(TextClipper::clip((string) preg_replace('/[ \t]+/', ' ', $entry->body), 600));

            foreach ($this->details($item, $changes[$entry->id] ?? []) as $detail) {
                $this->line('  '.$detail);
            }

            $choices = $this->choices($item, $changes[$entry->id] ?? []);
            $answer = $this->pick($choices);

            if ($answer === 'show the diff') {
                foreach ($changes[$entry->id] ?? [] as $change) {
                    if ($change !== null) {
                        $this->line($change['diff']);
                    }
                }

                $answer = $this->pick(array_values(array_diff($choices, ['show the diff'])));
            }

            if ($answer === 'quit') {
                break;
            }

            if (str_starts_with($answer, 'approve')) {
                $knowledgeWriter->writeProvenance($entry->path, Provenance::HumanApproved->value);
                $done['approved']++;
            }

            if (str_contains($answer, 'verify')) {
                $knowledgeStamper->verify($entry, $scannedClasses);
                $done['verified']++;
            }

            if ($answer === 'reject (delete the file)') {
                File::delete($entry->path);
                $done['rejected']++;
            }

            if ($answer === 'skip') {
                $done['skipped']++;
            }
        }

        $this->line('');
        $this->info(sprintf(
            'Approved %d, verified %d, rejected %d, skipped %d. The changes are in %s/ for your commit.',
            $done['approved'],
            $done['verified'],
            $done['rejected'],
            $done['skipped'],
            SourcePathRelativizer::relativize(EtruscanConfig::knowledgePath()),
        ));
    }

    /**
     * @param  array<string, array{since: string|null, base: string, commits: list<string>, added: int, removed: int, diff: string}|null>  $changes
     * @return list<string>
     */
    private function choices(ReviewItem $item, array $changes): array
    {
        $unapproved = $item->has(ReviewItem::UNAPPROVED);
        $drifted = $item->has(ReviewItem::DRIFTED);
        $diff = array_filter($changes, static fn (?array $change): bool => $change !== null && $change['diff'] !== '') !== [];

        return array_values(array_filter([
            $unapproved && $drifted ? 'approve and verify' : null,
            $unapproved && ! $drifted ? 'approve' : null,
            ! $unapproved && $drifted ? 'verify' : null,
            $unapproved ? 'reject (delete the file)' : null,
            $diff ? 'show the diff' : null,
            'skip',
            'quit',
        ]));
    }

    /**
     * @param  list<string>  $choices
     */
    private function pick(array $choices): string
    {
        $answer = $this->choice('What now?', $choices, 'skip');

        return is_string($answer) ? $answer : 'skip';
    }

    /**
     * @return list<string>|null
     */
    private function gates(): ?array
    {
        $option = $this->stringOption('fail-on');

        if ($option === null) {
            return [];
        }

        $gates = array_values(array_filter(array_map(trim(...), explode(',', strtolower($option)))));

        if ($gates === ['any']) {
            return self::GATES;
        }

        return array_diff($gates, self::GATES) === [] && $gates !== [] ? $gates : null;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
