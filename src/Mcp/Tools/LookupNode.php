<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use WellDigit\Etruscan\Enums\IdentityFrontmatterKey;
use WellDigit\Etruscan\Enums\UsageEventType;
use WellDigit\Etruscan\Enums\UsageOutcome;
use WellDigit\Etruscan\Mcp\Services\ConsultationRecorder;
use WellDigit\Etruscan\Mcp\Services\EvidenceLens;
use WellDigit\Etruscan\Mcp\Services\KnowledgeLens;
use WellDigit\Etruscan\Mcp\Services\MapReader;
use WellDigit\Etruscan\Mcp\Services\NodeLookup;
use WellDigit\Etruscan\Payloads\ParsedNote;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\TextClipper;

/**
 * @phpstan-import-type InventoryItem from InventoryIndex
 */
#[IsReadOnly]
#[\EtruscanNode('lookup-node')]
#[\EtruscanLayer('tool')]
#[\EtruscanContext('mcp')]
final class LookupNode extends Tool
{
    /**
     * The only thing on a note without a natural ceiling: arbitrary human
     * markdown. The description is a written-once spec and the dependency
     * lists are the blast radius, so both come back whole; this clip is
     * prophylactic, for the day someone pastes a design doc into a note.
     */
    private const int MANUAL_LIMIT = 1200;

    /** Edges listed inline for an inventory item; the rest are paginated by trace-node. */
    private const int ITEM_EDGE_LIMIT = 20;

    protected string $description = 'Returns one node of the codebase map in full (or, for a class with no note, its inventory card: kind, axes and references; or, for a knowledge id, that spec, decision, finding, note, rule or term with its freshness and trust line): every identity and taxonomy field from its frontmatter, the human-written description, the outbound and inbound dependency aliases, any human notes kept below the generated blocks, and the source file path. Use it once you have an alias — from search-map, map-overview, trace-node, or a wikilink in another note — then open the file at the source path for implementation detail. The description and the dependency lists are never truncated; only a very long human-notes section is clipped, and the reply says so and names the file holding the rest. An unknown alias is not an error: the reply lists the closest aliases on the map, so a near miss is worth retrying before falling back to a file search.';

    public function __construct(
        private readonly MapReader $mapReader,
        private readonly NodeLookup $nodeLookup,
        private readonly ConsultationRecorder $consultationRecorder,
        private readonly InventoryIndex $inventoryIndex,
        private readonly KnowledgeLens $knowledgeLens,
        private readonly EvidenceLens $evidenceLens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'alias' => $schema->string()->description('What to look up: a node alias exactly as the map spells it — kebab-case, e.g. "monitor-create" — a knowledge id, or, for any class in the inventory, its FQCN or unique short class name (a landmark found this way returns its note). Matching is exact; use search-map first if you are guessing.')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $alias = trim((string) $request->string('alias'));

        if ($alias === '') {
            return Response::error('Provide the node alias to look up.');
        }

        $notesByAlias = ($this->mapReader)();
        $this->knowledgeLens->reload();

        if ($notesByAlias === [] && $this->inventoryIndex->read(EtruscanConfig::vaultPath()) === null && ! $this->knowledgeLens->hasEntries()) {
            return Response::error(MapReader::EMPTY_MAP_MESSAGE);
        }

        $lookup = ($this->nodeLookup)($notesByAlias, $alias);

        $entry = $lookup['note'] === null ? $this->knowledgeLens->entry($alias) : null;
        $item = $lookup['note'] === null && $entry === null ? $this->inventoryIndex->find(EtruscanConfig::vaultPath(), $alias) : null;

        // A class asked for by FQCN or short name that is also a landmark is
        // answered with its note, which holds the human description, and
        // counted under its alias so usage sees one node, not two.
        if ($item !== null && $item['alias'] !== null && isset($notesByAlias[$item['alias']])) {
            $alias = $item['alias'];
            $lookup = ['note' => $notesByAlias[$alias], 'suggestions' => []];
            $item = null;
        }

        $card = match (true) {
            $entry !== null => $this->knowledgeLens->render($entry),
            $item !== null => $this->renderItem($item),
            default => null,
        };

        if ($card !== null) {
            $text = $card."\n\n".$this->mapReader->freshnessNotice();

            ($this->consultationRecorder)(
                vaultPath: EtruscanConfig::vaultPath(),
                type: UsageEventType::Lookup,
                outcome: UsageOutcome::Hit,
                subject: $alias,
                results: 1,
                servedText: $text,
            );

            return Response::text($text);
        }

        if ($lookup['note'] === null) {
            $suggestions = $lookup['suggestions'] === []
                ? ''
                : ' Closest aliases: '.implode(', ', $lookup['suggestions']).'.';

            $text = 'No node ['.$alias.'] on the map.'.$suggestions.' If this class should be on the map, name it a landmark in etruscan.php (or annotate it with #[\\EtruscanNode(\'alias\')]) and regenerate.';

            $text .= "\n\n".$this->mapReader->freshnessNotice();

            ($this->consultationRecorder)(
                vaultPath: EtruscanConfig::vaultPath(),
                type: UsageEventType::Lookup,
                outcome: UsageOutcome::Miss,
                subject: $alias,
                results: 0,
                servedText: $text,
            );

            return Response::text($text);
        }

        $text = $this->render($lookup['note']);

        $text .= "\n\n".$this->mapReader->freshnessNotice();

        ($this->consultationRecorder)(
            vaultPath: EtruscanConfig::vaultPath(),
            type: UsageEventType::Lookup,
            outcome: UsageOutcome::Hit,
            subject: $alias,
            results: 1,
            servedText: $text,
        );

        return Response::text($text);
    }

