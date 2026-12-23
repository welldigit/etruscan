<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use PhpParser\Node;
use PhpParser\Node\Attribute;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use WellDigit\Etruscan\Utilities\EtruscanAttribute;

/**
 * Takes the 1.x map out of one source file: removes the map attributes and
 * their imports, and writes a class's note description into the comment
 * above the class. It edits the text at the positions the parser reports,
 * so every other byte of the file stays as it was.
 *
 * @phpstan-type Edit array{start: int, end: int, text: string}
 */
final readonly class MapSourceEditor
{
    /**
     * @param  array<string, string>  $descriptions  Lower-cased FQCN => words for the comment above that class.
     */
    public function __invoke(string $contents, array $descriptions): string
    {
        $ast = $this->parse($contents);
        $finder = new NodeFinder;
        $edits = [];

        foreach ($finder->findInstanceOf($ast, ClassLike::class) as $class) {
            foreach ($class->attrGroups as $group) {
                $kept = array_filter($group->attrs, fn (Attribute $attribute): bool => ! EtruscanAttribute::isMapAttribute($this->resolved($attribute->name)));

                if (count($kept) === count($group->attrs)) {
                    continue;
                }

                $edits[] = $kept === []
                    ? $this->removal($contents, $group->getStartFilePos(), $group->getEndFilePos() + 1)
                    : [
                        'start' => $group->getStartFilePos(),
                        'end' => $group->getEndFilePos() + 1,
                        'text' => '#['.implode(', ', array_map(
                            static fn (Attribute $attribute): string => substr($contents, $attribute->getStartFilePos(), $attribute->getEndFilePos() + 1 - $attribute->getStartFilePos()),
                            $kept,
                        )).']',
                    ];
            }

            $description = $class->namespacedName === null ? '' : ($descriptions[strtolower($class->namespacedName->toString())] ?? '');

            if ($description !== '') {
                $edits[] = $this->comment($contents, $class, $description);
            }
        }

        return $this->apply($contents, [...$edits, ...$this->imports($contents, $finder->findInstanceOf($ast, Use_::class), $finder->findInstanceOf($ast, GroupUse::class))]);
    }

    /**
     * The map aliases the file's classes carry.
     *
     * @return array<string, string> Alias => FQCN.
     */
    public function aliases(string $contents): array
    {
        $aliases = [];

        foreach ((new NodeFinder)->findInstanceOf($this->parse($contents), ClassLike::class) as $class) {
            foreach ($class->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    $alias = $attribute->args[0]->value ?? null;

                    if ($alias instanceof String_ && $class->namespacedName !== null && preg_match('/(^|\\\\)EtruscanNode$/i', $this->resolved($attribute->name)) === 1) {
                        $aliases[$alias->value] = $class->namespacedName->toString();
                    }
                }
            }
        }

        return $aliases;
    }

    /**
     * @return array<Node>
     */
    private function parse(string $contents): array
    {
        $traverser = new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]));
        $parser = (new ParserFactory)->createForHostVersion();

        return $traverser->traverse($parser->parse($contents) ?? []);
    }

    private function resolved(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        return $resolved instanceof Name ? $resolved->toString() : $name->toString();
    }

    /**
     * Imports of the attributes, which no longer exist, whatever is left
     * using them. A group import is removed when nothing else is in it.
     *
     * @param  array<Use_>  $uses
     * @param  array<GroupUse>  $groups
     * @return list<Edit>
     */
    private function imports(string $contents, array $uses, array $groups): array
    {
        $edits = [];

        foreach ([...$uses, ...$groups] as $use) {
            $prefix = $use instanceof GroupUse ? $use->prefix->toString().'\\' : '';
            $gone = array_filter($use->uses, static function ($item) use ($prefix): bool {
                $name = $prefix.$item->name->toString();

                return EtruscanAttribute::isMapAttribute($name)
                    && (! str_contains($name, '\\') || str_starts_with($name, 'WellDigit\Etruscan\Attributes\\'));
            });

            if ($gone !== [] && count($gone) === count($use->uses)) {
                $edits[] = $this->removal($contents, $use->getStartFilePos(), $use->getEndFilePos() + 1);
            }
        }

        return $edits;
    }

    /**
     * Cuts a span, and its whole line when nothing else is on it.
     *
     * @return Edit
     */
    private function removal(string $contents, int $start, int $end): array
    {
        $lineStart = (int) strrpos(substr($contents, 0, $start), "\n") + 1;
        $newline = strpos($contents, "\n", $end);
        $lineEnd = $newline === false ? strlen($contents) : $newline + 1;

        if (trim(substr($contents, $lineStart, $start - $lineStart)) === '' && trim(substr($contents, $end, $lineEnd - $end)) === '') {
            return ['start' => $lineStart, 'end' => $lineEnd, 'text' => ''];
        }

        // Something shares the line: take the space after the span with it.
        $end += strspn($contents, " \t", $end);

        return ['start' => $start, 'end' => $end, 'text' => ''];
    }

    /**
     * The description as a new comment above the class, or added to the one
     * already there: ahead of its first `@tag`, where prose belongs.
     *
     * @return Edit
     */
    private function comment(string $contents, ClassLike $class, string $description): array
    {
        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $words = preg_split('/\R/', $description) ?: [];
        $existing = $class->getDocComment();

        $start = $existing?->getStartFilePos() ?? $class->getStartFilePos();
        $lineStart = (int) strrpos("\n".substr($contents, 0, $start), "\n");
        $indent = substr($contents, $lineStart, $start - $lineStart);
        $indent = trim($indent) === '' ? $indent : '';

        if ($existing === null) {
            $start -= strlen($indent);

            return ['start' => $start, 'end' => $start, 'text' => $indent.$this->docblock($words, $newline.$indent).$newline];
        }

        $lines = array_map(
            static fn (string $line): string => rtrim((string) preg_replace('/^\s*\* ?/', '', $line)),
            preg_split('/\R/', trim(substr($existing->getText(), 3, -2))) ?: [],
        );
        $flat = static fn (array $text): string => (string) preg_replace('/\s+/', ' ', trim(implode(' ', $text)));
        $merged = $lines;

        if (! str_contains($flat($lines), $flat($words))) {
            $tag = array_find_key($lines, static fn (string $line): bool => str_starts_with($line, '@')) ?? count($lines);
            $before = $this->trimmed(array_slice($lines, 0, $tag));
            $after = array_slice($lines, $tag);
            $merged = [...$before, ...($before === [] ? [] : ['']), ...$words, ...($after === [] ? [] : ['', ...$after])];
        }

        return [
            'start' => $start,
            'end' => $existing->getEndFilePos() + 1,
            'text' => $merged === $lines ? $existing->getText() : $this->docblock($merged, $newline.$indent),
        ];
    }

    /**
     * @param  array<string>  $lines
     */
    private function docblock(array $lines, string $newline): string
    {
        return implode($newline, ['/**', ...array_map(static fn (string $line): string => rtrim(' * '.$line), $lines), ' */']);
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function trimmed(array $lines): array
    {
        while ($lines !== [] && $lines[array_key_last($lines)] === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * @param  list<Edit>  $edits
     */
    private function apply(string $contents, array $edits): string
    {
        // From the end, so earlier positions stay true. At one position the
        // removal goes first and the comment lands in front of what is left.
        usort($edits, static fn (array $first, array $second): int => [$second['start'], $second['end']] <=> [$first['start'], $first['end']]);

        foreach ($edits as $edit) {
            $contents = substr_replace($contents, $edit['text'], $edit['start'], $edit['end'] - $edit['start']);

            // Removing the last import leaves two blank lines where one was.
            if ($edit['text'] === '' && preg_match('/\R\R\z/', substr($contents, 0, $edit['start'])) === 1) {
                $contents = substr($contents, 0, $edit['start']).preg_replace('/\A\R/', '', substr($contents, $edit['start']));
            }
        }

        return $contents;
    }
}
