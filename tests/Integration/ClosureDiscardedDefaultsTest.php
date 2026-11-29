<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use ArgumentCountError;
use Closure;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use LogicException;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('rejects ambiguous same-line closures whose defaults are discarded before required parameters', function (
    string $first,
    string $second,
): void {
    $path = createTemporaryPhpFile(
        'componenta-discarded-default-ambiguity-',
        '<?php declare(strict_types=1); return [static fn (' . $first
        . '): int => 11, static fn (' . $second . '): int => 22];',
    );
    $deprecations = [];
    set_error_handler(static function (int $severity, string $message) use (&$deprecations): true {
        $deprecations[] = $message;

        return true;
    }, E_DEPRECATED);

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected two closures.');
        }

        $firstReflection = new ReflectionFunction($closures[0]);
        $secondReflection = new ReflectionFunction($closures[1]);
        expect($firstReflection->getStartLine())->toBe($secondReflection->getStartLine())
            ->and($firstReflection->getEndLine())->toBe($secondReflection->getEndLine())
            ->and($firstReflection->getNumberOfRequiredParameters())->toBe(2)
            ->and($secondReflection->getNumberOfRequiredParameters())->toBe(2)
            ->and($firstReflection->getParameters()[0]->isDefaultValueAvailable())->toBeFalse()
            ->and($secondReflection->getParameters()[0]->isDefaultValueAvailable())->toBeFalse()
            ->and($closures[0]('7', 2))->toBe(11)
            ->and($closures[1]('7', 2))->toBe(22);

        $exporter = VarExport::withDefaults();
        expect(fn (): string => $exporter->export($closures[0]))->toThrow(ExportException::class, 'found 2')
            ->and(fn (): string => $exporter->export($closures[1]))->toThrow(ExportException::class, 'found 2');

        expect(count($deprecations))->toBeGreaterThan(0);
    } finally {
        restore_error_handler();
        unlink($path);
    }
})->with([
    'untyped default' => ['$value = 42, int $required', '$value, int $required'],
    'typed default' => ['string $value = "default", int $required', 'string $value, int $required'],
    'implicitly nullable default' => ['string $value = null, int $required', '?string $value, int $required'],
    'explicitly nullable default' => ['?string $value = null, int $required', '?string $value, int $required'],
    'different discarded defaults' => ['$value = 42, int $required', '$value = 43, int $required'],
]);

it('preserves the effective required parameter count and trailing defaults of a single closure', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-discarded-default-portable-',
        '<?php declare(strict_types=1); return static fn (string $first = "ignored", int $required, int $last = 7): string => $first . ($required + $last);',
    );
    $deprecations = [];
    set_error_handler(static function (int $severity, string $message) use (&$deprecations): true {
        $deprecations[] = $message;

        return true;
    }, E_DEPRECATED);

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $reflection = new ReflectionFunction($restored);

        expect($reflection->getNumberOfRequiredParameters())->toBe(2)
            ->and($reflection->getParameters()[0]->isDefaultValueAvailable())->toBeFalse()
            ->and($reflection->getParameters()[2]->getDefaultValue())->toBe(7)
            ->and($restored('value', 2))->toBe('value9')
            ->and($restored('value', 2, 3))->toBe('value5')
            ->and(static fn () => $restored('value'))->toThrow(ArgumentCountError::class);

        expect(count($deprecations))->toBeGreaterThanOrEqual(2);
        foreach ($deprecations as $message) {
            expect(str_contains($message, 'Optional parameter'))->toBeTrue();
        }
    } finally {
        restore_error_handler();
        unlink($path);
    }
});
