<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use LogicException;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('preserves a runtime callable supplied through a capture or parameter', function (string $source, array $arguments): void {
    $path = createTemporaryPhpFile('componenta-dynamic-call-', '<?php declare(strict_types=1); ' . $source);

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($original(...$arguments))->toBe(3)
            ->and($restored(...$arguments))->toBe(3);
    } finally {
        unlink($path);
    }
})->with([
    'captured callable name' => ['$callable = "strlen"; return static fn (string $value): int => $callable($value);', ['abc']],
    'parameter callable' => ['return static fn (callable $callable, string $value): int => $callable($value);', [strlen(...), 'abc']],
]);

it('can return first-class constant and defined callables without treating the placeholder as a literal argument', function (
    string $function,
    mixed $expected,
): void {
    $path = createTemporaryPhpFile(
        'componenta-first-class-constant-',
        '<?php declare(strict_types=1); return static fn (): \Closure => \\' . $function . '(...);',
    );

    try {
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export(requireClosureFile($path)));
        $callable = $restored();
        if (!$callable instanceof Closure) {
            throw new LogicException('Expected a callable closure.');
        }

        expect($callable('PHP_VERSION_ID'))->toBe($expected);
    } finally {
        unlink($path);
    }
})->with([
    'constant' => ['constant', PHP_VERSION_ID],
    'defined' => ['defined', true],
]);

it('reports a nested named class declaration at its own source line without executing the closure', function (): void {
    $name = 'ComponentaNestedDeclaration' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-nested-class-',
        "<?php\ndeclare(strict_types=1);\nreturn static function (): void {\n    class " . $name . " {}\n};",
    );

    try {
        $closure = requireClosureFile($path);
        $caught = null;
        try {
            VarExport::withDefaults()->export($closure);
        } catch (ExportException $error) {
            $caught = $error;
        }

        if (!$caught instanceof ExportException) {
            throw new LogicException('Expected the nested declaration to be rejected.');
        }

        expect($caught->context)->toBe([
            'reason' => 'nested named declarations depend on their source environment',
        ])
            ->and($caught->getFile())->toBe($path)
            ->and($caught->getLine())->toBe(4)
            ->and(class_exists($name, false))->toBeFalse();
    } finally {
        unlink($path);
    }
});

it('preserves bare boolean and null literals despite similarly named user constants in the namespace', function (): void {
    $namespace = 'ComponentaLiteralNames' . bin2hex(random_bytes(8));
    // PHP permits these qualified names, but the bare keywords remain
    // language literals regardless of the namespace's constant table.
    expect(define($namespace . '\\TrUe', false))->toBeTrue()
        ->and(define($namespace . '\\FaLsE', true))->toBeTrue()
        ->and(define($namespace . '\\NuLl', 42))->toBeTrue();

    $path = createTemporaryPhpFile(
        'componenta-literal-shadow-',
        '<?php declare(strict_types=1); namespace ' . $namespace
        . '; return static fn (): array => [TrUe, FaLsE, NuLl];',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        expect($original())->toBe([true, false, null])
            ->and($restored())->toBe([true, false, null]);
    } finally {
        unlink($path);
    }
});
