<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Enums\UsageEventType;
use WellDigit\Etruscan\Enums\UsageOutcome;
use WellDigit\Etruscan\Mcp\Tools\LookupNode;
use WellDigit\Etruscan\Mcp\Tools\MapOverview;
use WellDigit\Etruscan\Mcp\Tools\RecordFinding;
use WellDigit\Etruscan\Mcp\Tools\SearchMap;
use WellDigit\Etruscan\Mcp\Tools\TraceNode;
use WellDigit\Etruscan\Payloads\ContextFootprint;
use WellDigit\Etruscan\Payloads\UsageEvent;
use WellDigit\Etruscan\Payloads\UsageReport;
use WellDigit\Etruscan\Services\ContextFootprintCalculator;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\UsageLogReader;
use WellDigit\Etruscan\Services\UsagePageRenderer;
use WellDigit\Etruscan\Services\UsageReportBuilder;
use WellDigit\Etruscan\Services\VaultReader;
use WellDigit\Etruscan\Utilities\AbsolutePathResolver;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\ReportsDirectoryPreparer;
use WellDigit\Etruscan\Utilities\ReportsPathResolver;
use WellDigit\Etruscan\Utilities\TokenEstimator;
use WellDigit\Etruscan\Utilities\UsageLogPathResolver;

#[Description('Report how AI agents actually use the map: consultations, hot nodes and misses')]
#[Signature('etruscan:usage
        {--days= : Only include events recorded in the last N days}
        {--json : Emit the report as JSON}
        {--html : Render the report as a self-contained dashboard page}
        {--output= : Where to write the dashboard (default: .reports/usage.html inside the vault)}')]
