<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use WellDigit\Etruscan\Payloads\KnowledgeEntry;
use WellDigit\Etruscan\Payloads\ScannedClass;

/**
 * Writes witnesses. Generation only fills in the missing ones — an existing
 * witness is a person's statement that the words matched the code at that
 * point, and only etruscan:verify, run by that person, may move it.
 */
#[\EtruscanNode('knowledge-stamper')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('knowledge')]
final readonly class KnowledgeStamper
{
    public function __construct(private KnowledgeBase $knowledgeBase, private KnowledgeWriter $knowledgeWriter) {}

    /**
     * Stamps every resolvable item that has no witness yet, and restamps a
     * witness taken under another hashing of the same code (see
     * ItemResolver::restampable): that is not a person's check moving.
     *
     * @param  list<ScannedClass>  $scannedClasses
     * @return int Entries written.
     */
    public function stampMissing(array $scannedClasses): int
    {
        $resolver = ItemResolver::fromScan($scannedClasses);
        $written = 0;

        foreach (($this->knowledgeBase)() as $entry) {
            $witness = $entry->witness;

            foreach ($entry->about as $reference) {
                $hash = $resolver->hash($reference, $entry->strict);

                if ($hash !== null && (! isset($witness[$reference]) || $resolver->restampable($reference, $entry->strict, $witness[$reference]))) {
                    $witness[$reference] = $hash;
                }
            }

            if ($witness !== $entry->witness) {
                $this->knowledgeWriter->writeWitness($entry->path, $witness);
                $written++;
            }
        }

        return $written;
    }

    /**
     * Re-stamps one entry from the current code, after a person has checked
     * that its words still hold. References that resolve to nothing are left
     * out; check keeps reporting them until the `about` list is fixed.
     *
     * @param  list<ScannedClass>  $scannedClasses
     */
    public function verify(KnowledgeEntry $entry, array $scannedClasses): void
    {
        $resolver = ItemResolver::fromScan($scannedClasses);
        $witness = [];

        foreach ($entry->about as $reference) {
            $hash = $resolver->hash($reference, $entry->strict);

            if ($hash !== null) {
                $witness[$reference] = $hash;
            }
        }

        $this->knowledgeWriter->writeWitness($entry->path, $witness);
    }
}
