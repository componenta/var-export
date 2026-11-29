<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\ClosurePayloadAttribute;
use Componenta\VarExport\Tests\Fixture\DefaultConstructionProbe;
use Componenta\VarExport\VarExport;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('preserves literal closure attributes when the application restricts PCRE backtracking', function (
    string $arguments,
    array $expected,
    bool $parameter,
    int $limit,
): void {
    $attribute = '#[\\' . ClosurePayloadAttribute::class . $arguments . ']';
    $source = '<?php declare(strict_types=1); return ' . ($parameter
        ? 'static fn (' . $attribute . ' int $value = 42): int => $value;'
        : $attribute . ' static fn (int $value = 42): int => $value;');
    $path = createTemporaryPhpFile('componenta-attribute-pcre-', $source);

    try {
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        $baseline = $exporter->export($original);
        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        try {
            $expression = $exporter->export($original);
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        $restored = evaluateClosureExpression($expression);
        $reflection = new ReflectionFunction($restored);
        $attributes = $parameter
            ? $reflection->getParameters()[0]->getAttributes(ClosurePayloadAttribute::class)
            : $reflection->getAttributes(ClosurePayloadAttribute::class);

        expect($expression)->toBe($baseline)
            ->and($restored())->toBe(42)
            ->and($attributes)->toHaveCount(1)
            ->and($attributes[0]->getArguments())->toBe($expected);
    } finally {
        unlink($path);
    }
})->with([
    'no arguments' => ['', []],
    'positional literal with separator' => ['("left = right")', ['left = right']],
    'named literal with separator' => ['(value: "left = right")', ['value' => 'left = right']],
    'keyword and non-ASCII labels' => ['(new: 7, значение: 42)', ['new' => 7, 'значение' => 42]],
    'nested array' => ['([1, "x = y"])', [[1, 'x = y']]],
])->with([false, true])->with([0, 1]);

it('does not evaluate stale object-valued attributes when PCRE backtracking is restricted', function (bool $parameter): void {
    $source = static function (string $argument) use ($parameter): string {
        $attribute = '#[\\' . ClosurePayloadAttribute::class . '(value: ' . $argument . ')]';

        return '<?php declare(strict_types=1); return ' . ($parameter
            ? 'static fn (' . $attribute . ' int $value = 42): int => $value;'
            : $attribute . ' static fn (int $value = 42): int => $value;');
    };
    $path = createTemporaryPhpFile(
        'componenta-unsafe-attribute-pcre-',
        $source('new \\' . DefaultConstructionProbe::class . '()'),
    );
    DefaultConstructionProbe::$constructions = 0;

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, $source('42'));
        $current = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        $exporter->export($current);

        $previous = ini_set('pcre.backtrack_limit', '0');
        try {
            expect(fn (): string => $exporter->export($original))
                ->toThrow(ExportException::class, 'without executing user code');
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        expect(DefaultConstructionProbe::$constructions)->toBe(0)
            ->and(evaluateClosureExpression($exporter->export($current))())->toBe(42);
    } finally {
        DefaultConstructionProbe::$constructions = 0;
        unlink($path);
    }
})->with([false, true]);
