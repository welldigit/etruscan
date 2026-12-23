<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Payloads;

use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;

final readonly class CheckFinding
{
    public function __construct(
        public CheckCategory $category,
        public CheckSeverity $severity,
        public string $message,
    ) {}
}
