<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

/**
 * What the upgrade from 1.x did, or would do on a dry run.
 */
final readonly class UpgradeReport
{
    /**
     * @param  int  $files  Source files whose map attributes, imports or class comment changed.
     * @param  int  $comments  Note descriptions moved into the comment above their class.
     * @param  list<string>  $pages  Files written for the words that do not fit a comment.
     * @param  int  $entries  Knowledge entries whose aliases became class names.
     * @param  int  $removed  Generated files deleted.
     * @param  list<string>  $kept  Notes left alone: they hold words, but their class is gone.
     */
    public function __construct(
        public int $files,
        public int $comments,
        public array $pages,
        public int $entries,
        public int $removed,
        public array $kept,
    ) {}
}
