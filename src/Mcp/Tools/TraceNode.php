<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use WellDigit\Etruscan\Enums\TraceDirection;
use WellDigit\Etruscan\Enums\UsageEventType;
use WellDigit\Etruscan\Enums\UsageOutcome;
use WellDigit\Etruscan\Mcp\Services\ConsultationRecorder;
use WellDigit\Etruscan\Mcp\Services\MapReader;
use WellDigit\Etruscan\Mcp\Services\NodeTrace;
use WellDigit\Etruscan\Mcp\Services\SourceReferenceTrace;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\TextClipper;

/**
 * @phpstan-import-type InventoryItem from InventoryIndex
 */
#[IsReadOnly]
#[\EtruscanNode('trace-node')]
#[\EtruscanLayer('tool')]
#[\EtruscanContext('mcp')]
final class TraceNode extends Tool
{
    /** Classes listed per direction for a class with no note; a hub has hundreds. */
    private const int ITEM_EDGE_LIMIT = 50;

    /** Classes named when a short name fits several. */
    private const int CANDIDATE_LIMIT = 10;

    /** Number of annotated neighbours per direction whose descriptions are included. */
    private const int DEFAULT_DESCRIPTIONS = 8;

    private const int MAX_DESCRIPTIONS = 50;

    /**
     * Characters of each inlined neighbour description. A trace is a list of
     * where to look next, not a stack of full notes: on a richly described
     * map, sixteen whole descriptions made one hop cost thousands of tokens.
     * lookup-node serves any of them whole.
     */
    public const int NEIGHBOUR_DESCRIPTION_LIMIT = 200;

    protected string $description = 'Lists what is one hop in or out of any class, landmark or not, plus paged source evidence (file:line, including unannotated callers). Static references only: dynamic wiring is not resolved, so no match does not prove no impact.';

