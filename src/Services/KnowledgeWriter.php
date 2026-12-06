<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;

/**
 * The only writes Etruscan makes to a knowledge file: the witness block and,
 * on approval, the provenance line. Every other byte — the body, the other
 * keys, their order and comments — stays exactly as the person wrote it.
 */
#[\EtruscanNode('knowledge-writer')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final readonly class KnowledgeWriter
{
    /**
     * @param  array<string, string>  $witness
     */
    public function writeWitness(string $path, array $witness): void
    {
        ksort($witness);

        $block = ['witness:'];

        foreach ($witness as $reference => $hash) {
            $block[] = sprintf('  "%s": %s', $reference, $hash);
        }

        $this->rewrite($path, function (array $lines) use ($block): array {
            $kept = $this->withoutKey($lines, 'witness');

            return $block === ['witness:'] ? $kept : [...$kept, ...$block];
        });
    }

    public function writeProvenance(string $path, string $provenance): void
    {
        $this->rewrite($path, function (array $lines) use ($provenance): array {
            foreach ($lines as $index => $line) {
                if (preg_match('/^provenance:/', $line) === 1) {
                    $lines[$index] = 'provenance: '.$provenance;

                    return $lines;
                }
            }

            return [...$lines, 'provenance: '.$provenance];
        });
    }

    /**
     * @param  callable(list<string>): list<string>  $change
     */
    private function rewrite(string $path, callable $change): void
    {
        $content = File::get($path);

        if (preg_match('/\A---(\R)(.*?)\R---((?:\R|\z).*)\z/s', $content, $matches) !== 1) {
            return;
        }

        $newline = $matches[1];
        $lines = preg_split('/\R/', $matches[2]) ?: [];

        File::replace($path, '---'.$newline.implode($newline, $change($lines)).$newline.'---'.$matches[3], 0666 & ~umask());
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function withoutKey(array $lines, string $key): array
    {
        $kept = [];
        $inside = false;

        foreach ($lines as $line) {
            if (preg_match('/^'.preg_quote($key, '/').':/', $line) === 1) {
                $inside = true;

                continue;
            }

            if ($inside && preg_match('/^\s+\S/', $line) === 1) {
                continue;
            }

            $inside = false;
            $kept[] = $line;
        }

        return $kept;
    }
}
