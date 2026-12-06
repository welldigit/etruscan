<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Enums;

/**
 * Who wrote a knowledge entry. An agent may draft knowledge, but only a
 * person can make it trusted: an agent-proposed entry is served with a
 * warning until someone approves it.
 */
#[\EtruscanNode('provenance')]
#[\EtruscanLayer('enum')]
#[\EtruscanContext('knowledge')]
enum Provenance: string
{
    case Human = 'human';
    case AgentProposed = 'agent-proposed';
    case HumanApproved = 'human-approved';

    public function trusted(): bool
    {
        return $this !== self::AgentProposed;
    }
}
