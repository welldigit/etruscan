<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Payloads\ReferenceEvidence;
use WellDigit\Etruscan\Services\CodebaseScanner;

beforeEach(function () {
    $this->fixtureDirectory = sys_get_temp_dir().'/etruscan-evidence-src-'.uniqid();
    File::ensureDirectoryExists($this->fixtureDirectory);
});

afterEach(function () {
    File::deleteDirectory($this->fixtureDirectory);
});

test('usages belong to their class and never leak from imports, neighbours or anonymous bodies', function () {
    File::put($this->fixtureDirectory.'/Several.php', <<<'SOURCE'
        <?php
        namespace Discovery;
        use External\Unused;
        use External\Actual as Renamed;
        use function External\SomeFunction;
        use const External\SOME_CONST;
        class First {
            public function run(): Renamed { return new Renamed; }
            public function nested(): object { return new class { public function run(): Hidden {} }; }
            public function functions(): void { SomeFunction(); echo SOME_CONST; }
        }
        class Second {
            public function run(): Separate { return new Separate; }
        }
        SOURCE);

    $classes = app(CodebaseScanner::class)([$this->fixtureDirectory]);
    expect($classes)->toHaveCount(2)
        ->and($classes[0]->references)->toBe(['External\Actual'])
        ->and($classes[1]->references)->toBe(['Discovery\Separate'])
        ->and($classes[0]->evidence[0]->line)->toBe(8)
        ->and($classes[0]->evidence[0]->kind)->toBe('type')
        ->and($classes[0]->evidence[1]->kind)->toBe('new');
});

test('class evidence distinguishes inheritance, traits, attributes and static usage', function () {
    File::put($this->fixtureDirectory.'/Kinds.php', <<<'SOURCE'
        <?php
        namespace Discovery;
        #[Marker]
        class Example extends Base implements Contract {
            use Shared;
            public function run(Input|Alternative $value): ?Output {
                Utility::run();
                $name = Value::class;
                $matches = $value instanceof Input;
                parent::run();
                return null;
            }
        }
        SOURCE);

    $class = app(CodebaseScanner::class)([$this->fixtureDirectory])[0];
    $kinds = [];
    foreach ($class->evidence as $evidence) {
        $kinds[$evidence->target][] = $evidence->kind;
    }

    expect($kinds['Discovery\Base'])->toBe(['extends', 'static-call'])
        ->and($kinds['Discovery\Contract'])->toBe(['implements'])
        ->and($kinds['Discovery\Marker'])->toBe(['attribute'])
        ->and($kinds['Discovery\Shared'])->toBe(['trait'])
        ->and($kinds['Discovery\Value'])->toBe(['class-constant'])
        ->and($kinds['Discovery\Input'])->toBe(['type', 'instanceof']);
});

arch('architecture: discovery services keep strict types and avoid debug statements')
    ->expect([
        CodebaseScanner::class,
        ReferenceEvidence::class,
    ])
    ->toUseStrictTypes()
    ->toBeFinal()
    ->not->toUse(['dd', 'dump', 'var_dump']);
