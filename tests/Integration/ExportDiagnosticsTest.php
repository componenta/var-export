<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\ArrayExporter;
use Componenta\VarExport\ClosureExporter;
use Componenta\VarExport\EnumExporter;
use Componenta\VarExport\ScalarExporter;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Exception\UnsupportedValueException;
use Componenta\VarExport\Tests\Double\CallbackExporter;
use Componenta\VarExport\Tests\Fixture\BoundClosureFactory;
use Componenta\VarExport\Tests\Fixture\LateStaticScopeBase;
use Componenta\VarExport\Tests\Fixture\LateStaticScopeChild;
use Componenta\VarExport\VarExport;
use LogicException;
use PhpParser\Error as ParserError;
use ReflectionFunction;
use stdClass;

use function Componenta\VarExport\Tests\Fixture\closedResourceCaptureClosure;
use function Componenta\VarExport\Tests\Fixture\nestedClosureCapture;
use function Componenta\VarExport\Tests\Fixture\resourceCaptureClosure;
use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

/** @param Closure(): mixed $export */
function captureExportDiagnostic(Closure $export): ExportException
{
    try {
        $export();
    } catch (ExportException $error) {
        return $error;
    }

    throw new LogicException('Expected the export operation to fail.');
}

it('identifies an unbound composite exporter in its diagnostic context', function (string $exporterClass): void {
    $error = captureExportDiagnostic(static fn () => match ($exporterClass) {
        ArrayExporter::class => new ArrayExporter()->export([]),
        ClosureExporter::class => new ClosureExporter()->export(static fn (): int => 42),
        default => throw new LogicException('Unknown exporter.'),
    });

    expect($error->context)->toBe(['exporter' => $exporterClass]);
})->with([ArrayExporter::class, ClosureExporter::class]);

it('reports the full path and preserves the source array after an append-index error', function (): void {
    $array = ['keep', 'remove'];
    unset($array[1]);
    $value = ['nested' => [7 => $array]];

    $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($value));
    expect($error->context)->toBe(['path' => ['nested', 7]])
        ->and($error->getMessage())->toContain('$array[\'nested\'][7]');

    $array[] = 'next';
    expect($array)->toBe([0 => 'keep', 2 => 'next']);
});

it('reports the full path and preserves the original array pointer', function (): void {
    $array = ['first' => 1, 'second' => 2];
    next($array);
    $value = ['nested' => $array];

    $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($value));
    expect($error->context)->toBe(['path' => ['nested']])
        ->and($error->getMessage())->toContain('$array[\'nested\']')
        ->and(key($array))->toBe('second')
        ->and(current($array))->toBe(2);
});

it('reports the exact array nesting limit and path', function (): void {
    $value = [];
    for ($depth = 0; $depth < 256; ++$depth) {
        $value = ['child' => $value];
    }

    $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($value));

    expect($error->context)->toBe([
        'path' => array_fill(0, 256, 'child'),
        'max_depth' => 256,
    ]);
});

it('reports the type of unsupported objects and resources', function (): void {
    $exporter = VarExport::withDefaults();
    $error = captureExportDiagnostic(static fn () => $exporter->export(new stdClass()));
    expect($error)->toBeInstanceOf(UnsupportedValueException::class)
        ->and($error->context)->toBe(['type' => stdClass::class]);

    $stream = fopen('php://memory', 'rb');
    if ($stream === false) {
        throw new LogicException('Unable to open the test stream.');
    }

    try {
        $error = captureExportDiagnostic(static fn () => $exporter->export($stream));
        expect($error)->toBeInstanceOf(UnsupportedValueException::class)
            ->and($error->context)->toBe(['type' => 'resource (stream)']);
    } finally {
        fclose($stream);
    }
});

it('reports the original class scope and called class when late static binding is incompatible', function (): void {
    $closure = LateStaticScopeChild::make();
    $reflection = new ReflectionFunction($closure);
    $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

    expect($error->context)->toBe([
        'scope' => LateStaticScopeBase::class,
        'called_class' => LateStaticScopeChild::class,
    ])
        ->and($error->getFile())->toBe($reflection->getFileName())
        ->and($error->getLine())->toBe($reflection->getStartLine());
});

it('reports the unsupported captured value type variable path and original source position', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-capture-diagnostic-',
        <<<'PHP'
<?php
declare(strict_types=1);
$captured = ['nested' => [5 => new \stdClass()]];
return static fn (): array => $captured;
PHP,
    );

    try {
        $closure = requireClosureFile($path);
        $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

        expect($error->context)->toBe([
            'variable' => 'captured',
            'type' => 'object (stdClass)',
            'path' => ['nested', 5],
        ])
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(4);
    } finally {
        unlink($path);
    }
});

