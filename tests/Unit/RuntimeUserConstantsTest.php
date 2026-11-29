<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ClosureLiteralValueMatcher;
use Componenta\VarExport\Internal\RuntimeUserConstants;

it('recognizes user constants with PHP namespace casing and a case-sensitive final identifier', function (
    string $reference,
    bool $expected,
): void {
    $names = [
        'outer\inner\VALUE' => true,
        'GLOBAL_VALUE' => true,
    ];

    expect(RuntimeUserConstants::contains($names, $reference))->toBe($expected);
})->with([
    ['Outer\Inner\VALUE', true],
    ['\OUTER\INNER\VALUE', true],
    ['outer\inner\value', false],
    ['outer\other\VALUE', false],
    ['GLOBAL_VALUE', true],
    ['\GLOBAL_VALUE', true],
    ['global_value', false],
    ['Outer\GLOBAL_VALUE', false],
    ['VALUE', false],
]);

it('accounts for the possible global fallback when reflection omits lookup flags', function (
    string $reference,
    bool $expected,
): void {
    $names = [
        'outer\inner\VALUE' => true,
        'GLOBAL_VALUE' => true,
    ];

    expect(RuntimeUserConstants::mayResolveToUserConstant($names, $reference))->toBe($expected);
})->with([
    ['Other\Namespace\GLOBAL_VALUE', true],
    ['\Other\Namespace\GLOBAL_VALUE', true],
    ['GLOBAL_VALUE', true],
    ['Outer\Inner\VALUE', true],
    ['Other\VALUE', false],
    ['Other\global_value', false],
    ['XGLOBAL_VALUE', false],
    ['namespace\GLOBAL_VALUE', true],
    ['namespace\UNKNOWN_VALUE', false],
    ['Unknown', false],
    ['\Unknown', false],
]);

it('reads the names of newly declared user constants without converting their values', function (): void {
    $suffix = strtoupper(bin2hex(random_bytes(8)));
    $namespace = 'ComponentaMutation_' . $suffix;
    $global = 'COMPONENTA_MUTATION_' . $suffix;
    $before = RuntimeUserConstants::names();
    $probe = new class () {
        public int $calls = 0;

        public function __toString(): string
        {
            ++$this->calls;

            return 'unexpected';
        }
    };

    expect(define($namespace . '\ObjectValue', $probe))->toBeTrue()
        ->and(define($global, [$probe]))->toBeTrue();

    $after = RuntimeUserConstants::names();
    expect(RuntimeUserConstants::contains($before, $global))->toBeFalse()
        ->and($after[strtolower($namespace) . '\ObjectValue'] ?? null)->toBeTrue()
        ->and($after[$global] ?? null)->toBeTrue()
        ->and(RuntimeUserConstants::contains($after, strtoupper($namespace) . '\ObjectValue'))->toBeTrue()
        ->and(RuntimeUserConstants::contains($after, $namespace . '\objectvalue'))->toBeFalse()
        ->and($probe->calls)->toBe(0);

    foreach ([
        $global . '[0] . ""',
        '[true, false, null, ' . $global . '[0] . ""]',
        '\\' . $global . '[0] . ""',
        'UnrelatedNamespace\\' . $global . '[0] . ""',
        'namespace\\' . $global . '[0] . ""',
        $namespace . '\ObjectValue . ""',
        '\\' . strtoupper($namespace) . '\ObjectValue . ""',
    ] as $expression) {
        expect(ClosureLiteralValueMatcher::reflectionExpressionMayExecute($expression))->toBeTrue();
    }

    expect(ClosureLiteralValueMatcher::reflectionExpressionMayExecute("'" . $global . "'"))->toBeFalse()
        ->and($probe->calls)->toBe(0);
});

it('does not evaluate reflected expression syntax to determine whether it may execute', function (
    string $expression,
    bool $expected,
): void {
    expect(ClosureLiteralValueMatcher::reflectionExpressionMayExecute($expression))->toBe($expected);
})->with([
    ['new \stdClass()', true],
    ['[1, new \stdClass()]', true],
    ['[true, false, null, new \stdClass()]', true],
    ['[TRUE, FALSE, NULL, \stdClass::class]', true],
    ['\stdClass::class', true],
    ['[true, false, null, 1.5, -2]', false],
    ['"new \stdClass()"', false],
    ["'Class::VALUE'", false],
    ['TrUe', false],
    ['FaLsE', false],
    ['NuLl', false],
    ['1 + 2', false],
]);
