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
    'dynamic property name' => ['isset($target->{$missing})'],
    'nested arrow' => ['static fn () => $missing'],
    'nested block capture' => ['static function () use ($missing) { return $missing; }'],
]);

it('compares explicit capture sets independently of the order in which they were declared', function (): void {
    $source = '<?php declare(strict_types=1); $a = 1; $b = 2; return static function () use ($b, $a): array { return [$a, $b]; };';
    $path = createTemporaryPhpFile('componenta-capture-order-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression($exporter->export($original));
        expect($restored())->toBe([1, 2]);

        overwriteFile(
            $path,
            '<?php declare(strict_types=1); $a = 1; $b = 2; return static function () use ($missing, $a): array { return [$a, $missing]; };',
        );

        expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'no longer matches');
    } finally {
        unlink($path);
    }
});
