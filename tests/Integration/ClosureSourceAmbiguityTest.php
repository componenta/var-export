<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\ClosureMarker;
use Componenta\VarExport\Tests\Fixture\ClosurePayloadAttribute;
use Componenta\VarExport\Tests\Fixture\DefaultConstructionProbe;
use Componenta\VarExport\VarExport;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;

it('does not select a different same-line closure when metadata cannot disambiguate a folded default', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-ambiguous-default-',
        '<?php declare(strict_types=1); return ['
        . 'static fn ($value = 1 + 1): int => 11, static fn ($value = 2): int => 22];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        expect($closures[0]())->toBe(11)
            ->and($closures[1]())->toBe(22)
            ->and(fn (): string => $exporter->export($closures[0]))->toThrow(ExportException::class, 'ambiguous')
            ->and(fn (): string => $exporter->export($closures[1]))->toThrow(ExportException::class, 'ambiguous');
    } finally {
        unlink($path);
    }
});

it('does not select a different same-line closure when metadata cannot disambiguate a folded attribute', function (): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $path = createTemporaryPhpFile(
        'componenta-ambiguous-attribute-',
        '<?php declare(strict_types=1); return [#[' . $attribute . '(1 + 1)] static fn (): int => 11, '
        . '#[' . $attribute . '(2)] static fn (): int => 22];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        expect(fn (): string => $exporter->export($closures[0]))->toThrow(ExportException::class, 'ambiguous')
            ->and(fn (): string => $exporter->export($closures[1]))->toThrow(ExportException::class, 'ambiguous');
    } finally {
        unlink($path);
    }
});

it('rules out a same-line candidate by independent capture metadata before checking defaults', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-distinct-captures-',
        '<?php declare(strict_types=1); $captured = 10; return ['
        . 'static fn ($value = 1 + 1): int => $value, '
        . 'static fn ($value = 2): int => $captured + $value];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected the second closure.');
        }

        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($closures[1]));
        expect($restored())->toBe(12);
    } finally {
        unlink($path);
    }
});

it('rules out a direct object attribute argument without evaluating it', function (): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $path = createTemporaryPhpFile(
        'componenta-distinct-attribute-',
        '<?php declare(strict_types=1); return [#[' . $attribute . '(new \stdClass())] static fn (): int => 11, '
        . '#[' . $attribute . '(2)] static fn (): int => 22];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected the second closure.');
        }

        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($closures[1]));
        expect($restored())->toBe(22);
    } finally {
        unlink($path);
    }
});

it('rules out an unverifiable candidate when a later attribute differs', function (): void {
    $payload = '\\' . ClosurePayloadAttribute::class;
    $marker = '\\' . ClosureMarker::class;
    $path = createTemporaryPhpFile(
        'componenta-independent-attributes-',
        '<?php declare(strict_types=1); return ['
        . '#[' . $payload . '(1 + 1)] #[' . $marker . '("first")] static fn (): int => 11, '
        . '#[' . $payload . '(2)] #[' . $marker . '("second")] static fn (): int => 22];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected the second closure.');
        }

        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($closures[1]));
        expect($restored())->toBe(22);
    } finally {
        unlink($path);
    }
});

it('rejects same-line arrows when a missing required capture cannot identify the original body', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-ambiguous-missing-capture-',
        '<?php declare(strict_types=1); return [static fn () => $missing, static fn () => 42];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        expect((new \ReflectionFunction($closures[0]))->getClosureUsedVariables())->toBe([])
            ->and((new \ReflectionFunction($closures[1]))->getClosureUsedVariables())->toBe([])
            ->and(fn (): string => $exporter->export($closures[0]))->toThrow(ExportException::class, 'ambiguous')
            ->and(fn (): string => $exporter->export($closures[1]))->toThrow(ExportException::class, 'ambiguous');
    } finally {
        unlink($path);
    }
});

it('can disambiguate an uncertain arrow capture by a different parameter default', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-missing-capture-distinct-default-',
        '<?php declare(strict_types=1); return [static fn ($value = 1) => $missing, static fn ($value = 2) => $value];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected the second closure.');
        }

        expect(evaluateClosureExpression(VarExport::withDefaults()->export($closures[1]))())->toBe(2);
    } finally {
        unlink($path);
    }
});

it('disambiguates object-valued and literal parameter attributes without constructing the object', function (): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $probe = '\\' . DefaultConstructionProbe::class;
    $path = createTemporaryPhpFile(
        'componenta-distinct-parameter-attributes-',
        '<?php declare(strict_types=1); return ['
        . 'static fn (#[' . $attribute . '(new ' . $probe . '())] mixed $value): int => 11, '
        . 'static fn (#[' . $attribute . '(2)] mixed $value): int => 22];',
    );
    DefaultConstructionProbe::$constructions = 0;

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[0] ?? null) instanceof Closure || !($closures[1] ?? null) instanceof Closure) {
            throw new \LogicException('Expected two closures.');
        }

        $exporter = VarExport::withDefaults();
        $restored = evaluateClosureExpression($exporter->export($closures[1]));
        $attribute = new \ReflectionFunction($restored)->getParameters()[0]->getAttributes(ClosurePayloadAttribute::class)[0];

        expect($restored(null))->toBe(22)
            ->and($attribute->getArguments())->toBe([2])
            ->and(fn (): string => $exporter->export($closures[0]))->toThrow(ExportException::class)
            ->and(DefaultConstructionProbe::$constructions)->toBe(0);
    } finally {
        DefaultConstructionProbe::$constructions = 0;
        unlink($path);
    }
});
