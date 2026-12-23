<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Mcp\Tools\LookupNode;
use WellDigit\Etruscan\Mcp\Tools\SearchMap;
use WellDigit\Etruscan\Mcp\Tools\TraceNode;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\InventoryIndex;
use WellDigit\Etruscan\Services\KindResolver;
use WellDigit\Etruscan\Services\SourceFreshness;
use WellDigit\Etruscan\Services\VendorAncestry;
use WellDigit\Etruscan\Utilities\FqcnPattern;
use WellDigit\Etruscan\Utilities\UsageLogPathResolver;

function inventoryFixture(string $directory): void
{
    $files = [
        'Models/Invoice.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Models;
            final class Invoice extends \Illuminate\Database\Eloquent\Model {}
            PHP,
        'Http/Controllers/Controller.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Http\Controllers;
            abstract class Controller extends \Illuminate\Routing\Controller {}
            PHP,
        'Http/Controllers/InvoiceController.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Http\Controllers;
            use Fixture\App\Domain\Billing\Actions\CreateInvoice;
            use Fixture\App\Http\Requests\StoreInvoiceRequest;
            use Fixture\App\Models\Invoice;
            final class InvoiceController extends Controller
            {
                public function store(StoreInvoiceRequest $request, CreateInvoice $createInvoice): Invoice
                {
                    return $createInvoice();
                }
            }
            PHP,
        'Http/Requests/StoreInvoiceRequest.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Http\Requests;
            final class StoreInvoiceRequest extends \Illuminate\Foundation\Http\FormRequest {}
            PHP,
        'Domain/Billing/Actions/CreateInvoice.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Domain\Billing\Actions;
            use Fixture\App\Models\Invoice;
            final class CreateInvoice
            {
                public function __invoke(): Invoice
                {
                    return new Invoice;
                }
            }
            PHP,
        'Domain/Billing/Actions/VoidInvoice.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Domain\Billing\Actions;
            use WellDigit\Etruscan\Attributes\Vocabulary\EtruscanDomain;
            #[EtruscanDomain('payments')]
            final class VoidInvoice {}
            PHP,
        'Domain/Billing/Contracts/Gateway.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Domain\Billing\Contracts;
            interface Gateway {}
            PHP,
        'Jobs/SendInvoice.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Jobs;
            final class SendInvoice
            {
                use \Illuminate\Foundation\Bus\Dispatchable;
            }
            PHP,
        'Support/Legacy.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Support;
            final class Legacy {}
            PHP,
        'Support/PaymentFailedException.php' => <<<'PHP'
            <?php
            namespace Fixture\App\Support;
            final class PaymentFailedException extends \RuntimeException {}
            PHP,
    ];

    foreach ($files as $path => $contents) {
        File::ensureDirectoryExists(dirname($directory.'/'.$path));
        File::put($directory.'/'.$path, $contents);
    }
}

function inventoryManifest(string $path, string $extra = ''): void
{
    File::put($path, <<<PHP
        <?php

        return [
            'rules' => [
                'Fixture\\\\App\\\\Domain\\\\**' => ['domain' => 'core'],
                'Fixture\\\\App\\\\Domain\\\\Billing\\\\**' => ['domain' => 'billing'],
                '**\\\\Actions\\\\*' => ['layer' => 'action'],
                'Fixture\\\\App\\\\Domain\\\\Billing\\\\Contracts\\\\*' => ['layer' => 'contract'],
                'Fixture\\\\Nowhere\\\\**' => ['domain' => 'ghost'],
            ],
            'items' => [
                'Fixture\\\\App\\\\Support\\\\Legacy' => ['domain' => 'billing', 'layer' => ['service']],
                'Fixture\\\\App\\\\Gone' => ['domain' => 'billing'],
            ],
            'landmarks' => [
                'create-invoice' => 'Fixture\\\\App\\\\Domain\\\\Billing\\\\Actions\\\\CreateInvoice',
                {$extra}
            ],
        ];
        PHP);
}