    /**
     * An inventory item without a note: the derived facts only. It is
     * explicit that no human has described the class, so an agent reads
     * the source rather than inferring intent from a missing description.
     *
     * @param  InventoryItem  $item
     */
    private function renderItem(array $item): string
    {
        $lines = ['# '.$item['id'], 'kind: '.$item['kind']];

        if ($item['alias'] !== null) {
            $lines[] = 'alias: '.$item['alias'];
        }

        foreach ($item['axes'] as $key => $values) {
            $lines[] = $key.': '.implode(', ', $values);
        }

        $callers = $this->inventoryIndex->referencedBy(EtruscanConfig::vaultPath(), $item['id']);

        foreach (['References' => $item['references'], 'Referenced by' => $callers] as $label => $ids) {
            if ($ids === []) {
                continue;
            }

            $shown = array_slice($ids, 0, self::ITEM_EDGE_LIMIT);
            $lines[] = '';
            $lines[] = $label.': '.implode(', ', $shown);

            if (count($shown) < count($ids)) {
                $lines[] = TruncationNotice::line(
                    what: strtolower($label).' items',
                    shown: count($shown),
                    total: count($ids),
                    retrieval: 'call trace-node with this class for paginated source evidence',
                );
            }
        }

        $lines = [...$lines, ...$this->contextSection([$item['id']])];

        $lines[] = '';
        $lines[] = 'Inventory item with no note: no human has described this class. Read the source for what it does; name it a landmark in etruscan.php if it deserves a note.';
        $lines[] = '';
        $lines[] = 'Open the implementation at: '.$item['source'];

        return implode("\n", $lines);
    }

    private function render(ParsedNote $parsedNote): string
    {
        $lines = ['# '.$parsedNote->alias];

        foreach ($parsedNote->frontmatter as $key => $value) {
            if ($key === EtruscanConfig::markerKey()) {
                continue;
            }

            $lines[] = $key.': '.(is_array($value) ? implode(', ', $value) : $value);
        }

        if ($parsedNote->description !== '') {
            $lines[] = '';
            $lines[] = $parsedNote->description;
        }

        if ($parsedNote->links !== []) {
            $lines[] = '';
            $lines[] = 'References: '.implode(', ', $parsedNote->links);
        }

        if ($parsedNote->referencedBy !== []) {
            $lines[] = 'Referenced by: '.implode(', ', $parsedNote->referencedBy);
        }

        if ($parsedNote->manual !== '') {
            $manual = TextClipper::clipAtLineBoundary($parsedNote->manual, self::MANUAL_LIMIT);

            $lines[] = '';
            $lines[] = 'Human notes (protected knowledge):';
            $lines[] = $manual;

            if ($manual !== $parsedNote->manual) {
                $lines[] = TruncationNotice::line(
                    what: 'characters of human notes',
                    shown: mb_strlen($manual),
                    total: mb_strlen($parsedNote->manual),
                    retrieval: $parsedNote->path !== null
                        ? 'read the whole section in '.$parsedNote->path
                        : 'read the whole section in this node\'s vault note',
                );
            }
        }

        $lines = [...$lines, ...$this->contextSection($parsedNote->alias === null ? [] : [$parsedNote->alias])];

        $source = $parsedNote->frontmatter[IdentityFrontmatterKey::Source->value] ?? null;

        if (is_string($source)) {
            $lines[] = '';
            $lines[] = 'Open the implementation at: '.$source;
        }

        $lines[] = '';
        $lines[] = NoteTrustReminder::LINE;

        return implode("\n", $lines);
    }

    /**
     * @param  list<string>  $references
     * @return list<string>
     */
    private function contextSection(array $references): array
    {
        $knowledge = $this->knowledgeLens->aboutLines($references);
        $rules = $this->knowledgeLens->ruleLines($references);
        $lines = [];

        if ($knowledge !== []) {
            $lines = ['', 'Knowledge about this class (lookup-node takes the id):', ...$knowledge];
        }

        if ($rules !== []) {
            $lines = [...$lines, '', 'Rules this class must follow (etruscan:check enforces them):', ...$rules];
        }

        $evidence = $this->evidenceLens->lines($references);

        if ($evidence !== []) {
            $lines = [...$lines, '', 'Evidence:', ...$evidence];
        }

        return $lines;
    }
}
