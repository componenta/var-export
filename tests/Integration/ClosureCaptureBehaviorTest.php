<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use LogicException;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('keeps each automatic global as a runtime lookup rather than a frozen capture', function (string $name): void {
    $key = 'componenta_export_' . bin2hex(random_bytes(8));
    $existed = array_key_exists($name, $GLOBALS);
    $oldValue = $GLOBALS[$name] ?? null;

    $expression = '$' . $name . '[' . var_export($key, true) . ']';
    $path = createTemporaryPhpFile(
        'componenta-global-runtime-',
        '<?php declare(strict_types=1); return static fn (): mixed => ' . $expression . ';',
    );

    $setValue = static function (string $value) use ($name, $key): void {
        if ($name === 'GLOBALS') {
            $GLOBALS[$key] = $value;

            return;
        }

        $GLOBALS[$name] = [$key => $value];
    };

    try {
        $setValue('original');
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        $generated = $exporter->export($original);
        $restored = evaluateClosureExpression($generated);

        expect($original())->toBe('original')
            ->and($restored())->toBe('original')
            ->and((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe([]);

        $setValue('changed');
        expect($original())->toBe('changed')
            ->and($restored())->toBe('changed')
            ->and($exporter->export($original))->toBe($generated);
    } finally {
        if ($name === 'GLOBALS') {
            unset($GLOBALS[$key]);
        } elseif ($existed) {
            $GLOBALS[$name] = $oldValue;
        } else {
            unset($GLOBALS[$name]);
        }

        unlink($path);
    }
})->with(['GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV']);

it('checks required reads in optional assignment and quiet-access expressions', function (
    string $expression,
    mixed $expected,
): void {
    $path = createTemporaryPhpFile(
        'componenta-quiet-required-read-',
        '<?php declare(strict_types=1); $key = "key"; $value = 42; $array = ["key" => 7]; return static fn () => '
        . $expression . ';',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($original())->toBe($expected)
            ->and($restored())->toBe($expected)
            ->and((new ReflectionFunction($restored))->getClosureUsedVariables())
            ->toBe((new ReflectionFunction($original))->getClosureUsedVariables());
    } finally {
        unlink($path);
    }
})->with([
    'assignment rhs' => ['($missing = $value)', 42],
    'offset assignment' => ['($missing[$key] = $value)', 42],
    'keyed destructuring' => ['[$key => $missing] = $array', ['key' => 7]],
    'list destructuring' => ['list(, $missing) = [1, $value]', [1, 42]],
    'isset dynamic index' => ['isset($array[$key])', true],
    'empty dynamic index' => ['empty($array[$key])', false],
    'coalesce rhs' => ['$missing ?? $value', 42],
    'coalesce assignment rhs' => ['($missing ??= $value)', 42],
    'nullsafe property' => ['isset($missing?->{$key})', false],
    'quiet expression base' => ['isset(($array ?? [])[$key])', true],
    'reference assignment to existing target' => ['($key =& $value)', 42],
    'reference assignment to absent target' => ['($missing =& $value)', 42],
    'nested offset coalesce assignment' => ['($missing[$key]["inner"] ??= $value)', 42],
    'nested offset destructuring' => ['[$missing[$key]] = [$value]', [42]],
    'nested list destructuring' => ['list($missing[$key]) = [$value]', [42]],
    'nested quiet offset' => ['isset($missing[$key]["inner"])', false],
    'quiet property after array access' => ['isset($array[$key]->field)', false],
    'quiet nullsafe property after array access' => ['empty($array[$key]?->field)', true],
    'nested offset assignment' => ['($missing[$key]["inner"] = $value)', 42],
    'nested offset assignment by destructuring' => ['[$missing[$key]["inner"]] = [$value]', [42]],
]);

it('rejects stale arrow source that introduces an unverifiable required read', function (string $expression): void {
    $path = createTemporaryPhpFile(
        'componenta-stale-required-read-',
        '<?php declare(strict_types=1); return static fn () => 42;',
    );
    $exporter = VarExport::withDefaults();

    try {
        $closure = requireClosureFile($path);
        $original = $exporter->export($closure);
        overwriteFile($path, '<?php declare(strict_types=1); return static fn () => ' . $expression . ';');

        $caught = null;
        try {
            $exporter->export($closure);
        } catch (ExportException $error) {
            $caught = $error;
        }

        if (!$caught instanceof ExportException) {
            throw new LogicException('Expected an unverifiable capture to be rejected.');
        }

        expect($caught->context)->toBe(['reason' => 'missing required arrow captures'])
            ->and($caught->getFile())->toBe($path)
            ->and($caught->getLine())->toBe(1);

        overwriteFile($path, '<?php declare(strict_types=1); return static fn () => 42;');
        expect($exporter->export($closure))->toBe($original);
    } finally {
        unlink($path);
    }
})->with([
    'assignment rhs' => ['($target = $missing)'],
    'assignment offset' => ['($target[$missing] = 1)'],
    'destructuring key' => ['[$missing => $target] = []'],
    'isset index' => ['isset($target[$missing])'],
    'empty index' => ['empty($target[$missing])'],
    'coalesce index' => ['$target[$missing] ?? 42'],
    'coalesce rhs' => ['$target ?? $missing'],
    'coalesce assignment rhs' => ['($target ??= $missing)'],
    'coalesce assignment dynamic index' => ['($target[$missing] ??= 42)'],
    'nested quiet index' => ['isset($target[$missing]["inner"])'],
    'quiet property with required base index' => ['isset($target[$missing]->field)'],
    'quiet nullsafe property with required base index' => ['empty($target[$missing]?->field)'],
    'nested assignment with required base index' => ['($target[$missing]["inner"] = 1)'],
    'nested destructuring with required base index' => ['[$target[$missing]["inner"]] = [1]'],
    'quiet non-variable base' => ['isset(($missing + 1)["key"])'],
    'property assignment base' => ['($missing->field = 42)'],
    'nested destructuring index' => ['[$target[$missing]] = [1]'],
    'nested list index' => ['list($target[$missing]) = [1]'],
    'reference assignment rhs' => ['($target =& $missing)'],
    'dynamic property name' => ['isset($target->{$missing})'],
    'nested arrow' => ['static fn () => $missing'],
    'nested block capture' => ['static function () use ($missing) { return $missing; }'],
]);

it('preserves explicit capture order and rejects changed capture metadata', function (): void {
    $source = '<?php declare(strict_types=1); $a = 1; $b = 2; return static function () use ($b, $a): array { return [$a, $b]; };';
    $path = createTemporaryPhpFile('componenta-capture-order-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression($exporter->export($original));
        expect($restored())->toBe([1, 2])
            ->and((new ReflectionFunction($original))->getClosureUsedVariables())->toBe(['b' => 2, 'a' => 1])
            ->and((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe(['b' => 2, 'a' => 1]);

        overwriteFile($path, str_replace('use ($b, $a)', 'use ($a, $b)', $source));
        expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'no longer matches');

        overwriteFile(
            $path,
            '<?php declare(strict_types=1); $a = 1; $b = 2; return static function () use ($missing, $a): array { return [$a, $missing]; };',
        );

        expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'no longer matches');
    } finally {
        unlink($path);
    }
});

it('preserves Zend capture metadata across nested arrow parameter shadowing', function (
    string $setup,
    string $expression,
    array $expectedCaptures,
    array $calls,
    int $expected,
): void {
    $path = createTemporaryPhpFile(
        'componenta-nested-shadow-',
        '<?php declare(strict_types=1); ' . $setup . ' return ' . $expression . ';',
    );

    try {
        $original = requireClosureFile($path);
        $reflection = new ReflectionFunction($original);

        // Establish the runtime behavior independently of the exporter.
        expect($reflection->getClosureUsedVariables())->toBe($expectedCaptures);

        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        expect((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($expectedCaptures);

        $actual = $restored;
        $native = $original;
        foreach ($calls as $arguments) {
            if (!$actual instanceof Closure || !$native instanceof Closure) {
                throw new LogicException('Expected the next nested closure.');
            }
            if (!is_array($arguments)) {
                throw new LogicException('Expected an argument list for the nested invocation.');
            }

            expect((new ReflectionFunction($actual))->getClosureUsedVariables())
                ->toBe((new ReflectionFunction($native))->getClosureUsedVariables());

            $actual = $actual(...$arguments);
            $native = $native(...$arguments);
        }

        expect($native)->toBe($expected)
            ->and($actual)->toBe($expected);
    } finally {
        unlink($path);
    }
})->with([
    'existing shadowed variable' => [
        '$shadow = 19;',
        'static fn (): \Closure => static fn (int $shadow): int => $shadow + 1',
        PHP_VERSION_ID >= 80600 ? [] : ['shadow' => 19],
        [[], [7]],
        8,
    ],
    'absent shadowed variable' => [
        '',
        'static fn (): \Closure => static fn (int $shadow): int => $shadow + 1',
        [],
        [[], [7]],
        8,
    ],
    'shadowed parameter and independent capture' => [
        '$shadow = 19; $captured = 40;',
        'static fn (): \Closure => static fn (int $shadow): int => $shadow + $captured',
        PHP_VERSION_ID >= 80600 ? ['captured' => 40] : ['shadow' => 19, 'captured' => 40],
        [[], [2]],
        42,
    ],
    'deeply nested parameter shadowing' => [
        '$shadow = 19; $captured = 40;',
        'static fn (): \Closure => static fn (int $shadow): \Closure => static fn (int $shadow): int => $shadow + $captured',
        PHP_VERSION_ID >= 80600 ? ['captured' => 40] : ['shadow' => 19, 'captured' => 40],
        [[], [10], [2]],
        42,
    ],
    'outer parameter is not a capture' => [
        '$shadow = 19;',
        'static fn (int $shadow): \Closure => static fn (int $shadow): int => $shadow + 1',
        [],
        [[10], [7]],
        8,
    ],
    'unused inner parameter is not a capture' => [
        '$shadow = 19;',
        'static fn (): \Closure => static fn (int $shadow): int => 42',
        [],
        [[], [7]],
        42,
    ],
    'ordinary closure parameter is not an outer capture' => [
        '$shadow = 19;',
        'static fn (): \Closure => static function (int $shadow): int { return $shadow + 1; }',
        [],
        [[], [7]],
        8,
    ],
]);

it('never substitutes a same-line arrow when a nested parameter shadows a later capture', function (string $other): void {
    $path = createTemporaryPhpFile(
        'componenta-shadow-order-',
        '<?php declare(strict_types=1); $a = 11; $b = 22; return ['
        . 'static fn () => [(static fn ($a) => $a)(3), $b, $a], static fn () => ' . $other . '];',
    );

    try {
        $pair = require $path;
        if (!is_array($pair) || !($pair[0] ?? null) instanceof Closure || !($pair[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two arrow functions.');
        }

        $exporter = VarExport::withDefaults();
        $first = (new ReflectionFunction($pair[0]))->getClosureUsedVariables();
        $second = (new ReflectionFunction($pair[1]))->getClosureUsedVariables();
        expect($pair[0]())->toBe([3, 22, 11]);

        foreach ([$pair[0], $pair[1]] as $original) {
            if ($first === $second) {
                expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'found 2');
            } else {
                $restored = evaluateClosureExpression($exporter->export($original));
                expect($restored())->toBe($original())
                    ->and((new ReflectionFunction($restored))->getClosureUsedVariables())
                    ->toBe((new ReflectionFunction($original))->getClosureUsedVariables());
            }
        }
    } finally {
        unlink($path);
    }
})->with(['[0, $b, $a]', '[0, $a, $b]']);

it('disambiguates same-line closures by the order of explicit captures', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-capture-order-candidates-',
        '<?php declare(strict_types=1); $a = 11; $b = 22; return ['
        . 'static function () use ($a, $b): array { return [$a, $b]; }, '
        . 'static function () use ($b, $a): array { return [$b, $a]; }];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        foreach ([['a' => 11, 'b' => 22], ['b' => 22, 'a' => 11]] as $index => $expected) {
            $original = $closures[$index] ?? null;
            if (!$original instanceof Closure) {
                throw new LogicException('Expected a closure at the tested index.');
            }

            $restored = evaluateClosureExpression($exporter->export($original));

            expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($expected)
                ->and((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($expected)
                ->and($original())->toBe(array_values($expected))
                ->and($restored())->toBe(array_values($expected));
        }
    } finally {
        unlink($path);
    }
});


it('uses native capture order to distinguish same-line arrow functions with literal array bodies', function (
    string $firstBody,
    string $secondBody,
    array $firstCaptures,
    array $secondCaptures,
): void {
    $path = createTemporaryPhpFile(
        'componenta-arrow-capture-order-',
        '<?php declare(strict_types=1); $a = 11; $b = 22; $key = "item"; return ['
        . 'static fn (): array => ' . $firstBody . ', static fn (): array => ' . $secondBody . '];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        foreach ([$firstCaptures, $secondCaptures] as $index => $expected) {
            $original = $closures[$index] ?? null;
            if (!$original instanceof Closure) {
                throw new LogicException('Expected a closure at the tested index.');
            }

            expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($expected);
            $restored = evaluateClosureExpression($exporter->export($original));

            expect((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($expected)
                ->and($restored())->toBe($original());
        }

        expect($closures[0]())->not->toBe($closures[1]());
    } finally {
        unlink($path);
    }
})->with([
    'list values' => ['[$a, $b]', '[$b, $a]', ['a' => 11, 'b' => 22], ['b' => 22, 'a' => 11]],
    'keyed values' => ['[$key => $a]', '[$a => $key]', ['a' => 11, 'key' => 'item'], ['key' => 'item', 'a' => 11]],
    'nested arrays and repeated variables' => [
        '[[1, $a, 2.5, "text", true], $b, $a]',
        '[$b, [$a, 1, 2.5, "text", true], $b]',
        ['a' => 11, 'b' => 22],
        ['b' => 22, 'a' => 11],
    ],
]);

it('rejects a reordered literal array capture in stale source and accepts the original source again', function (): void {
    $source = '<?php declare(strict_types=1); $a = 11; $b = 22; return static fn (): array => [$a, $b];';
    $path = createTemporaryPhpFile('componenta-arrow-stale-order-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        $before = $exporter->export($original);
        expect($original())->toBe([11, 22]);

        overwriteFile($path, str_replace('[$a, $b]', '[$b, $a]', $source));
        expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'no longer matches');

        overwriteFile($path, $source);
        expect($exporter->export($original))->toBe($before)
            ->and(evaluateClosureExpression($before)())->toBe([11, 22]);
    } finally {
        unlink($path);
    }
});

it('ignores arrow parameters and handles optional captures within array expressions', function (
    string $body,
    array $captures,
): void {
    $path = createTemporaryPhpFile(
        'componenta-arrow-order-conservative-',
        '<?php declare(strict_types=1); $a = 11; $b = 22; $parameter = 100; return static fn (int $parameter): array => ' . $body . ';',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($captures)
            ->and((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($captures)
            ->and($restored(7))->toBe($original(7));
    } finally {
        unlink($path);
    }
})->with([
    'literal array with parameter' => ['[$parameter, $a, $b, $parameter]', ['a' => 11, 'b' => 22]],
    'nested expression with optional capture' => ['[$b + $a, $missing ?? $parameter]', ['b' => 22, 'a' => 11]],
]);


it('distinguishes same-line arrows using the native implicit capture order of binary operators', function (string $operator): void {
    $path = createTemporaryPhpFile(
        'componenta-operator-capture-order-',
        '<?php declare(strict_types=1); $a = 6; $b = 3; return [static fn () => ($a '
        . $operator . ' $b), static fn () => ($b ' . $operator . ' $a)];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        foreach ([['a' => 6, 'b' => 3], ['b' => 3, 'a' => 6]] as $index => $expected) {
            $original = $closures[$index] ?? null;
            if (!$original instanceof Closure) {
                throw new LogicException('Expected a closure at the tested index.');
            }

            expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($expected);
            $restored = evaluateClosureExpression($exporter->export($original));

            expect((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($expected)
                ->and($restored())->toBe($original());
        }
    } finally {
        unlink($path);
    }
})->with([
    '+', '-', '*', '/', '%', '**', '.', '<<', '>>', '&', '|', '^',
    '&&', '||', 'and', 'or', 'xor', '==', '!=', '<>', '===', '!==',
    '<', '<=', '>', '>=', '<=>', '??',
]);

it('preserves native capture order in nested expressions and rejects a changed order', function (
    string $setup,
    string $before,
    string $after,
    array $captures,
): void {
    $prefix = '<?php declare(strict_types=1); ' . $setup . ' return static fn () => ';
    $path = createTemporaryPhpFile('componenta-expression-capture-order-', $prefix . $before . ';');
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        $expression = $exporter->export($original);
        $restored = evaluateClosureExpression($expression);
        expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($captures)
            ->and((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($captures)
            ->and($restored())->toBe($original());

        overwriteFile($path, $prefix . $after . ';');
        $changed = requireClosureFile($path);
        expect((new ReflectionFunction($changed))->getClosureUsedVariables())->not->toBe($captures)
            ->and(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'no longer matches');

        overwriteFile($path, $prefix . $before . ';');
        expect($exporter->export($original))->toBe($expression);
    } finally {
        unlink($path);
    }
})->with([
    'full ternary' => ['$a = true; $b = 7; $c = 9;', '$a ? $b : $c', '$a ? $c : $b', ['a' => true, 'b' => 7, 'c' => 9]],
    'short ternary' => ['$a = 7; $b = 9;', '$a ?: $b', '$b ?: $a', ['a' => 7, 'b' => 9]],
    'unary and cast' => ['$a = 7; $b = 9;', '-$a + (int) $b', '-$b + (int) $a', ['a' => 7, 'b' => 9]],
    'unary plus and bitwise not' => ['$a = 7; $b = 9;', '+$a + ~$b', '+$b + ~$a', ['a' => 7, 'b' => 9]],
    'boolean not' => ['$a = true; $b = false;', '!$a || $b', '!$b || $a', ['a' => true, 'b' => false]],
    'optional capture' => ['$a = 7; $b = 9;', '[$missing ?? $a, $b]', '[$missing ?? $b, $a]', ['a' => 7, 'b' => 9]],
    'array key visited after value' => ['$key = "k"; $a = 7; $b = 9;', '[$key => $a + $b]', '[$key => $b + $a]', ['a' => 7, 'b' => 9, 'key' => 'k']],
    'array access' => ['$a = [7, 9]; $b = [11, 13]; $key = 1;', '$a[$key] + $b[$key]', '$b[$key] + $a[$key]', ['a' => [7, 9], 'key' => 1, 'b' => [11, 13]]],
    'array unpack' => ['$a = [7]; $b = [9];', '[...$a, ...$b]', '[...$b, ...$a]', ['a' => [7], 'b' => [9]]],
]);

it('preserves capture metadata for nested function calls in arrays', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-arrow-unverified-order-',
        '<?php declare(strict_types=1); $a = 7; $b = 9; return static fn (): array => [\max($b, $a), $a];',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        expect($restored())->toBe([9, 7])
            ->and((new ReflectionFunction($restored))->getClosureUsedVariables())
            ->toBe((new ReflectionFunction($original))->getClosureUsedVariables());
    } finally {
        unlink($path);
    }
});


it('distinguishes same-line arrows with native capture order in calls and interpolated strings', function (
    string $setup,
    string $firstBody,
    string $secondBody,
    array $firstCaptures,
    array $secondCaptures,
    array $arguments,
): void {
    $path = createTemporaryPhpFile(
        'componenta-call-capture-order-',
        '<?php declare(strict_types=1); ' . $setup . ' return ['
        . 'static fn (mixed $receiver = null) => ' . $firstBody . ', '
        . 'static fn (mixed $receiver = null) => ' . $secondBody . '];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two source closures.');
        }

        $exporter = VarExport::withDefaults();
        foreach ([$firstCaptures, $secondCaptures] as $index => $captures) {
            $original = $closures[$index] ?? null;
            if (!$original instanceof Closure) {
                throw new LogicException('Expected a source closure.');
            }

            // Use the native capture map, including order, as the oracle.
            expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($captures);
            $restored = evaluateClosureExpression($exporter->export($original));

            expect((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($captures)
                ->and($restored(...$arguments))->toEqual($original(...$arguments));
        }
    } finally {
        unlink($path);
    }
})->with([
    'function arguments' => ['$a = 7; $b = 9;', '\max($a, $b)', '\max($b, $a)', ['a' => 7, 'b' => 9], ['b' => 9, 'a' => 7], []],
    'named arguments' => ['$a = 1; $b = 2;', '\substr("abcdef", offset: $a, length: $b)', '\substr("abcdef", length: $b, offset: $a)', ['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1], []],
    'dynamic callable' => ['$fn = "max"; $a = 7; $b = 9;', '$fn($a, $b)', '$fn($b, $a)', ['fn' => 'max', 'a' => 7, 'b' => 9], ['fn' => 'max', 'b' => 9, 'a' => 7], []],
    'spread arguments' => ['$a = [7]; $b = [9];', '\max(...$a, ...$b)', '\max(...$b, ...$a)', ['a' => [7], 'b' => [9]], ['b' => [9], 'a' => [7]], []],
    'method arguments' => [
        '$a = 1; $b = 2;',
        '$receiver->formatPair($a, $b)',
        '$receiver->formatPair($b, $a)',
        ['a' => 1, 'b' => 2],
        ['b' => 2, 'a' => 1],
        [new class () {
            /** @return array{int, int} */
            public function formatPair(int $a, int $b): array
            {
                return [$a, $b];
            }
        }],
    ],
    'nullsafe method arguments' => ['$a = 7; $b = 9;', '$receiver?->formatPair($a, $b)', '$receiver?->formatPair($b, $a)', ['a' => 7, 'b' => 9], ['b' => 9, 'a' => 7], [null]],
    'static call' => [
        '$a = 7; $b = 9;',
        '\DateTimeImmutable::createFromFormat("!H:i", \sprintf("%02d:%02d", $a, $b))?->format("H:i")',
        '\DateTimeImmutable::createFromFormat("!H:i", \sprintf("%02d:%02d", $b, $a))?->format("H:i")',
        ['a' => 7, 'b' => 9],
        ['b' => 9, 'a' => 7],
        [],
    ],
    'constructor' => ['$a = 7; $b = 9;', 'new \ArrayIterator([$a, $b])', 'new \ArrayIterator([$b, $a])', ['a' => 7, 'b' => 9], ['b' => 9, 'a' => 7], []],
    'interpolation' => ['$a = 7; $b = 9;', '"$a/$b/$a"', '"$b/$a/$b"', ['a' => 7, 'b' => 9], ['b' => 9, 'a' => 7], []],
    'isset' => ['$a = 7; $b = null;', 'isset($a, $b)', 'isset($b, $a)', ['a' => 7, 'b' => null], ['b' => null, 'a' => 7], []],
    'empty' => ['$a = 7; $b = 9;', 'empty($a - $b)', 'empty($b - $a)', ['a' => 7, 'b' => 9], ['b' => 9, 'a' => 7], []],
]);

it('uses nested arrow bodies and explicit use lists when distinguishing enclosing arrows', function (string $inner): void {
    $first = str_replace(['{first}', '{second}'], ['$a', '$b'], $inner);
    $second = str_replace(['{first}', '{second}'], ['$b', '$a'], $inner);
    $path = createTemporaryPhpFile(
        'componenta-nested-implicit-order-',
        '<?php declare(strict_types=1); $a = 7; $b = 9; return [static fn (): \Closure => '
        . $first . ', static fn (): \Closure => ' . $second . '];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two nested closure factories.');
        }

        $exporter = VarExport::withDefaults();
        foreach ([['a' => 7, 'b' => 9], ['b' => 9, 'a' => 7]] as $index => $expected) {
            $original = $closures[$index] ?? null;
            if (!$original instanceof Closure) {
                throw new LogicException('Expected a factory.');
            }

            expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($expected);
            $restored = evaluateClosureExpression($exporter->export($original));
            $nativeInner = $original();
            $restoredInner = $restored();
            if (!$nativeInner instanceof Closure || !$restoredInner instanceof Closure) {
                throw new LogicException('Expected a nested closure.');
            }

            expect((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($expected)
                ->and((new ReflectionFunction($restoredInner))->getClosureUsedVariables())
                ->toBe((new ReflectionFunction($nativeInner))->getClosureUsedVariables())
                ->and($restoredInner())->toBe($nativeInner());
        }
    } finally {
        unlink($path);
    }
})->with([
    'nested arrow' => ['static fn (): array => [{first}, {second}]'],
    'explicit nested closure' => ['static function () use ({first}, {second}): array { return [{first}, {second}]; }'],
]);

it('compares capture order without executing a first-class callable conversion', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-callable-order-',
        '<?php declare(strict_types=1); $fn = "strlen"; $value = 7; return ['
        . 'static fn (): array => [$fn(...), $value], static fn (): array => [$value, $fn(...)]];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        foreach ([['fn' => 'strlen', 'value' => 7], ['value' => 7, 'fn' => 'strlen']] as $index => $expected) {
            $original = $closures[$index] ?? null;
            if (!$original instanceof Closure) {
                throw new LogicException('Expected a closure.');
            }

            $restored = evaluateClosureExpression($exporter->export($original));
            $values = $restored();
            if (!is_array($values) || !($values[$index] ?? null) instanceof Closure) {
                throw new LogicException('Expected the callable at its original array position.');
            }

            expect((new ReflectionFunction($original))->getClosureUsedVariables())->toBe($expected)
                ->and((new ReflectionFunction($restored))->getClosureUsedVariables())->toBe($expected)
                ->and($values[$index]('abc'))->toBe(3)
                ->and($values[1 - $index])->toBe(7);
        }
    } finally {
        unlink($path);
    }
});