/**
 * @param  list<ScannedClass>  $scanned
 * @return array<string, ScannedClass>
 */
function inventoryByFqcn(array $scanned): array
{
    $byFqcn = [];

    foreach ($scanned as $class) {
        $byFqcn[$class->fqcn] = $class;
    }

    return $byFqcn;
}

beforeEach(function () {
    $this->fixtureDirectory = sys_get_temp_dir().'/etruscan-inventory-src-'.uniqid();
    $this->vaultPath = sys_get_temp_dir().'/etruscan-inventory-vault-'.uniqid();
    $this->manifestPath = $this->fixtureDirectory.'-etruscan.php';

    inventoryFixture($this->fixtureDirectory);
    inventoryManifest($this->manifestPath);

    config()->set('etruscan.scanned_folders', [$this->fixtureDirectory]);
    config()->set('etruscan.vault_path', $this->vaultPath);
    config()->set('etruscan.manifest_path', $this->manifestPath);
});

afterEach(function () {
    File::deleteDirectory($this->fixtureDirectory);
    File::deleteDirectory($this->vaultPath);
    File::delete($this->manifestPath);
});

test('every class is inventoried with a kind resolved from its lineage, namespace and name', function () {
    $byFqcn = inventoryByFqcn(app(CodebaseScanner::class)([$this->fixtureDirectory]));

    expect(array_map(static fn (ScannedClass $class): string => $class->kind, $byFqcn))->toBe([
        'Fixture\App\Domain\Billing\Actions\CreateInvoice' => 'action',
        'Fixture\App\Domain\Billing\Actions\VoidInvoice' => 'action',
        'Fixture\App\Domain\Billing\Contracts\Gateway' => 'interface',
        'Fixture\App\Http\Controllers\Controller' => 'controller',
        'Fixture\App\Http\Controllers\InvoiceController' => 'controller',
        'Fixture\App\Http\Requests\StoreInvoiceRequest' => 'form-request',
        'Fixture\App\Jobs\SendInvoice' => 'job',
        'Fixture\App\Models\Invoice' => 'model',
        'Fixture\App\Support\Legacy' => 'class',
        'Fixture\App\Support\PaymentFailedException' => 'exception',
    ]);
});

test('manifest kinds teach the resolver a base type it does not know', function () {
    File::put($this->manifestPath, "<?php\n\nreturn ['kinds' => ['Illuminate\\\\Database\\\\Eloquent\\\\Model' => 'record']];\n");

    $byFqcn = inventoryByFqcn(app(CodebaseScanner::class)([$this->fixtureDirectory]));

    expect($byFqcn['Fixture\App\Models\Invoice']->kind)->toBe('record');
});

test('axes come from rules, the most specific rule wins, and items and attributes override in turn', function () {
    $axes = [];

    foreach (app(CodebaseScanner::class)([$this->fixtureDirectory]) as $class) {
        $classAxes = $class->axes;
        ksort($classAxes);
        $axes[$class->fqcn] = $classAxes;
    }

    expect($axes['Fixture\App\Domain\Billing\Actions\CreateInvoice'])->toBe(['domain' => ['billing'], 'layer' => ['action']])
        ->and($axes['Fixture\App\Domain\Billing\Contracts\Gateway'])->toBe(['domain' => ['billing'], 'layer' => ['contract']])
        ->and($axes['Fixture\App\Domain\Billing\Actions\VoidInvoice'])->toBe(['domain' => ['payments'], 'layer' => ['action']])
        ->and($axes['Fixture\App\Support\Legacy'])->toBe(['domain' => ['billing'], 'layer' => ['service']])
        ->and($axes['Fixture\App\Models\Invoice'])->toBe([]);
});

