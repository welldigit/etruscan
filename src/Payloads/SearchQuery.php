<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

/**
 * A search query as the words worth matching. A whole sentence is a fine
 * query: words that carry no meaning ("the", "should") are dropped, unless
 * the query has nothing else, and each word is reduced to its stem so
 * "subscribers" finds a subscriber and "archived" an archive.
 */
#[\EtruscanNode('search-query')]
#[\EtruscanLayer('payload')]
#[\EtruscanContext('mcp')]
final readonly class SearchQuery
{
    private const array STOP_WORDS = [
        'a', 'about', 'after', 'all', 'also', 'an', 'and', 'any', 'are', 'as', 'at', 'be', 'been', 'before', 'but', 'by',
        'can', 'could', 'did', 'do', 'does', 'each', 'for', 'from', 'had', 'has', 'have', 'how', 'i', 'if', 'in', 'instead',
        'into', 'is', 'it', 'its', 'let', 'may', 'more', 'must', 'no', 'not', 'of', 'off', 'on', 'one', 'only', 'or', 'our',
        'out', 'own', 'per', 'should', 'so', 'some', 'such', 'than', 'that', 'the', 'their', 'them', 'then', 'there', 'these',
        'they', 'this', 'those', 'to', 'too', 'up', 'was', 'we', 'were', 'what', 'when', 'where', 'which', 'while', 'who',
        'why', 'will', 'with', 'would', 'you', 'your',
    ];

    /** A stem shorter than this says too little: "string" is not "str". */
    private const int MIN_STEM = 4;

    /**
     * @param  string  $phrase  The whole query, normalized.
     * @param  array<string, string>  $terms  Word => stem, in query order.
     */
    private function __construct(public string $phrase, public array $terms) {}

    public static function parse(string $query): self
    {
        $phrase = self::normalize($query);
        $words = $phrase === '' ? [] : explode(' ', $phrase);
        $meaningful = array_values(array_diff($words, self::STOP_WORDS));
        $terms = [];

        foreach ($meaningful === [] ? $words : $meaningful as $word) {
            $terms[$word] = self::stem($word);
        }

        return new self($phrase, array_map(strval(...), $terms));
    }

    /**
     * Lower-cased words separated by single spaces: camel case, kebab case,
     * namespaces, paths and punctuation all split the same way, so
     * "MonitorCreate", "monitor-create" and "Monitor, create?" are one query.
     */
    public static function normalize(string $text): string
    {
        $words = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $text);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($words)));
    }

    private static function stem(string $word): string
    {
        foreach (['ies' => 'y', 'ing' => '', 'ed' => '', 'es' => '', 's' => ''] as $suffix => $replacement) {
            if (! str_ends_with($word, $suffix) || str_ends_with($word, 'ss')) {
                continue;
            }

            $stem = substr($word, 0, -strlen($suffix)).$replacement;

            return strlen($stem) >= self::MIN_STEM ? $stem : $word;
        }

        return $word;
    }
}
