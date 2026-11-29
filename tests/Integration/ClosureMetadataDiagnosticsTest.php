<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\ClosurePayloadAttribute;
use Componenta\VarExport\VarExport;
use ErrorException;
use LogicException;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('rejects runtime metadata that would warn or deprecate instead of calling the application error handler', function (
    string $location,
    string $runtime,
    string $replacement,
    int $severity,
    string $diagnostic,
    mixed $expected,
): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $source = static fn (string $value): string => "<?php\ndeclare(strict_types=1);\n" . match ($location) {
        'default' => 'return static fn (mixed $value = ' . $value . '): int => 42;',
        'closure attribute' => 'return #[' . $attribute . '(' . $value . ')] static fn (): int => 42;',
        'parameter attribute' => 'return static fn (#[' . $attribute . '(' . $value . ')] mixed $value): int => 42;',
        default => throw new LogicException('Unknown metadata location.'),
    };
    $path = createTemporaryPhpFile('componenta-metadata-diagnostic-', $source($runtime));
    $exporter = VarExport::withDefaults();
    $applicationDiagnostics = [];

    set_error_handler(static function (int $level, string $message) use (&$applicationDiagnostics): true {
        $applicationDiagnostics[] = [$level, $message];

        return true;
    });

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, $source($replacement));
        $caught = null;
        try {
            $exporter->export($original);
        } catch (ExportException $error) {
            $caught = $error;
        }

        // The stale expression may have the same final value, but must
        // never be accepted if computing that value emits a diagnostic.
        expect($applicationDiagnostics)->toBe([])
            ->and($caught)->toBeInstanceOf(ExportException::class);
        if (!$caught instanceof ExportException) {
            throw new LogicException('Expected unsafe runtime metadata to be rejected.');
        }

        $previous = $caught->getPrevious();
        expect($previous)->toBeInstanceOf(ErrorException::class)
            ->and($caught->getFile())->toBe($path)
            ->and($caught->getLine())->toBe(3)
            ->and($caught->context)->toBe($location === 'default'
                ? ['parameter' => 'value']
                : ['attribute' => ClosurePayloadAttribute::class]);
        if (!$previous instanceof ErrorException) {
            throw new LogicException('Expected the native diagnostic as the exception cause.');
        }

        expect($previous->getSeverity())->toBe($severity)
            ->and($previous->getMessage())->toContain($diagnostic);

        // A failure must not leave a temporary handler installed or poison
        // the cache. Check both the caller's handler and a fresh closure.
        trigger_error('application handler restored', E_USER_WARNING);
        expect($applicationDiagnostics)->toBe([[E_USER_WARNING, 'application handler restored']]);

        $restored = evaluateClosureExpression($exporter->export(requireClosureFile($path)));
        $reflection = new ReflectionFunction($restored);
        $metadata = match ($location) {
            'default' => $reflection->getParameters()[0]->getDefaultValue(),
            'closure attribute' => $reflection->getAttributes(ClosurePayloadAttribute::class)[0]->getArguments()[0],
            'parameter attribute' => $reflection->getParameters()[0]->getAttributes(ClosurePayloadAttribute::class)[0]->getArguments()[0],
            default => throw new LogicException('Unknown metadata location.'),
        };

        expect($metadata)->toBe($expected)
            ->and($restored(null))->toBe(42)
            ->and($applicationDiagnostics)->toHaveCount(1);
    } finally {
        restore_error_handler();
        unlink($path);
    }
})->with(['default', 'closure attribute', 'parameter attribute'])->with([
    'undefined array offset' => ['[1][2]', 'null', E_WARNING, 'Undefined array key 2', null],
    'lossy array key' => ['[1.5 => 8]', '[1 => 8]', E_DEPRECATED, 'loses precision', [1 => 8]],
]);

it('preserves supported null-key literals and does not invoke the caller error handler during export', function (): void {
    $literal = '[null => "value"]';
    $path = createTemporaryPhpFile(
        'componenta-null-key-inspection-',
        '<?php declare(strict_types=1); return #[\\' . ClosurePayloadAttribute::class . '(' . $literal . ')]'
        . ' static fn (array $value = ' . $literal . '): array => $value;',
    );
    $diagnostics = [];
    set_error_handler(static function (int $level, string $message) use (&$diagnostics): true {
        $diagnostics[] = [$level, $message];

        return true;
    });

    try {
        $original = requireClosureFile($path);
        $beforeExport = $diagnostics;
        $expression = VarExport::withDefaults()->export($original);

        expect($diagnostics)->toBe($beforeExport);

        trigger_error('handler after successful export', E_USER_WARNING);
        expect($diagnostics)->toBe([...$beforeExport, [E_USER_WARNING, 'handler after successful export']]);
        $beforeInvocation = count($diagnostics);

        $restored = evaluateClosureExpression($expression);
        expect($restored())->toBe(['' => 'value'])
            ->and((new ReflectionFunction($restored))->getAttributes(ClosurePayloadAttribute::class)[0]->getArguments())
            ->toBe([['' => 'value']]);

        $invocationDiagnostics = array_slice($diagnostics, $beforeInvocation);
        if (PHP_VERSION_ID >= 80500) {
            expect(count($invocationDiagnostics))->toBeGreaterThan(0);
            expect($invocationDiagnostics)->toBe(array_fill(
                0,
                count($invocationDiagnostics),
                [E_DEPRECATED, 'Using null as an array offset is deprecated, use an empty string instead'],
            ));
        } else {
            expect($invocationDiagnostics)->toBe([]);
        }
    } finally {
        restore_error_handler();
        unlink($path);
    }
});
