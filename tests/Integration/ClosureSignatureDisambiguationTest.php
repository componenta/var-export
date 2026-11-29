<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Attribute;
use Closure;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use LogicException;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_PARAMETER)]
final readonly class SignatureTestOptions
{
    public function __construct(public int $first = 0, public int $second = 0)
    {
    }
}

it('distinguishes static and unbound nonstatic closures sharing a source line', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-static-signature-',
        '<?php declare(strict_types=1); return [static fn (): int => 11, fn (): int => 22];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        $first = evaluateClosureExpression($exporter->export($closures[0]));
        $second = evaluateClosureExpression($exporter->export($closures[1]));

        expect($first())->toBe(11)
            ->and($second())->toBe(22)
            ->and((new ReflectionFunction($first))->isStatic())->toBeTrue()
            ->and((new ReflectionFunction($second))->isStatic())->toBeFalse();
    } finally {
        unlink($path);
    }
});

it('preserves return by-reference behavior while disambiguating identical parameter lists', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-return-reference-signature-',
        '<?php declare(strict_types=1); return ['
        . 'static function &(int &$value): int { return $value; }, '
        . 'static function (int &$value): int { return $value + 1; }];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        $first = evaluateClosureExpression($exporter->export($closures[0]));
        $second = evaluateClosureExpression($exporter->export($closures[1]));
        $value = 10;
        $alias = &$first($value);
        $alias = 42;

        expect($value)->toBe(42)
            ->and($second($value))->toBe(43)
            ->and((new ReflectionFunction($first))->returnsReference())->toBeTrue()
            ->and((new ReflectionFunction($second))->returnsReference())->toBeFalse();
    } finally {
        unlink($path);
    }
});

it('selects the correct same-line closure based on attribute argument count names and order', function (
    string $first,
    string $second,
    array $firstArguments,
    array $secondArguments,
    bool $parameter,
): void {
    $attribute = '\\' . SignatureTestOptions::class;
    $expression = static fn (string $arguments, int $result): string => $parameter
        ? 'static fn (#[' . $attribute . $arguments . '] int $value = 0): int => ' . $result
        : '#[' . $attribute . $arguments . '] static fn (int $value = 0): int => ' . $result;
    $path = createTemporaryPhpFile(
        'componenta-attribute-signatures-',
        '<?php declare(strict_types=1); return [' . $expression($first, 11) . ', ' . $expression($second, 22) . '];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        foreach ([$firstArguments, $secondArguments] as $index => $expected) {
            $original = $closures[$index];
            if (!$original instanceof Closure) {
                throw new LogicException('Expected a closure.');
            }

            $restored = evaluateClosureExpression($exporter->export($original));
            $reflection = new ReflectionFunction($restored);
            $attributes = $parameter
                ? $reflection->getParameters()[0]->getAttributes(SignatureTestOptions::class)
                : $reflection->getAttributes(SignatureTestOptions::class);

            expect($restored())->toBe($index === 0 ? 11 : 22)
                ->and($attributes)->toHaveCount(1)
                ->and($attributes[0]->getArguments())->toBe($expected);
        }
    } finally {
        unlink($path);
    }
})->with([
    'none and positional' => ['', '(1)', [], [1]],
    'one and two positional' => ['(1)', '(1, 2)', [1], [1, 2]],
    'positional and named' => ['(1)', '(first: 1)', [1], ['first' => 1]],
    'different named arguments' => ['(first: 1)', '(second: 1)', ['first' => 1], ['second' => 1]],
    'different order' => [
        '(first: 1, second: 2)',
        '(second: 2, first: 1)',
        ['first' => 1, 'second' => 2],
        ['second' => 2, 'first' => 1],
    ],
])->with([false, true]);

it('rejects a source default that no longer names the same constant', function (string $replacement): void {
    $path = createTemporaryPhpFile(
        'componenta-constant-default-signature-',
        '<?php declare(strict_types=1); return static fn (int $value = \PHP_INT_MAX): int => $value;',
    );

    try {
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        expect(evaluateClosureExpression($exporter->export($original))())->toBe(PHP_INT_MAX);

        overwriteFile(
            $path,
            '<?php declare(strict_types=1); return static fn (int $value = ' . $replacement . '): int => $value;',
        );

        expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'no longer matches');
    } finally {
        unlink($path);
    }
})->with([
    'different constant' => ['\PHP_INT_MIN'],
    'same literal value' => [(string) PHP_INT_MAX],
]);
