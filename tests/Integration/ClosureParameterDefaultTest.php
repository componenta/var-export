<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\SignatureScopeChild;
use Componenta\VarExport\VarExport;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('preserves integer literal defaults that PHP promotes according to the parameter type', function (string $type, mixed $expected): void {
    $path = createTemporaryPhpFile(
        'componenta-default-promotion-',
        '<?php declare(strict_types=1); return static fn (' . $type . ' $value = 1): ' . $type . ' => $value;',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($original())->toBe($expected)
            ->and($restored())->toBe($expected)
            ->and((new ReflectionFunction($restored))->getParameters()[0]->getDefaultValue())
            ->toBe($expected);
    } finally {
        unlink($path);
    }
})->with([
    'float' => ['float', 1.0],
    'nullable float' => ['?float', 1.0],
    'float and string' => ['float|string', 1.0],
    'float and int' => ['float|int', 1],
    'integer and string without float' => ['int|string', 1],
    'integer and object without float' => ['object|int', 1],
    'mixed-case builtin' => ['FLoAt', 1.0],
    'intersection or float' => ['(\Countable&\Iterator)|float', 1.0],
    'intersection or float or int' => ['(\Countable&\Iterator)|float|int', 1],
    'intersection or int without float' => ['(\Countable&\Iterator)|int', 1],
    'mixed' => ['mixed', 1],
    'int' => ['int', 1],
]);

it('rejects a changed integer literal in a float default', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-changed-float-default-',
        '<?php declare(strict_types=1); return static fn (float $value = 1): float => $value;',
    );

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, '<?php declare(strict_types=1); return static fn (float $value = 2): float => $value;');

        expect(fn (): string => VarExport::withDefaults()->export($original))
            ->toThrow(ExportException::class, 'no longer matches');
    } finally {
        unlink($path);
    }
});

it('rejects a change from an integer to a float default when the parameter accepts either', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-changed-default-type-',
        '<?php declare(strict_types=1); return static fn (int|float $value = 1): int|float => $value;',
    );

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, '<?php declare(strict_types=1); return static fn (int|float $value = 1.0): int|float => $value;');

        expect(fn (): string => VarExport::withDefaults()->export($original))
            ->toThrow(ExportException::class, 'no longer matches');
    } finally {
        unlink($path);
    }
});

it('preserves lexical self and parent class constant defaults', function (): void {
    $original = SignatureScopeChild::scopedDefaults();
    $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
    $parameters = (new ReflectionFunction($restored))->getParameters();

    expect($restored())->toBe([42, 41])
        ->and($restored())->toBe($original())
        ->and($parameters[0]->getDefaultValueConstantName())->toBe('self::DEFAULT_VALUE')
        ->and($parameters[1]->getDefaultValueConstantName())->toBe('parent::DEFAULT_VALUE');
});

it('preserves the distinction between overflowing float literals and named constant defaults', function (
    string $default,
    float $expected,
    bool $constant,
): void {
    $path = createTemporaryPhpFile(
        'componenta-overflow-default-',
        '<?php declare(strict_types=1); return static fn (float $value = ' . $default . '): float => $value;',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $native = (new ReflectionFunction($original))->getParameters()[0];
        $actual = (new ReflectionFunction($restored))->getParameters()[0];

        expect($native->isDefaultValueConstant())->toBe($constant)
            ->and($actual->isDefaultValueConstant())->toBe($constant)
            ->and($actual->getDefaultValueConstantName())->toBe($native->getDefaultValueConstantName())
            ->and($actual->getDefaultValue())->toBe($expected)
            ->and($restored())->toBe($expected)
            ->and($original())->toBe($expected);
    } finally {
        unlink($path);
    }
})->with([
    'positive overflow literal' => ['1e999', INF, false],
    'negative overflow literal' => ['-1e999', -INF, false],
    'named positive infinity' => ['\INF', INF, true],
]);

it('rejects stale source changing an overflowing literal default into a named constant or vice versa', function (
    string $before,
    string $after,
): void {
    $prefix = '<?php declare(strict_types=1); return static fn (float $value = ';
    $suffix = '): float => $value;';
    $path = createTemporaryPhpFile('componenta-overflow-default-stale-', $prefix . $before . $suffix);

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, $prefix . $after . $suffix);

        $current = requireClosureFile($path);
        expect($original())->toBe(INF)
            ->and($current())->toBe(INF)
            ->and((new ReflectionFunction($original))->getParameters()[0]->isDefaultValueConstant())
            ->not->toBe((new ReflectionFunction($current))->getParameters()[0]->isDefaultValueConstant())
            ->and(fn (): string => VarExport::withDefaults()->export($original))
            ->toThrow(ExportException::class);
    } finally {
        unlink($path);
    }
})->with([
    'literal to constant' => ['1e999', '\INF'],
    'constant to literal' => ['\INF', '1e999'],
]);