test('kinds follow vendor ancestry past the scan: an auth user is a model, a horizon provider a provider', function () {
    $files = [
        'Models/User.php' => "<?php\nnamespace Fixture\\App\\Models;\nfinal class User extends \\Illuminate\\Foundation\\Auth\\User {}\n",
        'Collections/InvoiceCollection.php' => "<?php\nnamespace Fixture\\App\\Collections;\nfinal class InvoiceCollection extends \\Illuminate\\Database\\Eloquent\\Collection {}\n",
        'Mcp/ListInvoices.php' => "<?php\nnamespace Fixture\\App\\Mcp;\nfinal class ListInvoices extends \\Laravel\\Mcp\\Server\\Tool {}\n",
        'Mcp/BillingServer.php' => "<?php\nnamespace Fixture\\App\\Mcp;\nfinal class BillingServer extends \\Laravel\\Mcp\\Server {}\n",
        'Agents/InvoiceAgent.php' => "<?php\nnamespace Fixture\\App\\Agents;\nfinal class InvoiceAgent implements \\Laravel\\Ai\\Contracts\\Agent {}\n",
    ];

    foreach ($files as $path => $contents) {
        File::ensureDirectoryExists(dirname($this->fixtureDirectory.'/'.$path));
        File::put($this->fixtureDirectory.'/'.$path, $contents);
    }

    $byFqcn = inventoryByFqcn(app(CodebaseScanner::class)([$this->fixtureDirectory]));

    expect($byFqcn['Fixture\App\Models\User']->kind)->toBe('model')
        ->and($byFqcn['Fixture\App\Collections\InvoiceCollection']->kind)->toBe('collection')
        ->and($byFqcn['Fixture\App\Mcp\ListInvoices']->kind)->toBe('mcp-tool')
        ->and($byFqcn['Fixture\App\Mcp\BillingServer']->kind)->toBe('mcp-server')
        ->and($byFqcn['Fixture\App\Agents\InvoiceAgent']->kind)->toBe('ai-agent');
});

test('vendor ancestry is parsed from source, never loaded, through any depth of parents, interfaces and traits', function () {
    $vendor = $this->fixtureDirectory.'-vendor';
    File::ensureDirectoryExists($vendor);
    File::put($vendor.'/Base.php', "<?php\nnamespace Acme;\nabstract class Base extends Middle implements Marker { use Helps; }\n");
    File::put($vendor.'/Middle.php', "<?php\nnamespace Acme;\n// Loading this would fatal: the parent does not exist.\nabstract class Middle extends \\Missing\\Nowhere implements \\Illuminate\\Contracts\\Queue\\ShouldQueue {}\n");
    File::put($vendor.'/Marker.php', "<?php\nnamespace Acme;\ninterface Marker extends Deeper {}\n");
    File::put($vendor.'/Broken.php', '<?php this is not php');

    $files = ['Acme\Base' => 'Base.php', 'Acme\Middle' => 'Middle.php', 'Acme\Marker' => 'Marker.php', 'Acme\Broken' => 'Broken.php'];
    $ancestry = new VendorAncestry(static fn (string $fqcn): ?string => isset($files[$fqcn]) ? $vendor.'/'.$files[$fqcn] : null);

    expect(array_keys($ancestry->of('Acme\Base')))->toEqualCanonicalizing([
        'acme\middle', 'acme\marker', 'acme\helps', 'missing\nowhere', 'illuminate\contracts\queue\shouldqueue', 'acme\deeper',
    ])->and($ancestry->of('Acme\Broken'))->toBe([])
        ->and($ancestry->of('Acme\Unknown'))->toBe([])
        ->and(class_exists('Acme\Middle', false))->toBeFalse();

    $scanned = new ScannedClass('Fixture\App\Queue\Worker', [], [], '/x.php', extendsFqcn: 'Acme\Base');
    $kinds = new KindResolver($ancestry)([$scanned], [ShouldQueue::class => 'queued']);

    expect($kinds['fixture\app\queue\worker'])->toBe('queued');

    File::deleteDirectory($vendor);
});

