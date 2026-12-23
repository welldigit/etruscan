<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\ItemResolver;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Services\KnowledgeStamper;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * Scaffolds one knowledge entry, so starting a spec or a decision is a
 * single command rather than remembering the frontmatter. The code it is
 * about is stamped as it is now, the moment the words are written.
 */
#[Description('Create a page or another knowledge entry, linked to the code it is about')]
#[Signature('etruscan:new
        {type : page, spec, decision, finding, note, rule or term}
        {title : One line saying what the entry is about}
        {--id= : The permanent id; defaults to a slug of the title}
        {--about=* : Code the entry is about: an FQCN, a unique short class name or config:file.key (repeatable)}
        {--agent : Mark the entry as agent-proposed until a person approves it}
        {--from= : For a rule: the classes it governs, e.g. "kind: controller"}
        {--forbid= : For a rule: what they must not reference, e.g. "kind: model"}
        {--unless= : For a rule: exceptions, e.g. "class: App\\Admin\\**"}')]
final class EtruscanNewCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase, CodebaseScanner $codebaseScanner, KnowledgeStamper $knowledgeStamper): int
    {
        $type = KnowledgeType::tryFrom($this->argument('type'));

        if ($type === null) {
            $this->error('Unknown type; use one of: '.implode(', ', KnowledgeType::values()).'.');

            return self::FAILURE;
        }

        $title = trim($this->argument('title'));
        $idOption = $this->option('id');
        $id = is_string($idOption) && $idOption !== '' ? $idOption : Str::slug($title);

        if ($id === '') {
            $this->error('Give the entry a title or an --id.');

            return self::FAILURE;
        }

        if (array_key_exists($id, $knowledgeBase())) {
            $this->error(sprintf('Knowledge [%s] already exists.', $id));

            return self::FAILURE;
        }

        $path = EtruscanConfig::knowledgePath().'/'.$type->value.'s/'.Str::slug($id).'.md';

        if (File::exists($path)) {
            $this->error('A file already exists at '.$path.'.');

            return self::FAILURE;
        }

        $about = [];

        foreach ((array) $this->option('about') as $item) {
            if (is_string($item) && $item !== '') {
                $about[] = $item;
            }
        }

        $lines = [
            '---',
            'id: '.$id,
            'type: '.$type->value,
            'title: '.$title,
            'status: active',
            'provenance: '.($this->option('agent') ? 'agent-proposed' : 'human'),
            // A spec says what the code does, and that lives in method bodies,
            // which the default witness does not cover.
            ...($type === KnowledgeType::Spec ? ['strict: true'] : []),
            ...$this->ruleLines($type),
            'about:',
            ...array_map(static fn (string $item): string => '  - '.$item, $about),
            '---',
            '',
            $this->prompt($type),
            '',
        ];

        File::ensureDirectoryExists(dirname($path));
        File::put($path, implode("\n", $lines));

        $this->info('Created '.$path);

        if ($about !== []) {
            $scannedClasses = $codebaseScanner(EtruscanConfig::scannedFolders());
            $resolver = ItemResolver::fromScan($scannedClasses);
            $knowledgeStamper->verify($knowledgeBase()[$id], $scannedClasses);

            foreach ($about as $reference) {
                if ($resolver->resolve($reference) === null) {
                    $this->warn(sprintf('  [%s] names no scanned class and no config key; fix it in the about list, then run php artisan etruscan:verify %s.', $reference, $id));
                }
            }
        }

        $this->line(sprintf('  Now write it. To link more code, add it to the about list or put #[\EtruscanSpec(\'%s\')] on the class, then run php artisan etruscan:verify %s.', $id, $id));

        return self::SUCCESS;
    }

    /**
     * A rule's constraint lives in its frontmatter. Given --from and
     * --forbid, the scaffold writes them; without them it writes commented
     * examples, so the shape is on the page but nothing is enforced until a
     * person says what the rule is.
     *
     * @return list<string>
     */
    private function ruleLines(KnowledgeType $type): array
    {
        if ($type !== KnowledgeType::Rule) {
            return [];
        }

        $lines = [];

        foreach (['from' => 'kind: controller', 'forbid' => 'kind: model', 'unless' => 'class: App\Admin\**'] as $key => $example) {
            $value = $this->option($key);
            $selector = is_string($value) ? trim($value, " \t{}") : '';

            $lines[] = $selector === ''
                ? sprintf('# %s: { %s }', $key, $example)
                : sprintf('%s: { %s }', $key, $selector);
        }

        return $lines;
    }

    private function prompt(KnowledgeType $type): string
    {
        return match ($type) {
            KnowledgeType::Page => 'How this part of the system works, for someone who joins tomorrow. Say what the code cannot: the parts, how they fit together, and why.',
            KnowledgeType::Spec => 'What the system must do, in plain sentences. Add an "## Acceptance" list for the cases that prove it.',
            KnowledgeType::Decision => 'What was decided, the alternatives considered, and why this one won.',
            KnowledgeType::Finding => 'What to do (or avoid) and why, in a few lines a future reader can act on.',
            KnowledgeType::Note => 'What to know about this class that is too long for a comment in it.',
            KnowledgeType::Rule => 'Why this rule exists. The constraint itself goes in the frontmatter: from, forbid, unless.',
            KnowledgeType::Term => 'What the word means in this business, and which code it maps to.',
        };
    }
}
