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

/** @return array{Closure, Closure} */
function requireSignatureClosurePair(string $path): array
{
    // A require inside Pest's bound test closure would attach its $this
    // to a nonstatic provider closure. Load in an ordinary function scope.
    $closures = require $path;
    if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
        throw new LogicException('Expected two closures.');
    }

    return [$closures[0], $closures[1]];
}

it('distinguishes static and unbound nonstatic closures sharing a source line', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-static-signature-',
        '<?php declare(strict_types=1); return [static fn (): int => 11, fn (): int => 22];',
    );

    try {
        $closures = requireSignatureClosurePair($path);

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
        $closures = requireSignatureClosurePair($path);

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
        $closures = requireSignatureClosurePair($path);

        $exporter = VarExport::withDefaults();
        foreach ([$firstArguments, $secondArguments] as $index => $expected) {
            $original = $closures[$index];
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

#[Attribute(Attribute::TARGET_FUNCTION | Attribute::TARGET_PARAMETER)]
final readonly class SignatureVariadicOptions
{
    /** @var array<array-key, int> */
    public array $options;

    public function __construct(int ...$options)
    {
        $this->options = $options;
    }
}

it('does not confuse a named attribute argument label with a user constant of the same name', function (bool $parameter): void {
    $label = 'componenta_option_' . bin2hex(random_bytes(8));
    expect(define($label, 999))->toBeTrue();

    $attribute = '#[\\' . SignatureVariadicOptions::class . '(' . $label . ': 42)]';
    $expression = $parameter
        ? 'static fn (' . $attribute . ' int $value = 7): int => $value'
        : $attribute . ' static fn (int $value = 7): int => $value';
    $path = createTemporaryPhpFile(
        'componenta-named-label-',
        '<?php declare(strict_types=1); return ' . $expression . ';',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $reflection = new ReflectionFunction($restored);
        $attributes = $parameter
            ? $reflection->getParameters()[0]->getAttributes(SignatureVariadicOptions::class)
            : $reflection->getAttributes(SignatureVariadicOptions::class);

        expect($restored())->toBe(7)
            ->and($attributes)->toHaveCount(1)
            ->and($attributes[0]->getArguments())->toBe([$label => 42])
            ->and($attributes[0]->newInstance()->options)->toBe([$label => 42]);
    } finally {
        unlink($path);
    }
})->with([false, true]);

it('distinguishes same-line closures when one declares an attribute and the other has none', function (bool $parameter): void {
    $attribute = '#[\\' . SignatureTestOptions::class . '(1)]';
    $first = $parameter
        ? 'static fn (' . $attribute . ' int $value = 0): int => 11'
        : $attribute . ' static fn (int $value = 0): int => 11';
    $path = createTemporaryPhpFile(
        'componenta-attribute-count-',
        '<?php declare(strict_types=1); return [' . $first . ', static fn (int $value = 0): int => 22];',
    );

    try {
        [$originalFirst, $originalSecond] = requireSignatureClosurePair($path);
        $exporter = VarExport::withDefaults();
        $firstClosure = evaluateClosureExpression($exporter->export($originalFirst));
        $secondClosure = evaluateClosureExpression($exporter->export($originalSecond));

        expect($firstClosure())->toBe(11)
            ->and($secondClosure())->toBe(22);

        $firstReflection = new ReflectionFunction($firstClosure);
        $secondReflection = new ReflectionFunction($secondClosure);
        $firstAttributes = $parameter
            ? $firstReflection->getParameters()[0]->getAttributes()
            : $firstReflection->getAttributes();
        $secondAttributes = $parameter
            ? $secondReflection->getParameters()[0]->getAttributes()
            : $secondReflection->getAttributes();

        expect($firstAttributes)->toHaveCount(1)
            ->and($firstAttributes[0]->getArguments())->toBe([1])
            ->and($secondAttributes)->toBe([]);
    } finally {
        unlink($path);
    }
})->with([false, true]);

it('preserves mixed-case lexical self and parent types without changing the runtime scope', function (): void {
    $suffix = bin2hex(random_bytes(8));
    $base = 'ComponentaSignatureBase' . $suffix;
    $child = 'ComponentaSignatureChild' . $suffix;
    $path = createTemporaryPhpFile(
        'componenta-case-lexical-types-',
        '<?php declare(strict_types=1); class ' . $base . ' {} class ' . $child . ' extends ' . $base
        . ' { public static function make(): \Closure {'
        . ' return static fn (SeLF $value, PaRENT $other): SeLF => $value;'
        . ' } } return ' . $child . '::make();',
    );

    try {
        $original = requireClosureFile($path);
        $reflection = new ReflectionFunction($original);
        $value = new $child();
        $other = new $base();

        expect($original($value, $other))->toBe($value)
            ->and((string) $reflection->getParameters()[0]->getType())->toBe('SeLF')
            ->and((string) $reflection->getParameters()[1]->getType())->toBe('PaRENT');

        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $restoredReflection = new ReflectionFunction($restored);
        expect($restored($value, $other))->toBe($value)
            ->and($restoredReflection->getClosureScopeClass()?->getName())->toBe($child)
            ->and((string) $restoredReflection->getParameters()[0]->getType())->toBe('SeLF')
            ->and((string) $restoredReflection->getParameters()[1]->getType())->toBe('PaRENT')
            ->and((string) $restoredReflection->getReturnType())->toBe('SeLF');
    } finally {
        unlink($path);
    }
});

it('selects the correct same-line closure when only a parameter signature differs', function (
    string $first,
    string $second,
    array $arguments,
    string $firstType,
    string $secondType,
): void {
    $path = createTemporaryPhpFile(
        'componenta-distinct-parameter-shapes-',
        '<?php declare(strict_types=1); return [static fn (' . $first . '): int => 11,'
        . ' static fn (' . $second . '): int => 22];',
    );

    try {
        [$originalFirst, $originalSecond] = requireSignatureClosurePair($path);
        $exporter = VarExport::withDefaults();
        $firstClosure = evaluateClosureExpression($exporter->export($originalFirst));
        $secondClosure = evaluateClosureExpression($exporter->export($originalSecond));

        expect($firstClosure(...$arguments))->toBe(11)
            ->and($secondClosure(...$arguments))->toBe(22)
            ->and((string) (new ReflectionFunction($firstClosure))->getParameters()[0]->getType())->toBe($firstType)
            ->and((string) (new ReflectionFunction($secondClosure))->getParameters()[0]->getType())->toBe($secondType);

        // Export order must not affect selection of another source candidate.
        expect(evaluateClosureExpression($exporter->export($originalSecond))(...$arguments))->toBe(22)
            ->and(evaluateClosureExpression($exporter->export($originalFirst))(...$arguments))->toBe(11);
    } finally {
        unlink($path);
    }
})->with([
    'required nullable versus nonnullable' => ['int $value', '?int $value', [7], 'int', '?int'],
    'non-null literal default' => ['int $value = 1', '?int $value = 1', [], 'int', '?int'],
    'non-null constant default' => ['int $value = \PHP_INT_MAX', '?int $value = \PHP_INT_MAX', [], 'int', '?int'],
    'untyped versus nullable' => ['$value = null', '?int $value = null', [], '', '?int'],
    'different nullable types' => ['?int $value = null', '?string $value = null', [], '?int', '?string'],
    'nullable union versus nonnullable' => ['int|false $value = false', 'int|false|null $value = false', [], 'int|false', 'int|false|null'],
    'nullable iterable versus nonnullable' => ['iterable $value = []', '?iterable $value = []', [], 'iterable', '?iterable'],
]);

it('distinguishes required parameter counts and named argument contracts', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-distinct-named-parameters-',
        '<?php declare(strict_types=1); return ['
        . 'static fn (int $first, int $last = 2): int => $first + $last, '
        . 'static fn (int $second = 1, int $last = 2): int => $second * $last];',
    );

    try {
        [$originalFirst, $originalSecond] = requireSignatureClosurePair($path);
        $exporter = VarExport::withDefaults();
        $first = evaluateClosureExpression($exporter->export($originalFirst));
        $second = evaluateClosureExpression($exporter->export($originalSecond));

        $firstReflection = new ReflectionFunction($first);
        $secondReflection = new ReflectionFunction($second);
        // invokeArgs() preserves associative keys as named arguments. The
        // parameter names of evaluated expressions are not statically known.
        expect($firstReflection->invokeArgs(['first' => 3]))->toBe(5)
            ->and($secondReflection->invokeArgs(['second' => 3]))->toBe(6)
            ->and($second())->toBe(2)
            ->and($firstReflection->getNumberOfRequiredParameters())->toBe(1)
            ->and($secondReflection->getNumberOfRequiredParameters())->toBe(0)
            ->and(static fn () => $first())->toThrow(\ArgumentCountError::class);
    } finally {
        unlink($path);
    }
});

