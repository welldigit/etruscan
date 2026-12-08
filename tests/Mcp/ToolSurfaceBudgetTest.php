<?php

declare(strict_types=1);

use WellDigit\Etruscan\Mcp\Tools\LookupNode;
use WellDigit\Etruscan\Mcp\Tools\MapOverview;
use WellDigit\Etruscan\Mcp\Tools\RecordFinding;
use WellDigit\Etruscan\Mcp\Tools\SearchMap;
use WellDigit\Etruscan\Mcp\Tools\TraceNode;
use WellDigit\Etruscan\Utilities\TokenEstimator;

/*
 * The tool descriptions and parameters sit in an agent's context on every
 * request, whether or not a tool is called. The response bodies carry the
 * detail; the advertised surface only has to say which tool to reach for.
 */
test('the advertised tool surface stays under 1,000 tokens', function () {
    $chars = 0;

    foreach ([MapOverview::class, SearchMap::class, LookupNode::class, TraceNode::class, RecordFinding::class] as $tool) {
        $chars += mb_strlen((string) json_encode(app($tool)->toArray()));
    }

    expect(TokenEstimator::estimate($chars))->toBeLessThan(1000);
});
