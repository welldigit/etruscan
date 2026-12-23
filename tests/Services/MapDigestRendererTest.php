<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Payloads\ParsedNote;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Services\MapDigestRenderer;
use WellDigit\Etruscan\Utilities\NodeSummaryLine;
use WellDigit\Etruscan\Utilities\TokenEstimator;

/**
 * @param  string|list<string>  $context
 */
function digestNote(string $alias, string $description, string|array $context = 'monitor'): ParsedNote
{
    return new ParsedNote(
        alias: $alias,
        frontmatter: ['alias' => $alias, 'source' => 'src/'.$alias.'.php', 'context' => $context, 'generated_by' => 'etruscan'],
        description: $description,
        manual: '',
        links: [],
        referencedBy: [],
    );
}

test('the index groups nodes by axis, one line each', function () {
    $digest = app(MapDigestRenderer::class)([
        'monitor' => digestNote('monitor', 'The uptime monitor aggregate.'),
        'invoice' => digestNote('invoice', 'A billable invoice.', 'billing'),
    ], 'context', 'generated_by');

    expect($digest)->toContain('The landmarks, grouped by [context]')
        ->and($digest)->toContain('## billing')
        ->and($digest)->toContain('## monitor')
        ->and($digest)->toContain('- monitor (src/monitor.php) — The uptime monitor aggregate.')
        ->and($digest)->toEndWith("\n");
});

// The index is imported into CLAUDE.md, so it should say what it is and what it
// is not — an agent reading it has no other context for where it came from.
test('the header frames the index as a pointer at the code, not a stand-in for it', function () {
    $digest = app(MapDigestRenderer::class)(['monitor' => digestNote('monitor', 'Intent.')], 'context', 'generated_by');

    expect($digest)->toContain('# Codebase map')
        ->and($digest)->toContain('not a substitute for it')
        ->and($digest)->toContain('the source is')
        ->and($digest)->toContain('etruscan:export');
});

/**
 * Re-exporting an unchanged map must produce the same bytes: the index is
 * committed and imported into a cached prefix, so churn dirties every diff and
 * invalidates the cache the artifact exists to fill.
 */
test('the same map renders byte-identically every time', function () {
    $notes = [
        'monitor' => digestNote('monitor', 'The uptime monitor aggregate.'),
        'invoice' => digestNote('invoice', 'A billable invoice.', 'billing'),
    ];

    expect(app(MapDigestRenderer::class)($notes, 'context', 'generated_by'))
        ->toBe(app(MapDigestRenderer::class)($notes, 'context', 'generated_by'));
});

test('a node serving several contexts is listed under each of them', function () {
    $digest = app(MapDigestRenderer::class)([
        'shared' => digestNote('shared', 'Serves two contexts.', ['monitor', 'billing']),
    ], 'context', 'generated_by');

    expect(substr_count($digest, '- shared (src/shared.php)'))->toBe(2);
});

test('descriptions are clipped so one verbose node cannot dominate the index', function () {
    $digest = app(MapDigestRenderer::class)([
        'verbose' => digestNote('verbose', str_repeat('a', 600)),
    ], 'context', 'generated_by');

    $line = collect(explode("\n", $digest))->first(fn (string $l): bool => str_starts_with($l, '- verbose'));

    expect($line)->toEndWith('...')
        ->and(mb_strlen((string) $line))->toBeLessThan(NodeSummaryLine::DESCRIPTION_LIMIT + 100);
});

test('an axis no node carries falls back the way map-overview does', function () {
    $digest = app(MapDigestRenderer::class)(['monitor' => digestNote('monitor', 'Intent.')], 'domain', 'generated_by');

    expect($digest)->toContain('grouped by [context]');
});