it('rejects same-line closure candidates whose folded defaults have the same reflected constant name', function (string $folded): void {
    $class = 'ComponentaFoldedDefault' . bin2hex(random_bytes(8));
    $constant = $class . '::VALUE';
    $path = createTemporaryPhpFile(
        'componenta-folded-constant-default-',
        '<?php declare(strict_types=1); class ' . $class . ' { public const int VALUE = 42; }'
        . ' return [static fn ($value = ' . str_replace('{class}', $class, $folded) . '): int => 11,'
        . ' static fn ($value = ' . $constant . '): int => 22];',
    );

    try {
        [$first, $second] = requireSignatureClosurePair($path);
        $firstReflection = new ReflectionFunction($first);
        $secondReflection = new ReflectionFunction($second);
        $firstParameter = $firstReflection->getParameters()[0];
        $secondParameter = $secondReflection->getParameters()[0];

        // The native runtime cannot distinguish these source expressions
        // through the reflected default constant name.
        expect($firstReflection->getStartLine())->toBe($secondReflection->getStartLine())
            ->and($firstReflection->getEndLine())->toBe($secondReflection->getEndLine())
            ->and($firstParameter->isDefaultValueConstant())->toBeTrue()
            ->and($secondParameter->isDefaultValueConstant())->toBeTrue()
            ->and($firstParameter->getDefaultValueConstantName())->toBe($constant)
            ->and($secondParameter->getDefaultValueConstantName())->toBe($constant)
            ->and($first())->toBe(11)
            ->and($second())->toBe(22);

        $exporter = VarExport::withDefaults();
        expect(fn (): string => $exporter->export($first))->toThrow(ExportException::class, 'ambiguous')
            ->and(fn (): string => $exporter->export($second))->toThrow(ExportException::class, 'ambiguous');
    } finally {
        unlink($path);
    }
})->with([
    'dynamic constant name' => ["{class}::{'VALUE'}"],
    'folded dynamic constant name' => ["{class}::{'VAL' . 'UE'}"],
    'dynamic class name' => ["('{class}')::VALUE"],
    'true ternary' => ['true ? {class}::VALUE : 0'],
    'false ternary' => ['false ? 0 : {class}::VALUE'],
    'null coalesce' => ['null ?? {class}::VALUE'],
]);