test('manifest kinds also take class globs, the most specific winning, for classes with no base type', function () {
    File::ensureDirectoryExists($this->fixtureDirectory.'/Domain/Billing/Queries');
    File::put($this->fixtureDirectory.'/Domain/Billing/Queries/OpenInvoices.php', "<?php\nnamespace Fixture\\App\\Domain\\Billing\\Queries;\nfinal class OpenInvoices {}\n");
    File::put($this->fixtureDirectory.'/Domain/Billing/Queries/OverdueInvoices.php', "<?php\nnamespace Fixture\\App\\Domain\\Billing\\Queries;\nfinal class OverdueInvoices {}\n");
    File::put($this->manifestPath, "<?php\n\nreturn ['kinds' => ['**\\\\Queries\\\\*' => 'query', '**\\\\Queries\\\\Overdue*' => 'report']];\n");

    $byFqcn = inventoryByFqcn(app(CodebaseScanner::class)([$this->fixtureDirectory]));

    expect($byFqcn['Fixture\App\Domain\Billing\Queries\OpenInvoices']->kind)->toBe('query')
        ->and($byFqcn['Fixture\App\Domain\Billing\Queries\OverdueInvoices']->kind)->toBe('report')
        ->and($byFqcn['Fixture\App\Domain\Billing\Contracts\Gateway']->kind)->toBe('interface');
});

test('lookup-node by fqcn or short name of a landmark returns its note, and usage counts it under the alias', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $lookup = fn (string $name): string => (string) app(LookupNode::class)->handle(new Request(['alias' => $name]))->content();

    foreach (['CreateInvoice', 'Fixture\App\Domain\Billing\Actions\CreateInvoice', 'create-invoice'] as $name) {
        expect($lookup($name))->toContain('create-invoice')
            ->toContain('alias: create-invoice')
            ->not->toContain('no human has described this class');
    }

    $log = UsageLogPathResolver::resolve($this->vaultPath);
    $subjects = [];

    foreach (array_filter(explode("\n", File::get($log))) as $line) {
        $event = json_decode($line, true);
        $subjects[] = is_array($event) && is_string($event['subject'] ?? null) ? $event['subject'] : '';
    }

    expect(array_values(array_unique($subjects)))->toBe(['create-invoice']);
});

test('a manifest landmark becomes a node with a note, exactly like an attributed class', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $note = File::get($this->vaultPath.'/create-invoice.md');

    expect($note)->toContain('alias: create-invoice')
        ->toContain('domain: billing')
        ->toContain('layer: action')
        ->toContain('## Description')
        ->and(File::exists($this->vaultPath.'/void-invoice.md'))->toBeFalse();
});

test('etruscan:check reports landmarks, items and rules that point at nothing', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Fixture\App\Gone matches no scanned class')
        ->expectsOutputToContain('Manifest rule [Fixture\Nowhere\**] matches no scanned class')
        ->assertSuccessful();

    inventoryManifest($this->manifestPath, "'missing-thing' => 'Fixture\\\\App\\\\Missing',");

    $this->artisan('etruscan:check')
        ->expectsOutputToContain('Manifest landmark [missing-thing] points at Fixture\App\Missing')
        ->assertFailed();
});

test('a malformed manifest entry is skipped and reported without blanking the rest', function () {
    File::put($this->manifestPath, "<?php\n\nreturn ['rules' => ['Fixture\\\\App\\\\Models\\\\*' => 'model', '**\\\\Actions\\\\*' => ['layer' => 'action']]];\n");

    $scanner = app(CodebaseScanner::class);
    $byFqcn = inventoryByFqcn($scanner([$this->fixtureDirectory]));

    expect($byFqcn['Fixture\App\Domain\Billing\Actions\CreateInvoice']->axes)->toBe(['layer' => ['action']])
        ->and(array_map(static fn (CheckFinding $finding): string => $finding->message, $scanner->manifestFindings))
        ->toContain('Manifest rule [Fixture\App\Models\*] is skipped: expected pattern => [axis => value(s)].');
});

