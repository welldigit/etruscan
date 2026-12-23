<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Services\CodebaseScanner;
use WellDigit\Etruscan\Services\KindResolver;
use WellDigit\Etruscan\Services\VendorAncestry;
use WellDigit\Etruscan\Utilities\FqcnPattern;

function kindFixture(string $directory): void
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

/**
 * @param  list<ScannedClass>  $scanned
 * @return array<string, ScannedClass>
 */
function classesByFqcn(array $scanned): array
{
    $byFqcn = [];

    foreach ($scanned as $class) {
        $byFqcn[$class->fqcn] = $class;
    }

    return $byFqcn;
}

beforeEach(function () {
    $this->fixtureDirectory = sys_get_temp_dir().'/etruscan-kinds-'.uniqid();

    kindFixture($this->fixtureDirectory);

    config()->set('etruscan.scanned_folders', [$this->fixtureDirectory]);
});

afterEach(function () {
    File::deleteDirectory($this->fixtureDirectory);
});

test('every class is given a kind resolved from its lineage, namespace and name', function () {
    $byFqcn = classesByFqcn(app(CodebaseScanner::class)([$this->fixtureDirectory]));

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

    $byFqcn = classesByFqcn(app(CodebaseScanner::class)([$this->fixtureDirectory]));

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
    File::put($vendor.'/Middle.php', "<?php\nnamespace Acme;\n// Loading this would fatal: the parent does not exist.\nabstract class Middle extends \\Missing\\Nowhere implements \\Illuminate\\Database\\Eloquent\\Scope {}\n");
    File::put($vendor.'/Marker.php', "<?php\nnamespace Acme;\ninterface Marker extends Deeper {}\n");
    File::put($vendor.'/Broken.php', '<?php this is not php');

    $files = ['Acme\Base' => 'Base.php', 'Acme\Middle' => 'Middle.php', 'Acme\Marker' => 'Marker.php', 'Acme\Broken' => 'Broken.php'];
    $ancestry = new VendorAncestry(static fn (string $fqcn): ?string => isset($files[$fqcn]) ? $vendor.'/'.$files[$fqcn] : null);

    expect(array_keys($ancestry->of('Acme\Base')))->toEqualCanonicalizing([
        'acme\middle', 'acme\marker', 'acme\helps', 'missing\nowhere', 'illuminate\database\eloquent\scope', 'acme\deeper',
    ])->and($ancestry->of('Acme\Broken'))->toBe([])
        ->and($ancestry->of('Acme\Unknown'))->toBe([])
        ->and(class_exists('Acme\Middle', false))->toBeFalse();

    $scanned = new ScannedClass('Fixture\App\Queue\Worker', [], '/x.php', extendsFqcn: 'Acme\Base');
    $kinds = new KindResolver($ancestry)([$scanned]);

    expect($kinds['fixture\app\queue\worker'])->toBe('scope');

    File::deleteDirectory($vendor);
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