it('rules out an unverifiable folded default candidate through a different parameter default', function (): void {
    $class = 'ComponentaIndependentConstant' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-folded-constant-independent-',
        '<?php declare(strict_types=1); class ' . $class . ' { public const int VALUE = 42; }'
        . ' return [static fn ($value = true ? ' . $class . '::VALUE : 0, int $marker = 1): int => 11,'
        . ' static fn ($value = ' . $class . '::VALUE, int $marker = 2): int => 22];',
    );

    try {
        [$first, $second] = requireSignatureClosurePair($path);
        $exporter = VarExport::withDefaults();

        expect($first())->toBe(11)
            ->and($second())->toBe(22)
            ->and(evaluateClosureExpression($exporter->export($second))())->toBe(22)
            ->and(fn (): string => $exporter->export($first))->toThrow(ExportException::class, 'cannot be verified');
    } finally {
        unlink($path);
    }
});

it('distinguishes a direct constant default from a literal or object construction on the same line', function (string $other): void {
    $class = 'ComponentaDirectConstant' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-direct-constant-default-',
        '<?php declare(strict_types=1); class ' . $class . ' { public const int VALUE = 42; }'
        . ' return [static fn ($value = ' . $other . '): int => 11,'
        . ' static fn ($value = ' . $class . '::VALUE): int => 22];',
    );

    try {
        [, $second] = requireSignatureClosurePair($path);
        expect(evaluateClosureExpression(VarExport::withDefaults()->export($second))())->toBe(22);
    } finally {
        unlink($path);
    }
})->with([
    'literal integer' => ['42'],
    'literal array' => ['[42]'],
    'object construction' => ['new \stdClass()'],
]);

