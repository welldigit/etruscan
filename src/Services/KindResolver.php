<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Console\Command;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Auth\User as AuthUser;
use Illuminate\Foundation\Bus\Dispatchable as BusDispatchable;
use Illuminate\Foundation\Events\Dispatchable as EventDispatchable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Routing\Controller;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Component as ViewComponent;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\Tool;
use WellDigit\Etruscan\Payloads\ScannedClass;
use WellDigit\Etruscan\Utilities\FqcnPattern;

/**
 * Says what each scanned class is in its framework — model, controller, job —
 * from facts the scan already holds: the parent chain, implemented interfaces,
 * used traits, the namespace and the class name. No class is loaded.
 *
 * Ancestry is followed through scanned classes, so an app's own abstract
 * base controller still leads to the framework's, and on through vendor
 * classes, whose source files are parsed (not loaded), so App\Models\User
 * reaches Model through Illuminate\Foundation\Auth\User. A manifest's
 * `kinds` map is consulted first, so a project can teach it base classes of
 * its own, or whole namespaces with a class glob such as `**\Queries\*`.
 */
#[\EtruscanNode('kind-resolver')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('inventory')]
final readonly class KindResolver
{
    /**
     * Framework types, most specific first: a FormRequest is also a Request,
     * and a Livewire component is not a Blade one.
     *
     * @var array<string, string>
     */
    public const array FRAMEWORK_TYPES = [
        FormRequest::class => 'form-request',
        EloquentCollection::class => 'collection',
        AuthUser::class => 'model',
        JsonResource::class => 'resource',
        Factory::class => 'factory',
        Model::class => 'model',
        Seeder::class => 'seeder',
        Command::class => 'command',
        ServiceProvider::class => 'provider',
        Mailable::class => 'mailable',
        Notification::class => 'notification',
        'Livewire\Component' => 'livewire',
        ViewComponent::class => 'view-component',
        Controller::class => 'controller',
        ValidationRule::class => 'validation-rule',
        CastsAttributes::class => 'cast',
        Scope::class => 'scope',
        EventDispatchable::class => 'event',
        BusDispatchable::class => 'job',
        'Spatie\LaravelData\Data' => 'data',
        Tool::class => 'mcp-tool',
        Resource::class => 'mcp-resource',
        Prompt::class => 'mcp-prompt',
        Server::class => 'mcp-server',
        'Laravel\Ai\Contracts\Agent' => 'ai-agent',
        'Throwable' => 'exception',
        'Exception' => 'exception',
        'Error' => 'exception',
    ];

    /**
     * Namespace segments and class-name suffixes, consulted when no type in
     * the ancestry decides. Laravel's own conventions, nothing project-specific.
     *
     * @var list<array{segment: string|null, suffix: string|null, kind: string}>
     */
    private const array CONVENTIONS = [
        ['segment' => 'Http\Controllers', 'suffix' => 'Controller', 'kind' => 'controller'],
        ['segment' => 'Http\Middleware', 'suffix' => null, 'kind' => 'middleware'],
        ['segment' => 'Policies', 'suffix' => 'Policy', 'kind' => 'policy'],
        ['segment' => 'Observers', 'suffix' => 'Observer', 'kind' => 'observer'],
        ['segment' => 'Listeners', 'suffix' => 'Listener', 'kind' => 'listener'],
        ['segment' => 'Events', 'suffix' => null, 'kind' => 'event'],
        ['segment' => 'Jobs', 'suffix' => 'Job', 'kind' => 'job'],
        ['segment' => 'Actions', 'suffix' => 'Action', 'kind' => 'action'],
        ['segment' => null, 'suffix' => 'Exception', 'kind' => 'exception'],
    ];

    public function __construct(private VendorAncestry $vendorAncestry = new VendorAncestry) {}

    /**
     * @param  list<ScannedClass>  $scannedClasses
     * @param  array<string, string>  $extraTypes  Manifest `kinds`: type FQCN, or a class glob containing `*`, => kind; checked before the defaults.
     * @return array<string, string> Lower-cased FQCN => kind.
     */
    public function __invoke(array $scannedClasses, array $extraTypes = []): array
    {
        $byFqcn = [];

        foreach ($scannedClasses as $scannedClass) {
            $byFqcn[strtolower($scannedClass->fqcn)] = $scannedClass;
        }

        $types = [];
        $patterns = [];

        foreach ($extraTypes as $type => $kind) {
            if (str_contains($type, '*')) {
                $patterns[$type] = $kind;

                continue;
            }

            $types[strtolower(ltrim($type, '\\'))] = $kind;
        }

        // The most specific glob decides, as manifest rules do.
        uksort($patterns, static fn (string $first, string $second): int => FqcnPattern::specificity($second) <=> FqcnPattern::specificity($first));

        foreach (self::FRAMEWORK_TYPES as $type => $kind) {
            $types[strtolower($type)] ??= $kind;
        }

        $kinds = [];

        foreach ($scannedClasses as $scannedClass) {
            $kinds[strtolower($scannedClass->fqcn)] = $this->resolve($scannedClass, $byFqcn, $types, $patterns);
        }

        return $kinds;
    }

    /**
     * @param  array<string, ScannedClass>  $byFqcn
     * @param  array<string, string>  $types
     * @param  array<string, string>  $patterns  Manifest class globs => kind, most specific first.
     */
    private function resolve(ScannedClass $scannedClass, array $byFqcn, array $types, array $patterns): string
    {
        if ($scannedClass->declaration !== 'class') {
            return $scannedClass->declaration;
        }

        foreach ($patterns as $pattern => $kind) {
            if (FqcnPattern::matches($pattern, $scannedClass->fqcn)) {
                return $kind;
            }
        }

        $lineage = $this->lineage($scannedClass, $byFqcn);

        foreach ($types as $type => $kind) {
            if (isset($lineage[$type])) {
                return $kind;
            }
        }

        $namespace = $this->namespaceOf($scannedClass->fqcn);
        $shortName = $this->shortNameOf($scannedClass->fqcn);

        foreach (self::CONVENTIONS as $convention) {
            if ($convention['segment'] !== null && str_contains('\\'.$namespace.'\\', '\\'.$convention['segment'].'\\')) {
                return $convention['kind'];
            }

            if ($convention['suffix'] !== null && $shortName !== $convention['suffix'] && str_ends_with($shortName, $convention['suffix'])) {
                return $convention['kind'];
            }
        }

        return 'class';
    }

    /**
     * Every parent, interface and trait reachable from the class, following
     * scanned parents upward and then, from the first class outside the scan,
     * the vendor ancestry of every type collected.
     *
     * @param  array<string, ScannedClass>  $byFqcn
     * @return array<string, true> Lower-cased FQCNs.
     */
    private function lineage(ScannedClass $scannedClass, array $byFqcn): array
    {
        $lineage = [];
        $current = $scannedClass;
        $visited = [];

        while ($current !== null && ! isset($visited[strtolower($current->fqcn)])) {
            $visited[strtolower($current->fqcn)] = true;

            foreach ($current->evidence as $evidence) {
                if (in_array($evidence->kind, ['extends', 'implements', 'trait'], true)) {
                    $lineage[strtolower(ltrim($evidence->target, '\\'))] = true;
                }
            }

            if ($current->extendsFqcn === null) {
                break;
            }

            $parent = strtolower(ltrim($current->extendsFqcn, '\\'));
            $lineage[$parent] = true;
            $current = $byFqcn[$parent] ?? null;
        }

        foreach (array_keys($lineage) as $type) {
            if (! isset($byFqcn[$type])) {
                $lineage += $this->vendorAncestry->of($type);
            }
        }

        return $lineage;
    }

    private function namespaceOf(string $fqcn): string
    {
        $position = strrpos($fqcn, '\\');

        return $position === false ? '' : substr($fqcn, 0, $position);
    }

    private function shortNameOf(string $fqcn): string
    {
        $position = strrpos($fqcn, '\\');

        return $position === false ? $fqcn : substr($fqcn, $position + 1);
    }
}
