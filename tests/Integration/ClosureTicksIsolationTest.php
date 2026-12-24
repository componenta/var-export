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
    'ticks enabled after reset' => ['declare(strict_types=1, ticks=0, ticks=1);'],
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

it('preserves tick-free closures when external tick directives do not affect their declaration', function (
    string $source,
): void {
    $path = createTemporaryPhpFile(
        'componenta-ticks-lexical-boundary-',
        '<?php declare(strict_types=1); ' . str_replace(
            '{closure}',
            'static function (): int { $value = 41; return $value + 1; }',
            $source,
        ),
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        // Native invocation is the independent oracle for compiler state.
        expect(invokeWithTicks($original))->toBe([42, 0])
            ->and(invokeWithTicks($restored))->toBe([42, 0]);
    } finally {
        unlink($path);
    }
})->with([
    'later semicolon declaration' => ['return {closure}; declare(ticks=1);'],
    'earlier unrelated scoped declaration' => ['declare(ticks=1) { $unused = 1; } return {closure};'],
    'reset before declaration' => ['declare(ticks=1); declare(ticks=0); return {closure};'],
    'reset within combined declaration' => ['declare(ticks=1, ticks=0); return {closure};'],
    'reset inside scoped declaration' => ['declare(ticks=1) { declare(ticks=0); return {closure}; }'],
    'nested declaration scoped to previous block' => ['declare(ticks=0) { declare(ticks=1); $unused = 1; } return {closure};'],
]);

it('rejects an enclosing scoped tick declaration regardless of native tick inheritance', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-active-scoped-ticks-',
        "<?php\ndeclare(strict_types=1);\ndeclare(ticks=1) {\n"
        . "return static function (): int { \$value = 41; return \$value + 1; };\n}",
    );

    try {
        $original = requireClosureFile($path);
        $result = invokeWithTicks($original);
        expect($result[0])->toBe(42);
        if (PHP_VERSION_ID >= 80600) {
            expect($result[1])->toBe(0);
        } else {
            expect($result[1])->toBeGreaterThan(0);
        }

        $caught = null;
        try {
            VarExport::withDefaults()->export($original);
        } catch (ExportException $error) {
            $caught = $error;
        }

        if (!$caught instanceof ExportException) {
            throw new LogicException('Expected an active external tick declaration to be rejected.');
        }

        expect($caught->context)->toBe(['reason' => 'declare(ticks) cannot be preserved outside the closure expression'])
            ->and($caught->getFile())->toBe($path)
            ->and($caught->getLine())->toBe(3);
    } finally {
        unlink($path);
    }
});

it('reports the original source position of an unsupported external compiler directive', function (): void {
    $source = "<?php\ndeclare(strict_types=1);\n\nreturn static fn (): int => 42;";
    $path = createTemporaryPhpFile('componenta-unsupported-directive-', $source);

    try {
        $closure = requireClosureFile($path);
        expect($closure())->toBe(42);

        // Keep the runtime closure's source location intact while changing
        // the provider. The exporter must not silently discard the directive.
        $changed = str_replace("\n\n", "\ndeclare(encoding='UTF-8');\n", $source);
        if (file_put_contents($path, $changed) === false) {
            throw new LogicException('Cannot update the closure provider.');
        }

        $caught = null;
        try {
            VarExport::withDefaults()->export($closure);
        } catch (ExportException $error) {
            $caught = $error;
        }

        if (!$caught instanceof ExportException) {
            throw new LogicException('Expected an unsupported compiler directive to be rejected.');
        }

        expect($caught->context)->toBe(['reason' => 'declare(encoding) cannot be preserved outside the closure expression'])
            ->and($caught->getFile())->toBe($path)
            ->and($caught->getLine())->toBe(3);
    } finally {
        unlink($path);
    }
});