it('disambiguates same-line parameter signatures with lexical and explicit class types', function (
    string $lexicalType,
    bool $parentType,
): void {
    $suffix = bin2hex(random_bytes(8));
    $base = 'ComponentaLexicalBase' . $suffix;
    $child = 'ComponentaLexicalChild' . $suffix;
    $explicit = $parentType ? $base : $child;
    $path = createTemporaryPhpFile(
        'componenta-lexical-parameter-pair-',
        '<?php declare(strict_types=1); class ' . $base . ' {} class ' . $child . ' extends ' . $base
        . ' { public static function make(): array { return [static fn (' . $lexicalType . ' $value): array => [11, $value],'
        . ' static fn (\\' . $explicit . ' $value): array => [22, $value]]; } } return ' . $child . '::make();',
    );

    try {
        [$first, $second] = requireSignatureClosurePair($path);
        $value = new $child();
        $exporter = VarExport::withDefaults();
        $firstRestored = evaluateClosureExpression($exporter->export($first));
        $secondRestored = evaluateClosureExpression($exporter->export($second));

        expect($first($value))->toBe([11, $value])
            ->and($second($value))->toBe([22, $value])
            ->and($firstRestored($value))->toBe([11, $value])
            ->and($secondRestored($value))->toBe([22, $value])
            ->and((string) (new ReflectionFunction($firstRestored))->getParameters()[0]->getType())->toBe($lexicalType)
            ->and((string) (new ReflectionFunction($secondRestored))->getParameters()[0]->getType())->toBe($explicit);
    } finally {
        unlink($path);
    }
})->with([
    'self' => ['SeLF', false],
    'parent' => ['PaRENT', true],
]);

it('disambiguates same-line return signatures with lexical and explicit class types', function (): void {
    $class = 'ComponentaLexicalReturn' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-lexical-return-pair-',
        '<?php declare(strict_types=1); class ' . $class
        . ' { public function __construct(public int $marker) {} public static function make(): array {'
        . ' return [static fn (): SeLF => new \\' . $class . '(11),'
        . ' static fn (): \\' . $class . ' => new \\' . $class . '(22)]; } } return ' . $class . '::make();',
    );

    try {
        [$first, $second] = requireSignatureClosurePair($path);
        $exporter = VarExport::withDefaults();
        $firstRestored = evaluateClosureExpression($exporter->export($first));
        $secondRestored = evaluateClosureExpression($exporter->export($second));

        expect($firstRestored())->toEqual($first())
            ->and($secondRestored())->toEqual($second())
            ->and((string) (new ReflectionFunction($firstRestored))->getReturnType())->toBe('SeLF')
            ->and((string) (new ReflectionFunction($secondRestored))->getReturnType())->toBe($class);
    } finally {
        unlink($path);
    }
});

it('distinguishes same-line closure signatures by observable class type order', function (
    string $firstType,
    string $secondType,
    string $firstExpected,
    string $secondExpected,
    bool $returnType,
): void {
    $signature = static fn (string $type, int $marker): string => $returnType
        ? 'static fn (\ArrayIterator $value): ' . $type . ' => $value'
        : 'static fn (' . $type . ' $value): int => ' . $marker;
    $path = createTemporaryPhpFile(
        'componenta-ordered-types-',
        '<?php declare(strict_types=1); return [' . $signature($firstType, 11)
        . ', ' . $signature($secondType, 22) . '];',
    );

    try {
        [$first, $second] = requireSignatureClosurePair($path);
        $reflectedType = static function (Closure $closure) use ($returnType): string {
            $reflection = new ReflectionFunction($closure);

            return (string) ($returnType ? $reflection->getReturnType() : $reflection->getParameters()[0]->getType());
        };
        $value = new \ArrayIterator([42]);
        expect($reflectedType($first))->toBe($firstExpected)
            ->and($reflectedType($second))->toBe($secondExpected);

        $exporter = VarExport::withDefaults();
        $firstRestored = evaluateClosureExpression($exporter->export($first));
        $secondRestored = evaluateClosureExpression($exporter->export($second));

        expect($firstRestored($value))->toBe($returnType ? $value : 11)
            ->and($secondRestored($value))->toBe($returnType ? $value : 22)
            ->and($reflectedType($firstRestored))->toBe($firstExpected)
            ->and($reflectedType($secondRestored))->toBe($secondExpected);
    } finally {
        unlink($path);
    }
})->with([
    'union' => ['\Countable|\Iterator', '\Iterator|\Countable', 'Countable|Iterator', 'Iterator|Countable'],
    'intersection' => ['\Countable&\Iterator', '\Iterator&\Countable', 'Countable&Iterator', 'Iterator&Countable'],
    'mixed builtin union' => ['int|\Countable|\Iterator|null', '\Iterator|null|int|\Countable', 'Countable|Iterator|int|null', 'Iterator|Countable|int|null'],
    'DNF union' => ['(\Countable&\Iterator)|\Stringable', '\Stringable|(\Countable&\Iterator)', '(Countable&Iterator)|Stringable', 'Stringable|(Countable&Iterator)'],
    'iterable expansion' => ['iterable|\Countable', '\Countable|iterable', 'Traversable|Countable|array', 'Countable|Traversable|array'],
])->with([false, true]);

