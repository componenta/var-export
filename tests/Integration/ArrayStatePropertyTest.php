<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use Error;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function Componenta\VarExport\Tests\Support\evaluateArrayExpression;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;

/**
 * @param array<mixed> $value
 * @return array{bool, array<mixed>}
 */
function observeAppend(array $value): array
{
    try {
        $value[] = 'appended';

        return [true, $value];
    } catch (Error) { // @phpstan-ignore catch.neverThrown (Appending after PHP_INT_MAX throws at runtime.)
        return [false, $value];
    }
}

/**
 * @param array<mixed> $value
 * @return array{bool, array<mixed>}
 */
function observeAppendAfterNegativeKey(array $value): array
{
    $value[-2] = 'negative';

    return observeAppend($value);
}

it('preserves array contents pointer and append behavior or rejects a nonportable state', function (): void {
    $random = new Randomizer(new Mt19937(314159));
    $exporter = VarExport::withDefaults();
    $keys = [PHP_INT_MIN, PHP_INT_MIN + 1, PHP_INT_MAX, PHP_INT_MAX - 1, -10, -5, -1, 0, 1, 2, 8, 9, 'x', 'y', '01', ''];
    $accepted = 0;
    $rejected = 0;

    for ($case = 0; $case < 500; ++$case) {
        /** @var array<int|string, int> $source */
        $source = [];
        $steps = $random->getInt(0, 25);
        for ($step = 0; $step < $steps; ++$step) {
            $key = $keys[$random->getInt(0, count($keys) - 1)];
            switch ($random->getInt(0, 8)) {
                case 0:
                case 1:
                    $source[$key] = $step;
                    break;
                case 2:
                    unset($source[$key]);
                    break;
                case 3:
                    try {
                        $source[] = $step;
                    } catch (Error) { // @phpstan-ignore catch.neverThrown (Appending after PHP_INT_MAX throws at runtime.)
                        // A saturated integer index is a valid state to test.
                    }
                    break;
                case 4:
                    $random->getInt(0, 1) === 0 ? ksort($source) : krsort($source);
                    break;
                case 5:
                    array_pop($source);
                    break;
                case 6:
                    array_shift($source);
                    break;
                case 7:
                    array_unshift($source, $step);
                    break;
                case 8:
                    $source = array_reverse($source, true);
                    break;
            }
        }

        reset($source);
        if ($random->getInt(0, 2) === 0) {
            next($source);
        }

        // Use PHP's own literal exporter as the independent oracle for the
        // portable representation, not VarExport's append-index calculation.
        $literal = evaluateArrayExpression(var_export($source, true));
        $before = $source;
        $pointer = key($source);
        $current = current($source);
        $append = observeAppend($source);
        $negativeAppend = observeAppendAfterNegativeKey($source);
        $portable = key($literal) === $pointer
            && observeAppend($literal) === $append
            && observeAppendAfterNegativeKey($literal) === $negativeAppend;

        if (!$portable) {
            expect(fn (): string => $exporter->export($source))->toThrow(ExportException::class);
            ++$rejected;
        } else {
            $expression = $exporter->export($source);
            $restored = evaluateArrayExpression($expression);

            expect($restored)->toBe($before)
                ->and(key($restored))->toBe($pointer)
                ->and(current($restored))->toBe($current)
                ->and(observeAppend($restored))->toBe($append)
                ->and(observeAppendAfterNegativeKey($restored))->toBe($negativeAppend)
                ->and($exporter->export($source))->toBe($expression);
            ++$accepted;
        }

        expect($source)->toBe($before)
            ->and(key($source))->toBe($pointer)
            ->and(current($source))->toBe($current)
            ->and(observeAppend($source))->toBe($append)
            ->and(observeAppendAfterNegativeKey($source))->toBe($negativeAppend);
    }

    expect($accepted)->toBeGreaterThan(0)
        ->and($rejected)->toBeGreaterThan(0);
});

it('checks native append behavior when popping the key immediately below an occupied maximum key', function (string $mode): void {
    $source = [PHP_INT_MAX => 'max', PHP_INT_MAX - 1 => 'tail'];
    expect(array_pop($source))->toBe('tail');
    $literal = [PHP_INT_MAX => 'max'];
    expect($source)->toBe($literal);

    $append = observeAppend($source);
    $literalAppend = observeAppend($literal);
    $pointer = key($source);
    $exporter = VarExport::withDefaults();
    $value = match ($mode) {
        'root' => $source,
        'nested' => ['array' => $source],
        'capture' => static function () use ($source): array {
            return $source;
        },
        default => throw new \LogicException('Unknown test mode.'),
    };

    // Native PHP behavior is the oracle, including if a later PHP version
    // changes how array_pop() updates the next free integer index.
    if ($append !== $literalAppend) {
        expect($append)->toBe([true, [PHP_INT_MAX => 'max', PHP_INT_MAX - 1 => 'appended']])
            ->and($literalAppend)->toBe([false, $literal])
            ->and(fn (): string => $exporter->export($value))->toThrow(ExportException::class, 'next append index');
    } else {
        $expression = $exporter->export($value);
        $restored = match ($mode) {
            'root' => evaluateArrayExpression($expression),
            'nested' => evaluateArrayExpression($expression)['array'],
            'capture' => evaluateClosureExpression($expression)(),
        };

        if (!is_array($restored)) {
            throw new \LogicException('Expected the restored array.');
        }

        expect($restored)->toBe($source)
            ->and(observeAppend($restored))->toBe($append);
    }

    expect($source)->toBe($literal)
        ->and(key($source))->toBe($pointer)
        ->and(observeAppend($source))->toBe($append);
})->with(['root', 'nested', 'capture']);

it('rejects a hidden zero append index after the last integer key was removed', function (
    string $mode,
    bool $keepStringKey,
): void {
    if ($keepStringKey) {
        $source = ['key' => 'kept', -1 => 'removed'];
        unset($source[-1]);
        $literal = ['key' => 'kept'];
    } else {
        $source = ['removed'];
        array_pop($source);
        $literal = [];
    }

    $pointer = key($source);
    $append = observeAppend($source);
    $negativeAppend = observeAppendAfterNegativeKey($source);
    expect($source)->toBe($literal)
        ->and($append)->toBe(observeAppend($literal))
        ->and($negativeAppend)->not->toBe(observeAppendAfterNegativeKey($literal));

    $exporter = VarExport::withDefaults();
    $value = match ($mode) {
        'root' => $source,
        'nested' => ['array' => $source],
        'capture' => static function () use ($source): array {
            return $source;
        },
        default => throw new \LogicException('Unknown test mode.'),
    };

    expect(fn (): string => $exporter->export($value))
        ->toThrow(ExportException::class, 'next append index');

    expect($source)->toBe($literal)
        ->and(key($source))->toBe($pointer)
        ->and(observeAppend($source))->toBe($append)
        ->and(observeAppendAfterNegativeKey($source))->toBe($negativeAppend);
})->with(['root', 'nested', 'capture'])->with([false, true]);

/** @param array<mixed> $source */
it('preserves negative insertion behavior of fresh portable arrays', function (array $source): void {
    $exporter = VarExport::withDefaults();
    $restored = evaluateArrayExpression($exporter->export($source));

    expect($restored)->toBe($source)
        ->and(observeAppend($restored))->toBe(observeAppend($source))
        ->and(observeAppendAfterNegativeKey($restored))->toBe(observeAppendAfterNegativeKey($source));
})->with([
    'empty' => [[]],
    'string keys' => [['key' => 'kept']],
    'existing negative key' => [[-1 => 'kept']],
]);
