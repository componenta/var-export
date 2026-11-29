<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\ClosureMarker;
use Componenta\VarExport\Tests\Fixture\ClosurePayloadAttribute;
use Componenta\VarExport\VarExport;
use LogicException;
use PhpParser\Error as ParserError;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

/** @param Closure(): mixed $operation */
function sourceDiagnostic(Closure $operation): ExportException
{
    try {
        $operation();
    } catch (ExportException $error) {
        return $error;
    }

    throw new LogicException('Expected a source-related export error.');
}

it('reports exact source locations and structured context for source resolution failures', function (
    string $replacement,
    string $message,
    ?int $candidateCount,
    bool $parseError,
): void {
    $source = "<?php\ndeclare(strict_types=1);\nreturn static fn (int \$value = 1): int => \$value;";
    $path = createTemporaryPhpFile('componenta-source-diagnostics-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        $before = $exporter->export($original);
        overwriteFile($path, "<?php\ndeclare(strict_types=1);\n" . $replacement);

        $error = sourceDiagnostic(static fn () => $exporter->export($original));
        $context = ['filename' => $path];
        if (!$parseError) {
            $context['line'] = 3;
            if ($candidateCount !== null) {
                $context['candidates'] = $candidateCount;
            }
        }

        expect($error->getMessage())->toContain($message)
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(3)
            ->and($error->context)->toBe($context);
        if ($parseError) {
            expect($error->getPrevious())->toBeInstanceOf(ParserError::class);
        } else {
            expect($error->getPrevious())->toBeNull();
        }

        overwriteFile($path, $source);
        expect($exporter->export($original))->toBe($before)
            ->and(evaluateClosureExpression($before)())->toBe(1);
    } finally {
        unlink($path);
    }
})->with([
    'missing source expression' => ['return 42;', 'found 0', 0, false],
    'changed signature' => ['return static fn (string $value = "1"): string => $value;', 'no longer matches', null, false],
    'ambiguous source' => ['return [static fn (int $value = 1): int => 1, static fn (int $value = 1): int => 2];', 'found 2', 2, false],
    'unparseable source' => ['return static fn (', 'Cannot parse closure source file', null, true],
]);

it('retains the first unverifiable candidate as the cause of an ambiguity error', function (): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $path = createTemporaryPhpFile(
        'componenta-ambiguous-cause-',
        "<?php\ndeclare(strict_types=1);\nreturn ["
        . '#[' . $attribute . '(2)] static fn (int $value = 1 + 1): int => 11, '
        . '#[' . $attribute . '(2)] static fn (int $value = 2): int => 22, '
        . '#[' . $attribute . '(1 + 1)] static fn (int $value = 2): int => 33];',
    );

    try {
        $closures = require $path;
        if (!is_array($closures) || !($closures[1] ?? null) instanceof Closure) {
            throw new LogicException('Expected the middle closure.');
        }

        $closure = $closures[1];
        $error = sourceDiagnostic(static fn () => VarExport::withDefaults()->export($closure));
        $cause = $error->getPrevious();

        expect($error->getMessage())->toContain('ambiguous')
            ->and($error->context)->toBe(['filename' => $path, 'line' => 3])
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(3)
            ->and($cause)->toBeInstanceOf(ExportException::class);
        if (!$cause instanceof ExportException) {
            throw new LogicException('Expected a metadata verification cause.');
        }

        expect($cause->context)->toBe([
            'reason' => 'parameter default for $value cannot be verified without executing user code',
        ])
            ->and($cause->getFile())->toBe($path)
            ->and($cause->getLine())->toBe(3);
    } finally {
        unlink($path);
    }
});

it('reports the original external tick declaration instead of the closure line', function (string $directive): void {
    $path = createTemporaryPhpFile(
        'componenta-ticks-diagnostic-',
        "<?php\ndeclare(strict_types=1);\n" . $directive . "\nreturn static fn (): int => 42;",
    );

    try {
        $closure = requireClosureFile($path);
        $error = sourceDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

        expect($error->context)->toBe([
            'reason' => 'declare(ticks) cannot be preserved outside the closure expression',
        ])
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(3);
    } finally {
        unlink($path);
    }
})->with(['declare(ticks=1);', 'declare(TICKS=2);']);

it('preserves coercive compilation when the provider omits strict_types entirely', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-implicit-coercive-',
        '<?php return static fn (): int => "42";',
    );
    $target = null;

    try {
        $closure = requireClosureFile($path);
        $expression = VarExport::withDefaults()->export($closure);
        $target = createTemporaryPhpFile('componenta-coercive-artifact-', '<?php return ' . $expression . ';');

        expect($closure())->toBe(42)
            ->and(requireClosureFile($target)())->toBe(42);

        $error = sourceDiagnostic(static fn () => evaluateClosureExpression($expression));
        expect($error->context)->toBe(['source_strict_types' => false, 'target_strict_types' => true])
            ->and($error->getMessage())->toContain('strict_types');
    } finally {
        unlink($path);
        if ($target !== null) {
            unlink($target);
        }
    }
});

