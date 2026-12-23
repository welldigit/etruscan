<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Enums;

enum CheckSeverity: string
{
    case Error = 'error';
    case Warning = 'warning';
}
