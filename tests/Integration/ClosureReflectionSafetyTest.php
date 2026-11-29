<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\ClosurePayloadAttribute;
use Componenta\VarExport\Tests\Fixture\DefaultConstructionProbe;
use Componenta\VarExport\VarExport;
use LogicException;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('never constructs objects when a runtime default or attribute differs from the readable source', function (
    string $location,
    bool $nested,
): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $runtime = 'new \\' . DefaultConstructionProbe::class . '()';
    $replacement = '42';
    if ($nested) {
        // The quoted bytes test that parsing the Reflection representation
        // cannot accidentally hide the construction from the safety check.
        $runtime = '["\'", ' . $runtime . ']';
        $replacement = '["\'", ' . $replacement . ']';
    }

    $source = static fn (string $value): string => match ($location) {
        'default' => '<?php declare(strict_types=1); return static fn (mixed $value = ' . $value . '): int => 42;',
        'attribute' => '<?php declare(strict_types=1); return #[' . $attribute . '(' . $value . ')] static fn (): int => 42;',
        'parameter attribute' => '<?php declare(strict_types=1); return static fn (#[' . $attribute . '(' . $value . ')] mixed $value): int => 42;',
        default => throw new LogicException('Unknown metadata location.'),
    };
    $path = createTemporaryPhpFile('componenta-reflection-side-effects-', $source($runtime));
    $exporter = VarExport::withDefaults();
    DefaultConstructionProbe::$constructions = 0;

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, $source($replacement));
        expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class);
        expect(DefaultConstructionProbe::$constructions)->toBe(0);

        // A failed metadata check must not poison the exporter or its cache.
        $current = requireClosureFile($path);
        $restored = evaluateClosureExpression($exporter->export($current));
        $reflection = new ReflectionFunction($restored);
        $metadata = match ($location) {
            'default' => $reflection->getParameters()[0]->getDefaultValue(),
            'attribute' => $reflection->getAttributes(ClosurePayloadAttribute::class)[0]->newInstance()->value,
            'parameter attribute' => $reflection->getParameters()[0]->getAttributes(ClosurePayloadAttribute::class)[0]->newInstance()->value,
            default => throw new LogicException('Unknown metadata location.'),
        };
        expect($restored(null))->toBe(42)
            ->and($metadata)->toBe($nested ? ["'", 42] : 42)
            ->and(DefaultConstructionProbe::$constructions)->toBe(0);
    } finally {
        DefaultConstructionProbe::$constructions = 0;
        unlink($path);
    }
})->with(['default', 'attribute', 'parameter attribute'])->with([false, true]);

it('does not invoke autoloaders while checking stale class constant expressions in metadata', function (
    string $location,
): void {
    $class = 'ComponentaMissingReflectionClass' . bin2hex(random_bytes(8));
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $source = static fn (string $value): string => match ($location) {
        'default' => '<?php declare(strict_types=1); return static fn (mixed $value = [' . $value . ']): int => 42;',
        'attribute' => '<?php declare(strict_types=1); return #[' . $attribute . '([' . $value . '])] static fn (): int => 42;',
        'parameter attribute' => '<?php declare(strict_types=1); return static fn (#[' . $attribute . '([' . $value . '])] mixed $value): int => 42;',
        default => throw new LogicException('Unknown metadata location.'),
    };
    $path = createTemporaryPhpFile('componenta-reflection-autoload-', $source('\\' . $class . '::VALUE'));
    $attempts = [];
    $loader = static function (string $name) use (&$attempts, $class): void {
        if ($name === $class) {
            $attempts[] = $name;
        }
    };

    spl_autoload_register($loader);
    try {
        $original = requireClosureFile($path);
        overwriteFile($path, $source('42'));

        expect(fn (): string => VarExport::withDefaults()->export($original))->toThrow(ExportException::class);
        expect($attempts)->toBe([]);
    } finally {
        spl_autoload_unregister($loader);
        unlink($path);
    }
})->with(['default', 'attribute', 'parameter attribute']);

it('preserves the source location when an unsafe attribute cannot be verified without executing its argument', function (
    bool $parameter,
): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $argument = 'new \\' . DefaultConstructionProbe::class . '()';
    $annotation = '#[' . $attribute . '(' . $argument . ')]';
    $source = "<?php\ndeclare(strict_types=1);\nreturn " . ($parameter
        ? 'static fn (' . $annotation . ' mixed $value): int => 42;'
        : $annotation . ' static fn (): int => 42;');
    $path = createTemporaryPhpFile('componenta-unsafe-attribute-diagnostic-', $source);
    DefaultConstructionProbe::$constructions = 0;

    try {
        $original = requireClosureFile($path);

        try {
            VarExport::withDefaults()->export($original);
            throw new LogicException('Expected rejection of an object-valued attribute.');
        } catch (ExportException $error) {
            expect($error->getFile())->toBe($path)
                ->and($error->getLine())->toBe(3)
                ->and($error->context)->toBe([
                    'reason' => 'attribute arguments for "' . ClosurePayloadAttribute::class . '" cannot be verified without executing user code',
                ])
                ->and($error->getPrevious())->toBeNull();
        }

        expect(DefaultConstructionProbe::$constructions)->toBe(0);
    } finally {
        DefaultConstructionProbe::$constructions = 0;
        unlink($path);
    }
})->with([false, true]);