    public function __construct(
        private readonly MapReader $mapReader,
        private readonly NodeTrace $nodeTrace,
        private readonly SourceReferenceTrace $sourceReferenceTrace,
        private readonly ConsultationRecorder $consultationRecorder,
        private readonly InventoryIndex $inventoryIndex,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'alias' => $schema->string()->description('Node alias, FQCN or unique short class name to trace from.')->required(),
            'direction' => $schema->string()->description('out (uses), in (used by) or both.')->enum(TraceDirection::class)->default(TraceDirection::Both->value),
            'evidence_offset' => $schema->integer()->description('Evidence page offset.')->min(0)->default(0),
            'evidence_limit' => $schema->integer()->description('Evidence per page; 0 omits it.')->min(0)->max(50)->default(20),
            'descriptions' => $schema->integer()->description('Neighbour descriptions to inline per direction; lower it for a hub.')->min(0)->max(self::MAX_DESCRIPTIONS)->default(self::DEFAULT_DESCRIPTIONS),
        ];
    }

    public function handle(Request $request): Response
    {
        $alias = trim((string) $request->string('alias'));

        if ($alias === '') {
            return Response::error('Provide the node alias or class name to trace.');
        }

        $traceDirection = TraceDirection::tryFrom((string) $request->string('direction', TraceDirection::Both->value));

        // laravel/mcp never validates arguments against the advertised schema,
        // so the enum above is a hint to the client and this is the enforcement.
        if ($traceDirection === null) {
            return Response::error('Direction must be one of: '.implode(', ', array_column(TraceDirection::cases(), 'value')).'.');
        }

        $descriptionBudget = min(
            max((int) $request->integer('descriptions', self::DEFAULT_DESCRIPTIONS), 0),
            self::MAX_DESCRIPTIONS,
        );

        $notesByAlias = ($this->mapReader)();

        if ($notesByAlias === [] && $this->inventoryIndex->read(EtruscanConfig::vaultPath()) === null) {
            return Response::error(MapReader::EMPTY_MAP_MESSAGE);
        }

        $named = isset($notesByAlias[$alias]) ? [] : $this->inventoryIndex->named(EtruscanConfig::vaultPath(), $alias);
        $item = count($named) === 1 ? $named[0] : null;

        // A landmark asked for by class name is traced, and counted, under its
        // alias, the same as lookup-node does.
        if ($item !== null && $item['alias'] !== null && isset($notesByAlias[$item['alias']])) {
            $alias = $item['alias'];
            $item = null;
        }

        $trace = $item === null
            ? ($this->nodeTrace)($notesByAlias, $alias, $traceDirection)
            : $this->itemTrace($item, $traceDirection);

        if ($trace === null) {
            $text = count($named) > 1
                ? $this->ambiguous($alias, $named)
                : 'No node or class ['.$alias.'] on the map — use search-map to find the right alias.';

            $text .= "\n\n".$this->mapReader->freshnessNotice();

            ($this->consultationRecorder)(
                vaultPath: EtruscanConfig::vaultPath(),
                type: UsageEventType::Trace,
                outcome: UsageOutcome::Miss,
                subject: $alias,
                results: 0,
                servedText: $text,
            );

            return Response::text($text);
        }

        $text = $item === null
            ? $this->render(alias: $alias, trace: $trace, descriptionBudget: $descriptionBudget)
            : $this->renderItem($item, $trace);
        $fqcn = $item['fqcn'] ?? $notesByAlias[$alias]->frontmatter['fqcn'] ?? null;
        $limit = min(50, max(0, (int) $request->integer('evidence_limit', 20)));

        if ($limit > 0 && is_string($fqcn)) {
            $text .= "\n\n".($this->sourceReferenceTrace)(
                $fqcn,
                $traceDirection,
                max(0, (int) $request->integer('evidence_offset', 0)),
                $limit,
                $this->mapReader->freshnessStatus(),
            );
        }

        $text .= "\n\n".$this->mapReader->freshnessNotice();

        ($this->consultationRecorder)(
            vaultPath: EtruscanConfig::vaultPath(),
            type: UsageEventType::Trace,
            outcome: UsageOutcome::Hit,
            subject: $alias,
            results: count($trace['references']) + count($trace['referencedBy']),
            servedText: $text,
        );

        return Response::text($text);
    }

    /**
     * One hop from a class with no note, read from the inventory: every
     * scanned class it touches, each with its alias when it is a landmark.
     *
     * @param  InventoryItem  $item
     * @return array{references: array<string, string>, referencedBy: array<string, string>} FQCN => alias or kind
     */
    private function itemTrace(array $item, TraceDirection $traceDirection): array
    {
        $vaultPath = EtruscanConfig::vaultPath();
        $labels = [];

        foreach ($this->inventoryIndex->read($vaultPath)['items'] ?? [] as $candidate) {
            $labels[$candidate['id']] = [$candidate['fqcn'], $candidate['alias'] ?? $candidate['kind'].', no note'];
        }

        $label = static function (array $ids) use ($labels): array {
            $labelled = [];

            foreach ($ids as $id) {
                [$fqcn, $about] = $labels[$id] ?? [$id, 'not in the inventory'];
                $labelled[$fqcn] = $about;
            }

            return $labelled;
        };

        return [
            'references' => $traceDirection === TraceDirection::In ? [] : $label($item['references']),
            'referencedBy' => $traceDirection === TraceDirection::Out ? [] : $label($this->inventoryIndex->referencedBy($vaultPath, $item['id'])),
        ];
    }

    /**
     * @param  InventoryItem  $item
     * @param  array{references: array<string, string>, referencedBy: array<string, string>}  $trace
     */
    private function renderItem(array $item, array $trace): string
    {
        $lines = ['# '.$item['fqcn'], sprintf('kind: %s, no note', $item['kind']), 'source: '.$item['source']];

        foreach (['References' => $trace['references'], 'Referenced by' => $trace['referencedBy']] as $title => $neighbours) {
            $lines[] = '';
            $lines[] = $title.' (scanned classes):';

            foreach (array_slice($neighbours, 0, self::ITEM_EDGE_LIMIT) as $fqcn => $label) {
                $lines[] = sprintf('- %s [%s]', $fqcn, $label);
            }

            if ($neighbours === []) {
                $lines[] = '- (none)';
            }

            if (count($neighbours) > self::ITEM_EDGE_LIMIT) {
                $lines[] = TruncationNotice::line(
                    what: 'classes',
                    shown: self::ITEM_EDGE_LIMIT,
                    total: count($neighbours),
                    retrieval: 'page through the source evidence with evidence_offset for the rest',
                );
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<InventoryItem>  $named
     */
    private function ambiguous(string $name, array $named): string
    {
        $lines = [sprintf('%d classes are named [%s] — trace one by its full class name:', count($named), $name)];

        foreach (array_slice($named, 0, self::CANDIDATE_LIMIT) as $candidate) {
            $lines[] = sprintf('- %s (%s)', $candidate['fqcn'], $candidate['source']);
        }

        if (count($named) > self::CANDIDATE_LIMIT) {
            $lines[] = TruncationNotice::line(
                what: 'classes',
                shown: self::CANDIDATE_LIMIT,
                total: count($named),
                retrieval: 'call search-map with the name and a word from its namespace',
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array{references: array<string, string>, referencedBy: array<string, string>}  $trace
     */
    private function render(string $alias, array $trace, int $descriptionBudget): string
    {
        $lines = ['# '.$alias];

        $lines[] = '';
        $lines[] = 'References (annotated nodes):';
        $lines = array_merge($lines, $this->section($trace['references'], $descriptionBudget));

        $lines[] = '';
        $lines[] = 'Referenced by (annotated nodes):';
        $lines = array_merge($lines, $this->section($trace['referencedBy'], $descriptionBudget));

        $lines[] = '';
        $lines[] = NoteTrustReminder::LINE;

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, string>  $neighbours
     * @return list<string>
     */
    private function section(array $neighbours, int $descriptionBudget): array
    {
        if ($neighbours === []) {
            return ['- (none)'];
        }

        // Budget is spent only on neighbours that have something to say, so a
        // run of undescribed nodes never eats the allowance.
        $describable = count(array_filter($neighbours, static fn (string $description): bool => $description !== ''));

        $lines = [];
        $spent = 0;

        foreach ($neighbours as $alias => $description) {
            $inline = $description !== '' && $spent < $descriptionBudget;

            if ($inline) {
                $spent++;
            }

            $lines[] = '- '.$alias.($inline ? ' — '.TextClipper::clip($description, self::NEIGHBOUR_DESCRIPTION_LIMIT) : '');
        }

        if ($describable > $spent) {
            $lines[] = TruncationNotice::line(
                what: 'neighbour descriptions',
                shown: $spent,
                total: $describable,
                retrieval: 'every alias above is listed in full; call lookup-node on any alias for its description, or raise the descriptions parameter',
            );
        }

        return $lines;
    }
}
