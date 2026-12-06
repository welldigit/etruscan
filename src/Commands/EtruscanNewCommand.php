<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use WellDigit\Etruscan\Enums\KnowledgeType;
use WellDigit\Etruscan\Services\KnowledgeBase;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

/**
 * Scaffolds one knowledge entry, so starting a spec or a decision is a
 * single command rather than remembering the frontmatter.
 */
#[Description('Create a knowledge entry (spec, decision, finding, note, rule or term) bound to inventory items')]
#[Signature('etruscan:new
        {type : spec, decision, finding, note, rule or term}
        {title : One line saying what the entry is about}
        {--id= : The permanent id; defaults to a slug of the title}
        {--about=* : An item the entry is about: alias, class:FQCN, FQCN or short class name (repeatable)}
        {--agent : Mark the entry as agent-proposed until a person approves it}')]
#[\EtruscanNode('etruscan-new')]
#[\EtruscanLayer('command')]
#[\EtruscanContext('knowledge')]
#[\EtruscanContext('cli')]
final class EtruscanNewCommand extends Command
{
    public function handle(KnowledgeBase $knowledgeBase): int
    {
        $typeArgument = $this->argument('type');
        $type = is_string($typeArgument) ? KnowledgeType::tryFrom($typeArgument) : null;

        if ($type === null) {
            $this->error('Unknown type; use one of: '.implode(', ', KnowledgeType::values()).'.');

            return self::FAILURE;
        }

        $titleArgument = $this->argument('title');
        $title = is_string($titleArgument) ? trim($titleArgument) : '';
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
        $this->line('  Write the entry, then run php artisan etruscan:generate to stamp its witnesses.');

        return self::SUCCESS;
    }

    private function prompt(KnowledgeType $type): string
    {
        return match ($type) {
            KnowledgeType::Spec => 'What the system must do, in plain sentences. Add an "## Acceptance" list for the cases that prove it.',
            KnowledgeType::Decision => 'What was decided, the alternatives considered, and why this one won.',
            KnowledgeType::Finding => 'What to do (or avoid) and why, in a few lines a future reader can act on.',
            KnowledgeType::Note => 'What this class is for, in one or two sentences.',
            KnowledgeType::Rule => 'Why this rule exists. The constraint itself goes in the frontmatter: from, forbid, unless.',
            KnowledgeType::Term => 'What the word means in this business, and which code it maps to.',
        };
    }
}
