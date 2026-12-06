<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Enums\Provenance;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Services\ItemResolver;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Utilities\EtruscanConfig;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * The one write an agent may make: a finding, saved as agent-proposed so it
 * is served with a warning until a person approves it. It lands in the
 * knowledge folder as an ordinary file, so it is reviewed in the diff like
 * any other change.
 */
#[\EtruscanNode('record-finding')]
#[\EtruscanLayer('tool')]
#[\EtruscanContext('mcp')]
#[\EtruscanContext('knowledge')]
final class RecordFinding extends Tool
{
    public const int TITLE_LIMIT = 120;

    public const int BODY_LIMIT = 2000;

    protected string $description = 'Saves something you learned the hard way about this codebase (a trap, a non-obvious constraint, the real reason behind odd code) as a finding in the knowledge folder, bound to the classes it is about, so the next session finds it through lookup-node and search-map. It is stored as agent-proposed and served with a warning until a person approves it. Record only what the code does not already say; never record secrets.';

    public function __construct(
        private readonly KnowledgeBase $knowledgeBase,
        private readonly InventoryIndex $inventoryIndex,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('One line saying what to do or avoid, at most '.self::TITLE_LIMIT.' characters.')->required(),
            'body' => $schema->string()->description('Why, in a few sentences a future reader can act on, at most '.self::BODY_LIMIT.' characters.')->required(),
            'about' => $schema->array()->items($schema->string())->description('The classes it is about: alias, FQCN or unique short class name.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $title = trim((string) $request->string('title'));
        $body = trim((string) $request->string('body'));
        $aboutInput = $request->get('about');
        $about = [];

        foreach (is_array($aboutInput) ? $aboutInput : [] as $reference) {
            if (is_string($reference) && trim($reference) !== '') {
                $about[] = trim($reference);
            }
        }

        if ($title === '' || $body === '') {
            return Response::error('Give the finding a title and a body.');
        }

        if (mb_strlen($title) > self::TITLE_LIMIT || mb_strlen($body) > self::BODY_LIMIT) {
            return Response::error(sprintf('Keep the title within %d characters and the body within %d.', self::TITLE_LIMIT, self::BODY_LIMIT));
        }

        $id = Str::slug($title);

        if ($id === '') {
            return Response::error('Give the finding a title with words in it.');
        }

        $existing = ($this->knowledgeBase)();
        $path = EtruscanConfig::knowledgePath().'/findings/'.$id.'.md';

        if (isset($existing[$id]) || File::exists($path)) {
            return Response::error(sprintf('Knowledge [%s] already exists; look it up with lookup-node, and reword the title if this is a different finding.', $id));
        }

        $resolver = ItemResolver::fromInventory($this->inventoryIndex->read(EtruscanConfig::vaultPath()));
        $unknown = array_values(array_filter($about, static fn (string $reference): bool => $resolver->resolve($reference) === null));

        File::ensureDirectoryExists(dirname($path));
        File::put($path, implode("\n", [
            '---',
            'id: '.$id,
            'type: '.KnowledgeType::Finding->value,
            'title: '.str_replace("\n", ' ', $title),
            'status: active',
            'provenance: '.Provenance::AgentProposed->value,
            'about:',
            ...array_map(static fn (string $reference): string => '  - '.$reference, $about),
            '---',
            '',
            $body,
            '',
        ]));

        $text = sprintf(
            'Recorded finding [%s] in %s as agent-proposed. It is served with a warning until a person reviews it and runs php artisan etruscan:approve %s.',
            $id,
            SourcePathRelativizer::relativize($path),
            $id,
        );

        if ($unknown !== []) {
            $text .= ' Not in the inventory: '.implode(', ', $unknown).'. Check the names, or regenerate the map if the classes are new.';
        }

        return Response::text($text);
    }
}