test('generation writes the inventory with typed ids, kinds, axes and references', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $inventory = app(InventoryIndex::class)->read($this->vaultPath);

    expect($inventory)->not->toBeNull();

    $items = [];

    foreach ($inventory['items'] ?? [] as $item) {
        $items[$item['id']] = $item;
    }

    $controller = $items['class:Fixture\App\Http\Controllers\InvoiceController'];

    expect($items)->toHaveCount(10)
        ->and($controller['kind'])->toBe('controller')
        ->and($controller['alias'])->toBeNull()
        ->and($controller['source'])->toEndWith('Http/Controllers/InvoiceController.php')
        ->and($controller['references'])->toBe([
            'class:Fixture\App\Domain\Billing\Actions\CreateInvoice',
            'class:Fixture\App\Http\Controllers\Controller',
            'class:Fixture\App\Http\Requests\StoreInvoiceRequest',
            'class:Fixture\App\Models\Invoice',
        ])
        ->and($items['class:Fixture\App\Domain\Billing\Actions\CreateInvoice']['alias'])->toBe('create-invoice');
});

test('lookup-node serves an inventory card for a class that has no note', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $text = (string) app(LookupNode::class)->handle(new Request(['alias' => 'Invoice']))->content();

    expect($text)->toContain('# class:Fixture\App\Models\Invoice')
        ->toContain('kind: model')
        ->toContain('Referenced by: class:Fixture\App\Domain\Billing\Actions\CreateInvoice, class:Fixture\App\Http\Controllers\InvoiceController')
        ->toContain('no human has described this class')
        ->toContain('Open the implementation at:');
});

test('search-map lists inventory classes with no note beside the node matches', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $text = (string) app(SearchMap::class)->handle(new Request(['query' => 'invoice controller']))->content();

    expect($text)->toContain('Inventory classes with no note')
        ->toContain('- Fixture\App\Http\Controllers\InvoiceController (')
        ->toContain('[controller]');
});

test('the exported index summarises the inventory and stays within the orientation budget', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();
    $this->artisan('etruscan:export')->assertSuccessful();

    $digest = File::get($this->vaultPath.'/map.md');

    expect($digest)->toContain('## Inventory')
        ->toContain('Kinds: action, class, controller, exception, form-request, interface, job, model.')
        ->toContain('Domains: billing, payments.')
        ->not->toContain('Shortened to fit');

    config()->set('etruscan.orientation_budget', 120);
    $this->artisan('etruscan:export')->assertSuccessful();

    expect(File::get($this->vaultPath.'/map.md'))->toContain('Shortened to fit the 120-token orientation budget');

    $this->artisan('etruscan:check')->doesntExpectOutputToContain('differs from the notes it indexes');
});

test('adding a class that is not a landmark leaves the exported index alone', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();
    $this->artisan('etruscan:export')->assertSuccessful();
    $before = File::get($this->vaultPath.'/map.md');

    File::put($this->fixtureDirectory.'/Domain/Billing/Actions/CloseInvoice.php', <<<'PHP'
        <?php
        namespace Fixture\App\Domain\Billing\Actions;
        final class CloseInvoice
        {
            public function __construct(private CreateInvoice $createInvoice) {}
        }
        PHP);

    $this->artisan('etruscan:check', ['--fresh' => true])
        ->doesntExpectOutputToContain('differs from the notes it indexes')
        ->doesntExpectOutputToContain('Generated structure differs');

    $this->artisan('etruscan:generate')->assertSuccessful();

    expect(File::get($this->vaultPath.'/map.md'))->toBe($before)
        ->and($before)->not->toMatch('/\d+ (items|nodes|more)/');
});

