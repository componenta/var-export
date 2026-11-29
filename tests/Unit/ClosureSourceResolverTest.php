<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Internal\ClosureSourceResolver;
use LogicException;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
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


it('detaches the resolved tree from its cached lexical owners and original nodes', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-source-detached-tree-',
        '<?php declare(strict_types=1); return static fn (): array => [42, static fn (): int => 43];',
    );
    $resolver = new ClosureSourceResolver();

    try {
        $reflection = new ReflectionFunction(requireClosureFile($path));
        [$first] = $resolver->resolve($reflection);
        $nodes = (new NodeFinder())->find([$first], static fn (\PhpParser\Node $node): bool => true);

        // Cloning the structural children alone is insufficient: attributes
        // must not expose the original cached parent or original node.
        foreach ($nodes as $node) {
            expect($node->hasAttribute('parent'))->toBeFalse()
                ->and($node->hasAttribute('origNode'))->toBeFalse();
        }

        foreach ((new NodeFinder())->findInstanceOf([$first], Int_::class) as $literal) {
            $literal->value = 999;
        }

        [$second] = $resolver->resolve($reflection);
        $values = array_map(
            static fn (Int_ $literal): int => $literal->value,
            (new NodeFinder())->findInstanceOf([$second], Int_::class),
        );
        expect(array_values($values))->toBe([42, 43]);
    } finally {
        unlink($path);
    }
});

it('keeps mutable namespace fallback metadata independent between resolutions', function (): void {
    $namespace = 'ComponentaDetached' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-source-detached-name-',
        '<?php declare(strict_types=1); namespace ' . $namespace . '; return static fn (): int => strlen("abc");',
    );
    $resolver = new ClosureSourceResolver();

    try {
        $original = requireClosureFile($path);
        $reflection = new ReflectionFunction($original);
        [$first] = $resolver->resolve($reflection);
        if (!$first instanceof ArrowFunction || !$first->expr instanceof FuncCall || !$first->expr->name instanceof Name) {
            throw new LogicException('Expected the namespace fallback call.');
        }

        $qualified = $first->expr->name->getAttribute('namespacedName');
        if (!$qualified instanceof Name) {
            throw new LogicException('Expected the namespace fallback metadata.');
        }
        expect($qualified->toString())->toBe($namespace . '\\strlen');

        $qualified->name = $namespace . '\\changed';
        $first->expr->name->name = 'changed';
        [$second] = $resolver->resolve($reflection);
        if (!$second instanceof ArrowFunction || !$second->expr instanceof FuncCall || !$second->expr->name instanceof Name) {
            throw new LogicException('Expected the original namespace fallback call.');
        }

        $secondQualified = $second->expr->name->getAttribute('namespacedName');
        if (!$secondQualified instanceof Name) {
            throw new LogicException('Expected independent namespace fallback metadata.');
        }

        expect($secondQualified === $qualified)->toBeFalse()
            ->and($secondQualified->toString())->toBe($namespace . '\\strlen')
            ->and($second->expr->name->toString())->toBe('strlen')
            ->and($original())->toBe(3);
    } finally {
        unlink($path);
    }
});