test('over budget, each group keeps its most important landmarks first and names the next ones by alias', function () {
    $notes = [];

    foreach (range(1, 60) as $index) {
        $alias = sprintf('node-%02d', $index);
        $notes[$alias] = new ParsedNote(
            alias: $alias,
            frontmatter: ['alias' => $alias, 'source' => 'src/'.$alias.'.php', 'context' => 'monitor', 'generated_by' => 'etruscan'],
            description: $index === 30 ? 'Described by a person.' : '',
            manual: '',
            links: [],
            referencedBy: array_fill(0, $index === 50 ? 20 : 0, 'someone'),
        );
    }

    $digest = app(MapDigestRenderer::class)($notes, 'context', 'generated_by', budget: 400);
    $lines = explode("\n", $digest);
    $landmarkLines = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, '- node-')));

    expect($landmarkLines[0])->toStartWith('- node-50 (src/node-50.php)')
        ->and($landmarkLines[1])->toStartWith('- node-30 (src/node-30.php)')
        ->and($digest)->toContain('most important landmark(s), one kind at a time')
        ->and($digest)->not->toContain('This is an index of the code')
        ->and($digest)->toMatch('/- also: node-\d\d, node-\d\d/')->not->toContain('- also: node-50')
        ->and(TokenEstimator::estimate(strlen($digest)))->toBeLessThanOrEqual(400);
});

test('the ranked index renders byte-identically every time', function () {
    $notes = [];

    foreach (range(1, 40) as $index) {
        $notes['n'.$index] = digestNote('n'.$index, str_repeat('word ', 30));
    }

    expect(app(MapDigestRenderer::class)($notes, 'context', 'generated_by', budget: 400))
        ->toBe(app(MapDigestRenderer::class)($notes, 'context', 'generated_by', budget: 400));
});

test('over budget, the order takes turns between kinds, counts what a landmark uses, and lifts the ones knowledge is about', function () {
    $knowledgePath = sys_get_temp_dir().'/etruscan-digest-kb-'.uniqid();
    File::ensureDirectoryExists($knowledgePath);
    File::put($knowledgePath.'/plan.md', "---\nid: plan-limits\ntype: spec\nabout:\n  - quiet-service\n  - Fixture\\Digest\\Missing\n---\n\nWords.\n");
    config()->set('etruscan.knowledge_path', $knowledgePath);

    $notes = [];
    $inventory = [];
    $kinds = ['model' => 3, 'enum' => 6, 'service' => 3];

    foreach ($kinds as $kind => $count) {
        foreach (range(1, $count) as $index) {
            $alias = $kind.'-'.$index;
            $fqcn = 'Fixture\\Digest\\'.ucfirst($kind).$index;
            $notes[$alias] = new ParsedNote(
                alias: $alias,
                frontmatter: ['alias' => $alias, 'fqcn' => $fqcn, 'source' => 'src/'.$alias.'.php', 'context' => 'monitor', 'generated_by' => 'etruscan'],
                description: '',
                manual: '',
                links: $kind === 'service' && $index === 2 ? array_fill(0, 30, 'x') : [],
                referencedBy: array_fill(0, $kind === 'enum' ? 20 - $index : 10 - $index, 'someone'),
            );
            $inventory[] = new ScannedClass(fqcn: $fqcn, axes: [], references: [], sourcePath: '/src/'.$alias.'.php', alias: $alias, kind: $kind);
        }
    }

    $notes['quiet-service'] = new ParsedNote(
        alias: 'quiet-service',
        frontmatter: ['alias' => 'quiet-service', 'fqcn' => 'Fixture\\Digest\\Quiet', 'source' => 'src/quiet.php', 'context' => 'monitor', 'layer' => 'service', 'generated_by' => 'etruscan'],
        description: '',
        manual: '',
        links: [],
        referencedBy: [],
    );
    $inventory[] = new ScannedClass(fqcn: 'Fixture\\Digest\\Quiet', axes: [], references: [], sourcePath: '/src/quiet.php', alias: 'quiet-service', kind: 'service');

    $digest = app(MapDigestRenderer::class)($notes, 'context', 'generated_by', $inventory, budget: 235);
    preg_match_all('/^- ([a-z]+-[a-z0-9]+) \(/m', $digest, $full);
    preg_match('/^- also: (.*)$/m', $digest, $also);
    $order = [...$full[1], ...explode(', ', $also[1] ?? '')];

    expect(array_slice($order, 0, 6))->toBe(['service-2', 'enum-1', 'model-1', 'quiet-service', 'enum-2', 'model-2'])
        ->and(TokenEstimator::estimate(strlen($digest)))->toBeLessThanOrEqual(235);

    $withoutInventory = app(MapDigestRenderer::class)($notes, 'context', 'generated_by', budget: 235);

    expect($withoutInventory)->toContain('quiet-service');

    File::deleteDirectory($knowledgePath);
});