it('reports the precise captured value depth boundary', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-capture-depth-diagnostic-',
        <<<'PHP'
<?php
declare(strict_types=1);
$captured = 42;
for ($depth = 0; $depth < 64; ++$depth) {
    $captured = ['child' => $captured];
}
return static fn (): mixed => $captured;
PHP,
    );

    try {
        $closure = requireClosureFile($path);
        $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

        expect($error->context)->toBe([
            'variable' => 'captured',
            'max_depth' => 64,
            'depth' => 65,
            'path' => array_fill(0, 64, 'child'),
        ])
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(7);
    } finally {
        unlink($path);
    }
});

it('reports the source line of a by-reference capture in a multiline closure', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-reference-diagnostic-',
        <<<'PHP'
<?php
declare(strict_types=1);
$value = 42;
return static function () use (
    &$value
): int {
    return $value;
};
PHP,
    );

    try {
        $closure = requireClosureFile($path);
        $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

        expect($error->context)->toBe(['reason' => 'captures by reference cannot be frozen'])
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(5);
    } finally {
        unlink($path);
    }
});

it('reports static local names without executing the closure', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-static-local-diagnostic-',
        <<<'PHP'
<?php
declare(strict_types=1);
return static function (): int {
    static $first = 1, $second = 2;
    return $first + $second;
};
PHP,
    );

    try {
        $closure = requireClosureFile($path);
        $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

        expect($error->context)->toBe(['variables' => ['first', 'second']])
            ->and($error->getMessage())->toContain('$first, $second')
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(3);
    } finally {
        unlink($path);
    }
});

it('identifies the named callable instead of reporting a generic source failure', function (): void {
    $closure = strlen(...);
    $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

    expect($error->context)->toBe(['callable' => 'strlen'])
        ->and($error->getMessage())->toContain('strlen');
});

it('identifies a closure bound to an object by its reflected name and source location', function (): void {
    $closure = (new BoundClosureFactory())->make();
    $reflection = new ReflectionFunction($closure);
    $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

    expect($error->context)->toBe(['closure' => $reflection->getName()])
        ->and($error->getFile())->toBe($reflection->getFileName())
        ->and($error->getLine())->toBe($reflection->getStartLine());
});

it('reports the missing source filename instead of an unknown source', function (): void {
    $path = createTemporaryPhpFile('componenta-missing-provider-diagnostic-', '<?php return static fn (): int => 42;');
    $closure = requireClosureFile($path);
    unlink($path);

    $error = captureExportDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

    expect($error->context)->toBe(['filename' => $path])
        ->and($error->getMessage())->toContain($path)
        ->and($error->getFile())->toBe($path)
        ->and($error->getLine())->toBe(1)
        ->and($error->getPrevious())->toBeNull();
});

it('distinguishes captured closures open streams and closed resources in diagnostics', function (): void {
    $exporter = VarExport::withDefaults();
    [$open, $stream] = resourceCaptureClosure();

    try {
        $cases = [
            [nestedClosureCapture(), 'nested', 'nested Closure'],
            [$open, 'resource', 'resource (stream)'],
            [closedResourceCaptureClosure(), 'resource', 'resource (closed)'],
        ];
        foreach ($cases as [$closure, $name, $type]) {
            $reflection = new ReflectionFunction($closure);
            $error = captureExportDiagnostic(static fn () => $exporter->export($closure));

            expect($error->context)->toBe(['variable' => $name, 'type' => $type, 'path' => []])
                ->and($error->getFile())->toBe($reflection->getFileName())
                ->and($error->getLine())->toBe($reflection->getStartLine());
        }

        // Rejecting an open resource must not consume or close it.
        expect(is_resource($stream))->toBeTrue()
            ->and(ftell($stream))->toBe(0)
            ->and($exporter->export(42))->toBe('42');
    } finally {
        fclose($stream);
    }
});

it('reports invalid capture expressions with a source location and only a real parser cause', function (
    string $expression,
    bool $hasParserCause,
): void {
    $path = createTemporaryPhpFile(
        'componenta-invalid-capture-diagnostic-',
        "<?php\ndeclare(strict_types=1);\n\$captured = 'value';\nreturn static fn (): string => \$captured;",
    );
    $custom = new CallbackExporter(
        static fn (mixed $value): ?string => $value === 'value' ? $expression : null,
    );
    $exporter = new VarExport($custom, new ScalarExporter(), new ArrayExporter(), new EnumExporter(), new ClosureExporter());

    try {
        $closure = requireClosureFile($path);
        $error = captureExportDiagnostic(static fn () => $exporter->export($closure));

        expect($error->context)->toBe(['variable' => 'captured'])
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(4)
            ->and($error->getMessage())->toContain('$captured');

        if ($hasParserCause) {
            expect($error->getPrevious())->toBeInstanceOf(ParserError::class);
        } else {
            expect($error->getPrevious())->toBeNull();
        }
    } finally {
        unlink($path);
    }
})->with([
    'invalid PHP syntax' => ['not valid ???', true],
    'empty expression' => ['', false],
    'additional statement' => ['"value"; 42', false],
]);
