<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Internal\ClosureSourceResolver;
use LogicException;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Scalar\Int_;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('rejects a reflection that has no source location before attempting to read a file', function (): void {
    $reflection = new ReflectionFunction(strlen(...));
    expect($reflection->getFileName())->toBeFalse()
        ->and(fn (): array => (new ClosureSourceResolver())->resolve($reflection))
        ->toThrow(ExportException::class, 'Closure source location is unavailable');
});

it('reports a source disappearing before resolution without leaking a PHP warning', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-source-read-race-',
        "<?php\ndeclare(strict_types=1);\nreturn static fn (): int => 42;",
    );
    $reflection = new ReflectionFunction(requireClosureFile($path));
    $resolver = new ClosureSourceResolver();
    // The normal path verifies the file before calling the resolver. Delete
    // after obtaining valid reflection to exercise the independent read error.
    unlink($path);
    $error = null;

    try {
        $resolver->resolve($reflection);
    } catch (ExportException $caught) {
        $error = $caught;
    }

    if (!$error instanceof ExportException) {
        throw new LogicException('Expected a source read exception.');
    }

    expect($error->getMessage())->toContain('Cannot read closure source file')
        ->and($error->context)->toBe(['filename' => $path])
        ->and($error->getFile())->toBe($path)
        ->and($error->getLine())->toBe(3)
        ->and($error->getPrevious())->toBeNull();
});

it('returns independent syntax trees so callers cannot change the cached source snapshot', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-source-snapshot-copy-',
        '<?php declare(strict_types=1); return static fn (): int => 42;',
    );
    $resolver = new ClosureSourceResolver();

    try {
        $reflection = new ReflectionFunction(requireClosureFile($path));
        [$first, $strict] = $resolver->resolve($reflection);
        if (!$first instanceof ArrowFunction || !$first->expr instanceof Int_) {
            throw new LogicException('Expected the literal arrow expression.');
        }

        expect($strict)->toBeTrue()
            ->and($first->expr->value)->toBe(42);

        // A caller is allowed to transform the resolved expression. The
        // original snapshot must remain intact on subsequent resolution.
        $first->expr->value = 999;
        [$second, $secondStrict] = $resolver->resolve($reflection);
        if (!$second instanceof ArrowFunction || !$second->expr instanceof Int_) {
            throw new LogicException('Expected the literal arrow expression.');
        }

        expect($secondStrict)->toBeTrue()
            ->and($second->expr->value)->toBe(42)
            ->and($second === $first)->toBeFalse()
            ->and($second->expr === $first->expr)->toBeFalse();
    } finally {
        unlink($path);
    }
});
