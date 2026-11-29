<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use Error;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function Componenta\VarExport\Tests\Support\evaluateArrayExpression;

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

it('preserves array contents pointer and append behavior or rejects a nonportable state', function (): void {
    $random = new Randomizer(new Mt19937(314159));
    $exporter = VarExport::withDefaults();
    $keys = [PHP_INT_MIN, PHP_INT_MAX, -10, -5, -1, 0, 1, 2, 8, 9, 'x', 'y', '01', ''];
    $accepted = 0;
    $rejected = 0;

    for ($case = 0; $case < 300; ++$case) {
        $source = [];
        $steps = $random->getInt(0, 15);
        for ($step = 0; $step < $steps; ++$step) {
            $key = $keys[$random->getInt(0, count($keys) - 1)];
            switch ($random->getInt(0, 4)) {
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
        $portable = key($literal) === $pointer && observeAppend($literal) === $append;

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
                ->and($exporter->export($source))->toBe($expression);
            ++$accepted;
        }

        expect($source)->toBe($before)
            ->and(key($source))->toBe($pointer)
            ->and(current($source))->toBe($current)
            ->and(observeAppend($source))->toBe($append);
    }

    expect($accepted)->toBeGreaterThan(0)
        ->and($rejected)->toBeGreaterThan(0);
});