test('a class marked as a landmark on the class and in the manifest fails the check, even under one alias', function () {
    inventoryManifest($this->manifestPath);
    File::put($this->fixtureDirectory.'/Support/Named.php', <<<'PHP'
        <?php
        namespace Fixture\App\Support;
        #[\WellDigit\Etruscan\Attributes\EtruscanNode('named')]
        final class Named {}
        PHP);
    inventoryManifest($this->manifestPath, "'named' => 'Fixture\\\\App\\\\Support\\\\Named',");

    $scanner = app(CodebaseScanner::class);
    $scanner([$this->fixtureDirectory]);
    $twice = array_values(array_filter($scanner->manifestFindings, static fn (CheckFinding $finding): bool => str_contains($finding->message, 'landmark twice')));

    expect($twice)->toHaveCount(1)
        ->and($twice[0]->severity)->toBe(CheckSeverity::Error);

    $this->artisan('etruscan:check')->expectsOutputToContain('marked as a landmark twice')->assertFailed();
});

test('trace-node traces a class that has no note, by short name or fqcn', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $trace = static fn (array $arguments): string => (string) app(TraceNode::class)->handle(new Request($arguments))->content();
    $text = $trace(['alias' => 'Invoice']);

    expect($text)->toContain('# Fixture\App\Models\Invoice')
        ->toContain('kind: model, no note')
        ->toContain('- Fixture\App\Domain\Billing\Actions\CreateInvoice [create-invoice]')
        ->toContain('- Fixture\App\Http\Controllers\InvoiceController [controller, no note]')
        ->toContain('Source evidence: showing')
        ->and($trace(['alias' => 'Fixture\App\Models\Invoice']))->toBe($text)
        ->and($trace(['alias' => 'Invoice', 'direction' => 'out']))->toContain("Referenced by (scanned classes):\n- (none)")
        ->and($trace(['alias' => 'CreateInvoice']))->toContain('# create-invoice')
        ->and($trace(['alias' => 'Nope']))->toContain('No node or class [Nope]');
});

test('trace-node lists a busy class up to a limit, and the candidates behind a shared short name', function () {
    foreach (range(1, 55) as $index) {
        File::ensureDirectoryExists($this->fixtureDirectory.'/Many/M'.$index);
        File::put($this->fixtureDirectory.'/Many/M'.$index.'/Twin.php', "<?php\nnamespace Fixture\\App\\Many\\M{$index};\nfinal class Twin { public ?\\Fixture\\App\\Support\\Legacy \$legacy = null; }\n");
    }

    $this->artisan('etruscan:generate')->assertSuccessful();

    expect((string) app(TraceNode::class)->handle(new Request(['alias' => 'Legacy']))->content())
        ->toContain('50 of 55')
        ->and((string) app(TraceNode::class)->handle(new Request(['alias' => 'Twin']))->content())
        ->toContain('55 classes are named [Twin]')
        ->toContain('- Fixture\App\Many\M10\Twin (')
        ->toContain('10 of 55');
});

test('editing the manifest marks the map stale until regeneration', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    expect(app(SourceFreshness::class)($this->vaultPath))->toBe('current');

    inventoryManifest($this->manifestPath, "'invoice' => 'Fixture\\\\App\\\\Models\\\\Invoice',");

    expect(app(SourceFreshness::class)($this->vaultPath))->toBe('stale');

    $this->artisan('etruscan:generate')->assertSuccessful();

    expect(app(SourceFreshness::class)($this->vaultPath))->toBe('current');
});

test('fqcn patterns match within one segment with * and across segments with **', function (string $pattern, string $fqcn, bool $matches) {
    expect(FqcnPattern::matches($pattern, $fqcn))->toBe($matches);
})->with([
    ['App\Domain\Billing\**', 'App\Domain\Billing\Actions\CreateInvoice', true],
    ['App\Domain\Billing\**', 'App\Domain\Monitor\Thing', false],
    ['**\Actions\*', 'App\Domain\Billing\Actions\CreateInvoice', true],
    ['**\Actions\*', 'App\Domain\Billing\Actions\Nested\Deep', false],
    ['app\models\*', 'App\Models\Invoice', true],
    ['*Controller', 'App\Http\InvoiceController', false],
]);

