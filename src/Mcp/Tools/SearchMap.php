<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use WellDigit\Etruscan\Enums\UsageEventType;
use WellDigit\Etruscan\Enums\UsageOutcome;
use WellDigit\Etruscan\Mcp\Services\ConsultationRecorder;
use WellDigit\Etruscan\Mcp\Services\KnowledgeLens;
use WellDigit\Etruscan\Mcp\Services\MapReader;
use WellDigit\Etruscan\Mcp\Services\MapSearch;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\NodeSummaryLine;

#[IsReadOnly]
#[\EtruscanNode('search-map')]
#[\EtruscanLayer('tool')]
#[\EtruscanContext('mcp')]
final class SearchMap extends Tool
{
    /** Inventory classes with no note listed under the node matches. */
    private const int INVENTORY_LIMIT = 5;

    /** Knowledge entries listed after the classes. */
    private const int KNOWLEDGE_LIMIT = 5;

    protected string $description = 'Finds map nodes, unannotated classes and knowledge entries matching one term (alias, class name, axes, description, title). Returns one line each with alias and source path. Use it to turn a name or concept into an alias for lookup-node.';

    public function __construct(
        private readonly MapReader $mapReader,
        private readonly MapSearch $mapSearch,
        private readonly ConsultationRecorder $consultationRecorder,
        private readonly InventoryIndex $inventoryIndex,
        private readonly KnowledgeLens $knowledgeLens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('One term, matched as a case-insensitive substring (not tokenised). Prefer a single distinctive word; retry with another rather than combining.')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $query = trim((string) $request->string('query'));

        if ($query === '') {
            return Response::error('Provide a search query.');
        }

        $notesByAlias = ($this->mapReader)();
        $vaultPath = EtruscanConfig::vaultPath();
        $this->knowledgeLens->reload();

        if ($notesByAlias === [] && $this->inventoryIndex->read($vaultPath) === null && ! $this->knowledgeLens->hasEntries()) {
            return Response::error(MapReader::EMPTY_MAP_MESSAGE);
        }

        $matches = $notesByAlias === [] ? [] : ($this->mapSearch)($notesByAlias, $query);
        $items = $this->inventoryIndex->search($vaultPath, $query, self::INVENTORY_LIMIT);
        $knowledge = $this->knowledgeLens->search($query, self::KNOWLEDGE_LIMIT);
        $found = count($matches) + count($items) + count($knowledge);

        $text = $matches === []
            ? 'No nodes match ['.$query.'].'.($found === 0 ? ' Try another term or source search; a miss can mean different terminology, stale data, or missing annotations.' : '')
            : implode("\n", array_map(NodeSummaryLine::render(...), $matches));

        if ($items !== []) {
            $text .= "\n\nInventory classes with no note (lookup-node takes the class name):\n".implode("\n", array_map(
                static fn (array $item): string => sprintf('- %s (%s) [%s]', $item['fqcn'], $item['source'], $item['kind']),
                $items,
            ));
        }

        if ($knowledge !== []) {
            $text .= "\n\nKnowledge (lookup-node takes the id):\n".implode("\n", $knowledge);
        }

        $text .= "\n\n".$this->mapReader->freshnessNotice();

        ($this->consultationRecorder)(
            vaultPath: EtruscanConfig::vaultPath(),
            type: UsageEventType::Search,
            outcome: $found === 0 ? UsageOutcome::Miss : UsageOutcome::Hit,
            subject: $query,
            results: $found,
            servedText: $text,
        );

        return Response::text($text);
    }
}