it('rejects a different lexical owner even when the original name begins with the replacement name', function (string $kind): void {
    $suffix = bin2hex(random_bytes(8));
    $source = static fn (string $name): string => match ($kind) {
        'function' => '<?php declare(strict_types=1); function ' . $name
            . '(): \Closure { return static fn (): int => 42; } return ' . $name . '();',
        'method' => '<?php declare(strict_types=1); class ComponentaOwner' . $suffix
            . ' { public static function ' . $name . '(): \Closure { return static fn (): int => 42; } }'
            . ' return ComponentaOwner' . $suffix . '::' . $name . '();',
        'hook' => '<?php declare(strict_types=1); class ComponentaOwner' . $suffix
            . ' { public \Closure $' . $name . ' { get => static fn (): int => 42; } }'
            . ' return (new ComponentaOwner' . $suffix . '())->' . $name . ';',
        default => throw new LogicException('Unknown owner kind.'),
    };
    $short = 'provider' . $suffix;
    $path = createTemporaryPhpFile('componenta-lexical-prefix-', $source($short . 'Extended'));

    try {
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        expect(evaluateClosureExpression($exporter->export($original))())->toBe(42);

        overwriteFile($path, $source($short));
        $error = sourceDiagnostic(static fn () => $exporter->export($original));

        expect($error->getMessage())->toContain('no longer matches')
            ->and($error->context)->toBe(['filename' => $path, 'line' => 1]);
    } finally {
        unlink($path);
    }
})->with(['function', 'method', 'hook']);

it('rejects a closure moved from a named function into file scope', function (): void {
    $name = 'componentaNamedProvider' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-file-owner-',
        '<?php declare(strict_types=1); function ' . $name . '(): \Closure { return static fn (): int => 42; } return ' . $name . '();',
    );

    try {
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        expect(evaluateClosureExpression($exporter->export($original))())->toBe(42);

        overwriteFile($path, '<?php declare(strict_types=1); return static fn (): int => 42;');
        expect(fn (): string => $exporter->export($original))
            ->toThrow(ExportException::class, 'no longer matches');
    } finally {
        unlink($path);
    }
});

it('retains the first unverifiable attribute diagnostic in declaration order', function (): void {
    $first = '\\' . ClosureMarker::class;
    $second = '\\' . ClosurePayloadAttribute::class;
    $path = createTemporaryPhpFile(
        'componenta-attribute-first-failure-',
        "<?php\ndeclare(strict_types=1);\nreturn "
        . '#[' . $first . '("a" . "b")] #[' . $second . '(1 + 1)] static fn (): int => 42;',
    );

    try {
        $closure = requireClosureFile($path);
        $error = sourceDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

        expect($error->context)->toBe([
            'reason' => 'attribute arguments for "' . ClosureMarker::class . '" cannot be verified safely',
        ])
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(3)
            ->and($error->getPrevious())->toBeNull();
    } finally {
        unlink($path);
    }
});

it('does not count enclosing closure scopes beyond a named callable owner', function (string $kind): void {
    $name = 'ComponentaNestedOwner' . bin2hex(random_bytes(8));
    $declaration = match ($kind) {
        'function' => 'function ' . $name . '(): \Closure { return static fn (): int => 42; } return ' . $name . '();',
        'method' => 'class ' . $name . ' { public static function make(): \Closure { return static fn (): int => 42; } } return ' . $name . '::make();',
        default => throw new LogicException('Unknown lexical owner kind.'),
    };
    $path = createTemporaryPhpFile(
        'componenta-nested-lexical-owner-',
        '<?php declare(strict_types=1); return (static function (): \Closure { ' . $declaration . ' })();',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        expect($original())->toBe(42)
            ->and($restored())->toBe(42);
    } finally {
        unlink($path);
    }
})->with(['function', 'method']);

it('preserves the first unverifiable metadata diagnostic across parameters and closure attributes', function (
    string $firstDefault,
    string $body,
    array $expectedContext,
): void {
    $attribute = '\\' . ClosurePayloadAttribute::class;
    $path = createTemporaryPhpFile(
        'componenta-metadata-order-',
        "<?php\ndeclare(strict_types=1);\nreturn "
        . '#[' . $attribute . '(4 + 4)] static fn ('
        . '#[' . $attribute . '(2 + 2)] int $first = ' . $firstDefault
        . ', int $second = 3 + 3): mixed => ' . $body . ';',
    );

    try {
        $closure = requireClosureFile($path);
        $error = sourceDiagnostic(static fn () => VarExport::withDefaults()->export($closure));

        expect($error->context)->toBe($expectedContext)
            ->and($error->getFile())->toBe($path)
            ->and($error->getLine())->toBe(3);
    } finally {
        unlink($path);
    }
})->with([
    'capture failure before metadata' => [
        '1 + 1',
        '$missing',
        ['reason' => 'missing required arrow captures'],
    ],
    'default failure before attribute and later default' => [
        '1 + 1',
        '42',
        ['reason' => 'parameter default for $first cannot be verified without executing user code'],
    ],
    'parameter attribute failure before later default and closure attribute' => [
        '2',
        '42',
        ['reason' => 'attribute arguments for "' . ClosurePayloadAttribute::class . '" cannot be verified safely'],
    ],
]);