test('the inventory index finds by id, fqcn or a unique short name, and rejects other versions', function () {
    $this->artisan('etruscan:generate')->assertSuccessful();

    $index = app(InventoryIndex::class);

    expect($index->find($this->vaultPath, 'class:Fixture\App\Models\Invoice')['kind'] ?? null)->toBe('model')
        ->and($index->find($this->vaultPath, '\Fixture\App\Models\Invoice')['kind'] ?? null)->toBe('model')
        ->and($index->find($this->vaultPath, 'Controller')['kind'] ?? null)->toBe('controller')
        ->and($index->find($this->vaultPath, 'Nothing'))->toBeNull()
        ->and($index->search($this->vaultPath, '  ', 5))->toBe([])
        ->and($index->search($this->vaultPath, 'invoice', 0))->toBe([])
        ->and($index->referencedBy($this->vaultPath, 'class:Fixture\App\Support\Legacy'))->toBe([]);

    File::put($this->vaultPath.'/.reports/'.InventoryIndex::FILE_NAME, json_encode(['version' => 99, 'items' => []], JSON_THROW_ON_ERROR));

    expect($index->read($this->vaultPath))->toBeNull()
        ->and($index->find($this->vaultPath, 'Invoice'))->toBeNull()
        ->and($index->search($this->vaultPath, 'invoice', 5))->toBe([])
        ->and($index->referencedBy($this->vaultPath, 'class:Fixture\App\Models\Invoice'))->toBe([]);

    File::put($this->vaultPath.'/.reports/'.InventoryIndex::FILE_NAME, json_encode(['version' => InventoryIndex::VERSION, 'items' => [['id' => 1]]], JSON_THROW_ON_ERROR));

    expect($index->read($this->vaultPath))->toBeNull();
});

test('a landmark named for a class that already carries an alias keeps the attribute alias and says so', function () {
    File::put($this->fixtureDirectory.'/Support/Named.php', <<<'PHP'
        <?php
        namespace Fixture\App\Support;
        #[\WellDigit\Etruscan\Attributes\EtruscanNode('named')]
        final class Named {}
        PHP);
    inventoryManifest($this->manifestPath, "'other-name' => 'Fixture\\\\App\\\\Support\\\\Named', 'twice' => 'Fixture\\\\App\\\\Domain\\\\Billing\\\\Actions\\\\CreateInvoice',");

    $scanner = app(CodebaseScanner::class);
    $byFqcn = inventoryByFqcn($scanner([$this->fixtureDirectory]));
    $messages = array_map(static fn (CheckFinding $finding): string => $finding->message, $scanner->manifestFindings);

    expect($byFqcn['Fixture\App\Support\Named']->alias)->toBe('named')
        ->and(implode("\n", $messages))
        ->toContain("Fixture\\App\\Support\\Named is marked as a landmark twice: #[\\EtruscanNode('named')] on the class, and [other-name] in the manifest.")
        ->toContain('Manifest names Fixture\App\Domain\Billing\Actions\CreateInvoice as two landmarks, [create-invoice] and [twice]; keep one alias.');
});

test('the class own axis attributes keep their declared order ahead of manifest axes', function () {
    File::put($this->fixtureDirectory.'/Domain/Billing/Actions/RefundInvoice.php', <<<'PHP'
        <?php
        namespace Fixture\App\Domain\Billing\Actions;
        use WellDigit\Etruscan\Attributes\Vocabulary\EtruscanContext;
        use WellDigit\Etruscan\Attributes\Vocabulary\EtruscanLayer;
        #[EtruscanLayer('action')]
        #[EtruscanContext('core')]
        final class RefundInvoice {}
        PHP);

    $refund = inventoryByFqcn(app(CodebaseScanner::class)([$this->fixtureDirectory]))['Fixture\App\Domain\Billing\Actions\RefundInvoice'];

    expect(array_keys($refund->axes))->toBe(['layer', 'context', 'domain']);
});
