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
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('does not choose a different same-line closure with an equivalent nullable runtime signature', function (
    string $implicit,
    string $explicit,
    string $default,
): void {
    $path = createTemporaryPhpFile(
        'componenta-nullable-ambiguity-',
        '<?php declare(strict_types=1); return [static fn (' . $implicit . ' $value = '
        . $default . '): int => 11, static fn (' . $explicit . ' $value = null): int => 22];',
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

        $first = new ReflectionFunction($closures[0]);
        $second = new ReflectionFunction($closures[1]);
        expect((string) $first->getParameters()[0]->getType())->toBe((string) $second->getParameters()[0]->getType())
            ->and($first->getStartLine())->toBe($second->getStartLine())
            ->and($first->getEndLine())->toBe($second->getEndLine())
            ->and($closures[0]())->toBe(11)
            ->and($closures[1]())->toBe(22);

        $exporter = VarExport::withDefaults();
        expect(fn (): string => $exporter->export($closures[0]))->toThrow(ExportException::class)
            ->and(fn (): string => $exporter->export($closures[1]))->toThrow(ExportException::class);

        expect($deprecations === [])->toBeFalse();
        foreach ($deprecations as $message) {
            expect(str_contains($message, 'Implicitly marking parameter'))->toBeTrue();
        }
    } finally {
        restore_error_handler();
        unlink($path);
    }
})->with([
    'named' => ['string', '?string', 'null'],
    'union' => ['string|int', 'string|int|null', 'null'],
    'intersection' => ['\Countable&\Iterator', '(\Countable&\Iterator)|null', 'null'],
    'folded null' => ['string', '?string', 'true ? null : null'],
]);

it('preserves implicitly nullable literal defaults and the original runtime parameter type', function (string $type): void {
    $path = createTemporaryPhpFile(
        'componenta-implicit-nullable-',
        '<?php declare(strict_types=1); return static fn (' . $type . ' $value = null): mixed => $value;',
    );
    $deprecations = [];
    set_error_handler(static function (int $severity, string $message) use (&$deprecations): true {
        $deprecations[] = $message;

        return true;
    }, E_DEPRECATED);

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $parameter = new ReflectionFunction($restored)->getParameters()[0];

        expect($original())->toBeNull()
            ->and($restored())->toBeNull()
            ->and($restored(null))->toBeNull()
            ->and($parameter->allowsNull())->toBeTrue()
            ->and((string) $parameter->getType())->toBe((string) (new ReflectionFunction($original))->getParameters()[0]->getType());

        expect(count($deprecations))->toBeGreaterThanOrEqual(2);
        foreach ($deprecations as $message) {
            expect(str_contains($message, 'Implicitly marking parameter'))->toBeTrue();
        }
    } finally {
        restore_error_handler();
        unlink($path);
    }
})->with(['string', 'string|int', '\Countable&\Iterator', 'iterable']);