it('does not distinguish builtin union order when the runtime normalizes it', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-normalized-builtin-types-',
        '<?php declare(strict_types=1); return [static fn (int|string $value): int => 11,'
        . ' static fn (string|int $value): int => 22];',
    );

    try {
        [$first, $second] = requireSignatureClosurePair($path);
        expect((string) (new ReflectionFunction($first))->getParameters()[0]->getType())->toBe('string|int')
            ->and((string) (new ReflectionFunction($second))->getParameters()[0]->getType())->toBe('string|int')
            ->and($first(7))->toBe(11)
            ->and($second(7))->toBe(22);

        $exporter = VarExport::withDefaults();
        expect(fn (): string => $exporter->export($first))->toThrow(ExportException::class)
            ->and(fn (): string => $exporter->export($second))->toThrow(ExportException::class);
    } finally {
        unlink($path);
    }
});

it('matches reflected union signatures independently of builtin type position in source', function (
    string $builtin,
    mixed $value,
    bool $builtinFirst,
): void {
    $type = $builtinFirst ? $builtin . '|\Countable' : '\Countable|' . $builtin;
    $path = createTemporaryPhpFile(
        'componenta-builtin-union-',
        '<?php declare(strict_types=1); return static fn (' . $type . ' $value): ' . $type . ' => $value;',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $native = new ReflectionFunction($original);
        $exported = new ReflectionFunction($restored);
        $countable = new \ArrayIterator([42]);

        expect($restored($value))->toBe($original($value))
            ->and($restored($countable))->toBe($countable)
            ->and((string) $exported->getParameters()[0]->getType())->toBe((string) $native->getParameters()[0]->getType())
            ->and((string) $exported->getReturnType())->toBe((string) $native->getReturnType());
    } finally {
        unlink($path);
    }
})->with([
    'array' => ['array', [1, 2]],
    'bool' => ['bool', true],
    'callable' => ['callable', 'strlen'],
    'false' => ['false', false],
    'float' => ['float', 1.25],
    'int' => ['int', 42],
    'null' => ['null', null],
    'string' => ['string', 'value'],
    'true' => ['true', true],
])->with([false, true]);

it('preserves lexical late-static return types and their reflected union order', function (string $type): void {
    $class = 'ComponentaLateStaticSignature' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-static-return-type-',
        '<?php declare(strict_types=1); class ' . $class
        . ' { public static function make(): \Closure { return static fn (): ' . $type . ' => new static(); } }'
        . ' return ' . $class . '::make();',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $native = new ReflectionFunction($original);
        $actual = new ReflectionFunction($restored);
        $value = $restored();

        expect(is_object($value) ? $value::class : null)->toBe($class)
            ->and($value)->toEqual($original())
            ->and((string) $actual->getReturnType())->toBe((string) $native->getReturnType())
            ->and($actual->getClosureScopeClass()?->getName())->toBe($class);
    } finally {
        unlink($path);
    }
})->with([
    'uppercase static' => ['STATIC'],
    'static before scalar' => ['STATIC|int'],
    'scalar before static' => ['int|STATIC'],
    'static before named and scalar' => ['STATIC|\Countable|int'],
]);

it('normalizes object union ordering while preserving the reflected parameter and return types', function (string $type): void {
    $path = createTemporaryPhpFile(
        'componenta-object-union-',
        '<?php declare(strict_types=1); return static fn (' . $type . ' $value): ' . $type . ' => $value;',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $native = new ReflectionFunction($original);
        $actual = new ReflectionFunction($restored);
        $object = new \stdClass();

        expect($restored($object))->toBe($object)
            ->and($restored(42))->toBe(42)
            ->and($restored('value'))->toBe('value')
            ->and((string) $actual->getParameters()[0]->getType())->toBe((string) $native->getParameters()[0]->getType())
            ->and((string) $actual->getReturnType())->toBe((string) $native->getReturnType());
    } finally {
        unlink($path);
    }
})->with(['OBJECT|string|int', 'string|int|object', 'int|object|string']);
