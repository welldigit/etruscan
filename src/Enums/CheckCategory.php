<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Enums;

enum CheckCategory: string
{
    case Knowledge = 'knowledge';
    case Rule = 'rule';
    case UnresolvedAttribute = 'unresolved-attribute';
    case ScanIncomplete = 'scan-incomplete';
    case LeftoverMap = 'leftover-map';
}
