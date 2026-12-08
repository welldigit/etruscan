<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use WellDigit\Etruscan\Utilities\SourcePathRelativizer;

/**
 * Config as something knowledge can be about. A reference such as
 * `config:billing.trial.days` names a key in `config/billing.php`, and
 * `config:billing` the whole file. The witness hashes the expression the
 * file declares for that key, read statically and printed from its syntax
 * tree, never the value the app loads: `env('TRIAL_DAYS', 14)` hashes the
 * same on every machine whatever the environment says, and changing its
 * default to 30 drifts the entry. Whitespace and comments do not count.
 *
 * @phpstan-import-type ResolvedItem from ItemResolver
 */
#[\EtruscanNode('config-item-reader')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final class ConfigItemReader
{
    public const string PREFIX = 'config:';

    /**
     * @return ResolvedItem|null The config key as an inventory item, or null when the file or key does not exist.
     */
    public static function item(string $reference): ?array
    {
        $reference = trim($reference);

        if (! str_starts_with(strtolower($reference), self::PREFIX)) {
            return null;
        }

        $segments = explode('.', substr($reference, strlen(self::PREFIX)));
        $file = array_shift($segments);

        if (preg_match('/^[A-Za-z0-9_-]+$/', $file) !== 1 || in_array('', $segments, true)) {
            return null;
        }

        $path = app()->configPath($file.'.php');
        $expression = is_file($path) ? self::expression((string) file_get_contents($path), $segments) : null;

        if ($expression === null) {
            return null;
        }

        $hash = substr(hash('sha256', $expression), 0, 12);
        $id = self::PREFIX.implode('.', [$file, ...$segments]);

        return [
            'id' => $id,
            'fqcn' => $id,
            'alias' => null,
            'kind' => 'config',
            'axes' => [],
            'source' => SourcePathRelativizer::relativize($path),
            'surface' => $hash,
            'legacy' => $hash,
            'body' => $hash,
            'legacy_body' => $hash,
        ];
    }

    /**
     * The printed expression at the key path inside the array the file
     * returns, or null when the file does not parse or the key is not there.
     *
     * @param  list<string>  $keys
     */
    private static function expression(string $contents, array $keys): ?string
    {
        try {
            $ast = new ParserFactory()->createForHostVersion()->parse($contents);
        } catch (Error) {
            return null;
        }

        $returned = null;

        foreach ($ast ?? [] as $statement) {
            if ($statement instanceof Return_ && $statement->expr instanceof Expr) {
                $returned = $statement->expr;
            }
        }

        $node = $returned;

        foreach ($keys as $key) {
            $node = $node instanceof Array_ ? self::valueAt($node, $key) : null;
        }

        if ($node === null) {
            return null;
        }

        $traverser = new NodeTraverser(new class extends NodeVisitorAbstract
        {
            public function enterNode(Node $node): null
            {
                $node->setAttribute('comments', []);

                return null;
            }
        });
        $traverser->traverse([$node]);

        return new Standard()->prettyPrintExpr($node);
    }

    private static function valueAt(Array_ $array, string $key): ?Expr
    {
        foreach ($array->items as $item) {
            $itemKey = match (true) {
                $item->key instanceof String_ => $item->key->value,
                $item->key instanceof Int_ => (string) $item->key->value,
                default => null,
            };

            if ($itemKey === $key) {
                return $item->value;
            }
        }

        return null;
    }
}