#[\EtruscanNode('etruscan-usage')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('usage')]
#[\EtruscanContext('cli')]
final class EtruscanUsageCommand extends Command
{
    public function handle(
        UsageLogReader $usageLogReader,
        UsageReportBuilder $usageReportBuilder,
        UsagePageRenderer $usagePageRenderer,
        VaultReader $vaultReader,
        ContextFootprintCalculator $contextFootprintCalculator,
        KnowledgeBase $knowledgeBase,
    ): int {
        $daysOption = $this->option('days');
        $windowDays = null;

        if ($daysOption !== null) {
            if (! is_numeric($daysOption) || (int) $daysOption < 1) {
                $this->error('The --days option requires a positive number of days.');

                return self::FAILURE;
            }

            $windowDays = (int) $daysOption;
        }

        $vaultPath = EtruscanConfig::vaultPath();
        $log = $usageLogReader(UsageLogPathResolver::resolve($vaultPath));

        $report = $usageReportBuilder(
            events: $log['events'],
            malformedLines: $log['malformed'],
            newerSchemaLines: $log['newerSchema'],
            sinceTimestamp: $windowDays === null ? null : now()->subDays($windowDays)->getTimestamp(),
            windowDays: $windowDays,
        );

        $footprint = $contextFootprintCalculator($vaultReader($vaultPath, EtruscanConfig::markerKey()));
        $unconsulted = $this->unconsultedKnowledge(
            array_keys($knowledgeBase()),
            $log['events'],
            $windowDays === null ? null : now()->subDays($windowDays)->getTimestamp(),
        );

        if ($this->option('json')) {
            $this->line((string) json_encode([...$this->toArray($report, $footprint), 'unconsulted_knowledge' => $unconsulted], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($this->option('html')) {
            $outputOption = $this->option('output');
            $customOutput = is_string($outputOption) && $outputOption !== '';
            $outputPath = AbsolutePathResolver::resolve(
                $customOutput ? $outputOption : ReportsPathResolver::resolve($vaultPath, 'usage.html'),
            );

            if ($customOutput) {
                File::ensureDirectoryExists(dirname($outputPath));
            } else {
                ReportsDirectoryPreparer::prepare(dirname($outputPath));
            }

            File::put($outputPath, $usagePageRenderer($report));

            $this->info(sprintf('Rendered the usage dashboard (%d event(s)) into %s', $report->events, $outputPath));

            return self::SUCCESS;
        }

        return $this->render($report, $footprint, $unconsulted);
    }

    /**
     * Knowledge ids no agent looked up in the window: candidates for pruning
     * or for a better title. Empty when nothing was consulted at all, since
     * an unused map says nothing about any one entry.
     *
     * @param  list<string>  $ids
     * @param  list<UsageEvent>  $events
     * @return list<string>
     */
    private function unconsultedKnowledge(array $ids, array $events, ?int $sinceTimestamp): array
    {
        $consulted = [];

        foreach ($events as $usageEvent) {
            if ($sinceTimestamp !== null && strtotime($usageEvent->recordedAt) < $sinceTimestamp) {
                continue;
            }

            if ($usageEvent->type === UsageEventType::Lookup && $usageEvent->outcome === UsageOutcome::Hit) {
                $consulted[strtolower($usageEvent->subject)] = true;
            }
        }

        if ($consulted === []) {
            return [];
        }

        return array_values(array_filter($ids, static fn (string $id): bool => ! isset($consulted[strtolower($id)])));
    }

    /**
     * @param  list<string>  $unconsulted
     */
    private function render(UsageReport $usageReport, ContextFootprint $contextFootprint, array $unconsulted = []): int
    {
        if ($usageReport->events === 0) {
            $this->info('No usage recorded yet — agents have not consulted the map through the MCP tools'.($usageReport->windowDays !== null ? sprintf(' in the last %d day(s)', $usageReport->windowDays) : '').'.');
            $this->renderFootprint($contextFootprint);

            return self::SUCCESS;
        }

        $window = $usageReport->windowDays !== null ? sprintf(' (last %d day(s))', $usageReport->windowDays) : '';

        $this->info(sprintf('Map usage%s: %d consultation(s), %d hit(s), %d miss(es)', $window, $usageReport->events, $usageReport->hits, $usageReport->misses));

        foreach ($usageReport->byType as $type => $count) {
            $this->line(sprintf('  %-9s %d', $type, $count));
        }

        if ($usageReport->charsServed > 0) {
            $this->line(sprintf(
                '  Context served: %s chars (~%s tokens, estimated at %d chars/token)',
                number_format($usageReport->charsServed),
                number_format(TokenEstimator::estimate($usageReport->charsServed)),
                EtruscanConfig::charsPerToken(),
            ));
        }

        $this->renderFootprint($contextFootprint);

        if ($usageReport->topNodes !== []) {
            $this->newLine();
            $this->info(sprintf('Most consulted nodes (%d distinct):', $usageReport->distinctNodesConsulted));

            foreach ($usageReport->topNodes as $alias => $count) {
                $this->line(sprintf('  %-40s %d', $alias, $count));
            }
        }

        if ($usageReport->missedSubjects !== []) {
            $this->newLine();
            $this->warn('Misses — the map could not answer these (annotation candidates):');

            foreach ($usageReport->missedSubjects as $subject => $count) {
                $this->line(sprintf('  %-40s %d', $subject, $count));
            }

            $this->line('  Feed these to the etruscan-annotate skill, then regenerate.');
        }

        if ($unconsulted !== []) {
            $this->newLine();
            $this->warn(sprintf('Knowledge no agent looked up (%d), candidates to prune, merge or retitle:', count($unconsulted)));

            foreach (array_slice($unconsulted, 0, 10) as $id) {
                $this->line('  '.$id);
            }
        }

        if ($usageReport->malformedLines > 0 || $usageReport->newerSchemaLines > 0) {
            $this->newLine();
            $this->warn(sprintf('Skipped log lines: %d malformed, %d from a newer schema.', $usageReport->malformedLines, $usageReport->newerSchemaLines));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * What the map costs against how much code it indexes. The log can only
     * ever measure the first half; the size of the code the map covers is the
     * comparison the package's whole claim rests on, and it was never made.
     */
    private function renderFootprint(ContextFootprint $contextFootprint): void
    {
        if ($contextFootprint->notes === 0) {
            return;
        }

        $this->line(sprintf(
            '  Map footprint: %d note(s), %s chars, indexing %s chars of source (%s:1)',
            $contextFootprint->notes,
            number_format($contextFootprint->noteChars),
            number_format($contextFootprint->sourceChars),
            number_format($contextFootprint->ratio(), 1),
        ));

        if ($contextFootprint->sourcesMissing > 0) {
            $this->line(sprintf(
                '  %d note(s) point at a source file that could not be read — regenerate to refresh the map',
                $contextFootprint->sourcesMissing,
            ));
        }

        $surfaceChars = $this->toolSurfaceChars();

        $this->line(sprintf(
            '  Always-on tool surface: %s chars (~%s tokens) in context on every request',
            number_format($surfaceChars),
            number_format(TokenEstimator::estimate($surfaceChars)),
        ));
    }

    /**
     * The descriptions and parameter text the map tools advertise. Unlike a
     * served response this is paid on every request, so it belongs next to the
     * served figure rather than going uncounted.
     */
    private function toolSurfaceChars(): int
    {
        $chars = 0;

        foreach ([MapOverview::class, SearchMap::class, LookupNode::class, TraceNode::class, RecordFinding::class] as $tool) {
            $chars += mb_strlen((string) json_encode(app($tool)->toArray()));
        }

        return $chars;
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(UsageReport $usageReport, ContextFootprint $contextFootprint): array
    {
        return [
            'window_days' => $usageReport->windowDays,
            'events' => $usageReport->events,
            'by_type' => $usageReport->byType,
            'by_day' => $usageReport->byDay,
            'hits' => $usageReport->hits,
            'misses' => $usageReport->misses,
            'top_nodes' => $usageReport->topNodes,
            'missed_subjects' => $usageReport->missedSubjects,
            'empty_searches' => $usageReport->emptySearches,
            'chars_served' => $usageReport->charsServed,
            'estimated_tokens_served' => TokenEstimator::estimate($usageReport->charsServed),
            'distinct_nodes_consulted' => $usageReport->distinctNodesConsulted,
            'footprint' => [
                'notes' => $contextFootprint->notes,
                'note_chars' => $contextFootprint->noteChars,
                'source_chars' => $contextFootprint->sourceChars,
                'sources_missing' => $contextFootprint->sourcesMissing,
                'source_to_note_ratio' => $contextFootprint->ratio(),
                'tool_surface_chars' => $this->toolSurfaceChars(),
            ],
            'skipped' => [
                'malformed' => $usageReport->malformedLines,
                'newer_schema' => $usageReport->newerSchemaLines,
            ],
        ];
    }
}
