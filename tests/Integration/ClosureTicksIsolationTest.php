<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use LogicException;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

/** @return array{mixed, int} */
function invokeWithTicks(Closure $closure): array
{
    $ticks = 0;
    $handler = static function () use (&$ticks): void {
        ++$ticks;
    };
    register_tick_function($handler);

    try {
        $result = $closure();

        return [$result, $ticks];
    } finally {
        unregister_tick_function($handler);
    }
}

it('isolates unscoped tick declarations inside an exported closure from the rest of the generated file', function (): void {
    $body = 'static function (): int { declare(ticks=1); $value = 41; return $value + 1; }';
    $provider = createTemporaryPhpFile('componenta-ticks-provider-', '<?php declare(strict_types=1); return ' . $body . ';');
    $target = null;

    try {
        $original = requireClosureFile($provider);
        $expression = VarExport::withDefaults()->export($original);
        $target = createTemporaryPhpFile(
            'componenta-ticks-target-',
            '<?php declare(strict_types=1); return [' . $expression . ', static function (): int { $value = 41; return $value + 1; }];',
        );
        $closures = require $target;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected the generated file to return two closures.');
        }

        $expected = invokeWithTicks($original);
        expect($expected[1])->toBeGreaterThan(0)
            ->and(invokeWithTicks($closures[0]))->toBe($expected)
            ->and(invokeWithTicks($closures[1]))->toBe([42, 0]);
    } finally {
        unlink($provider);
        if ($target !== null) {
            unlink($target);
        }
    }
});

it('does not inherit ticks from the generated file when the source closure has no ticks', function (): void {
    $provider = createTemporaryPhpFile(
        'componenta-ticks-disabled-',
        '<?php declare(strict_types=1); return static function (): int { $value = 41; return $value + 1; };',
    );
    $target = null;

    try {
        $original = requireClosureFile($provider);
        $expression = VarExport::withDefaults()->export($original);
        $target = createTemporaryPhpFile(
            'componenta-ticks-enabled-',
            '<?php declare(strict_types=1); declare(ticks=1); return ' . $expression . ';',
        );

        expect(invokeWithTicks(requireClosureFile($target)))->toBe([42, 0]);
    } finally {
        unlink($provider);
        if ($target !== null) {
            unlink($target);
        }
    }
});

it('checks every compiler directive in a combined declaration', function (string $directive): void {
    $path = createTemporaryPhpFile(
        'componenta-combined-directive-',
        '<?php ' . $directive . ' return static fn (): int => 42;',
    );

    try {
        $closure = requireClosureFile($path);
        expect(fn (): string => VarExport::withDefaults()->export($closure))
            ->toThrow(ExportException::class, 'declare(ticks)');
    } finally {
        unlink($path);
    }
})->with([
    'strict first' => ['declare(strict_types=1, ticks=1);'],
    'ticks first' => ['declare(ticks=1, strict_types=1);'],
]);

it('accepts a combined strict declaration with ticks disabled and preserves invocation behavior', function (string $value): void {
    $path = createTemporaryPhpFile(
        'componenta-combined-zero-ticks-',
        '<?php declare(strict_types=1, ticks=' . $value
        . '); return static function (): int { $value = 41; return $value + 1; };',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect(invokeWithTicks($original))->toBe([42, 0])
            ->and(invokeWithTicks($restored))->toBe([42, 0]);
    } finally {
        unlink($path);
    }
})->with(['0', '0.0', '"0"']);
