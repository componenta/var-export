<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\Tests\Fixture\ClosureMarker;
use Componenta\VarExport\VarExport;
use LogicException;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateArrayExpression;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('preserves the exported closure doc comment byte for byte at the root and in arrays', function (
    string $source,
    string|false $expectedComment,
): void {
    $path = createTemporaryPhpFile(
        'componenta-closure-documentation-',
        '<?php declare(strict_types=1); $captured = 42; ' . $source,
    );
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        expect((new ReflectionFunction($original))->getDocComment())->toBe($expectedComment);
        $expression = $exporter->export($original);
        $root = evaluateClosureExpression($expression);
        $nested = evaluateArrayExpression($exporter->export(['closure' => [$original]]));
        $closures = $nested['closure'] ?? null;
        $closure = is_array($closures) ? ($closures[0] ?? null) : null;
        if (!$closure instanceof Closure) {
            throw new LogicException('Expected the restored array to contain a closure.');
        }

        expect($root())->toBe(42)
            ->and($closure())->toBe(42)
            ->and((new ReflectionFunction($root))->getDocComment())->toBe($expectedComment)
            ->and((new ReflectionFunction($closure))->getDocComment())->toBe($expectedComment)
            ->and($exporter->export($original))->toBe($expression);
    } finally {
        unlink($path);
    }
})->with([
    'block' => ['return /** block */ static function (): int { return 42; };', '/** block */'],
    'arrow' => ['return /** arrow */ static fn (): int => 42;', '/** arrow */'],
    'before assignment' => ['/** assigned */ $closure = static fn (): int => 42; return $closure;', '/** assigned */'],
    'capture and multiline' => ["return /** first\n * second\n */ static fn (): int => \$captured;", "/** first\n * second\n */"],
    'attributes' => ['return /** attributed */ #[\\' . ClosureMarker::class . '("marker")] static fn (): int => 42;', '/** attributed */'],
    'after keyword' => ['return static function /** after */ (): int { return 42; };', '/** after */'],
    'no doc comment' => ['return /* ordinary comment */ static fn (): int => 42;', false],
]);

it('preserves documentation attached directly to nested closure expressions', function (
    string $outer,
    string $inner,
    string|false $comment,
): void {
    $path = createTemporaryPhpFile(
        'componenta-nested-closure-doc-',
        '<?php declare(strict_types=1); return ' . str_replace('{inner}', $inner, $outer) . ';',
    );

    try {
        $original = requireClosureFile($path);
        $native = $original();
        if (!$native instanceof Closure) {
            throw new LogicException('Expected the original closure to return a nested closure.');
        }

        expect((new ReflectionFunction($native))->getDocComment())->toBe($comment)
            ->and($native())->toBe(42);

        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $nested = $restored();
        if (!$nested instanceof Closure) {
            throw new LogicException('Expected the restored closure to return a nested closure.');
        }

        expect($nested())->toBe(42)
            ->and((new ReflectionFunction($nested))->getDocComment())->toBe($comment)
            ->and((new ReflectionFunction($restored))->getDocComment())
            ->toBe((new ReflectionFunction($original))->getDocComment());
    } finally {
        unlink($path);
    }
})->with([
    'block factory' => ['static function (): \Closure { return {inner}; }'],
    'arrow factory' => ['static fn (): \Closure => {inner}'],
])->with([
    'block' => ['/** nested */ static function (): int { return 42; }', '/** nested */'],
    'arrow' => ['/** nested */ static fn (): int => 42', '/** nested */'],
    'multiline' => ["/** first\n * second\n */ static fn (): int => 42", "/** first\n * second\n */"],
    'no documentation' => ['static fn (): int => 42', false],
]);

it('keeps an outer runtime doc comment separate from undocumented nested closures', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-nested-doc-isolation-',
        '<?php declare(strict_types=1); return /** outer */ static fn (): \Closure => static fn (): int => 42;',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $nested = $restored();
        if (!$nested instanceof Closure) {
            throw new LogicException('Expected a nested closure.');
        }

        expect((new ReflectionFunction($restored))->getDocComment())->toBe('/** outer */')
            ->and((new ReflectionFunction($nested))->getDocComment())->toBeFalse()
            ->and($nested())->toBe(42);
    } finally {
        unlink($path);
    }
});


it('preserves documentation inherited from surrounding statements with either cold or warm source metadata', function (
    string $body,
    string $comment,
    int $limit,
    bool $warm,
): void {
    $path = createTemporaryPhpFile(
        'componenta-inherited-closure-documentation-',
        '<?php declare(strict_types=1); return static function (): \Closure { '
        . str_replace('{comment}', $comment, $body) . ' };',
    );

    try {
        $original = requireClosureFile($path);
        $native = $original();
        if (!$native instanceof Closure) {
            throw new LogicException('Expected a native nested closure.');
        }

        expect((new ReflectionFunction($native))->getDocComment())->toBe($comment)
            ->and($native())->toBe(42);

        $baseline = VarExport::withDefaults()->export($original);
        $exporter = VarExport::withDefaults();
        if ($warm) {
            $exporter->export($original);
        }

        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        try {
            $expression = $exporter->export($original);
            $configuredLimit = ini_get('pcre.backtrack_limit');
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        $restored = evaluateClosureExpression($expression);
        $nested = $restored();
        if (!$nested instanceof Closure) {
            throw new LogicException('Expected a restored nested closure.');
        }

        expect((new ReflectionFunction($nested))->getDocComment())->toBe($comment)
            ->and((new ReflectionFunction($restored))->getDocComment())
            ->toBe((new ReflectionFunction($original))->getDocComment())
            ->and($nested())->toBe($native())
            ->and($expression)->toBe($baseline)
            ->and($configuredLimit)->toBe((string) $limit);

        $array = evaluateArrayExpression($exporter->export([$original]));
        $factory = $array[0] ?? null;
        if (!$factory instanceof Closure || !($nested = $factory()) instanceof Closure) {
            throw new LogicException('Expected a nested closure restored from an array.');
        }
        expect((new ReflectionFunction($nested))->getDocComment())->toBe($comment)
            ->and($nested())->toBe(42);
    } finally {
        unlink($path);
    }
})->with([
    'assignment' => ['{comment} $nested = static fn (): int => 42; return $nested;'],
    'return' => ['{comment} return static fn (): int => 42;'],
    'array assignment' => ['{comment} $nested = [static fn (): int => 42]; return $nested[0];'],
])->with([
    'uneven indentation' => ["/** first\n         * second\n    */"],
    'CRLF and tabs' => ["/** first\r\n\t\t * second\r\n\t */"],
])->with([0, 1000000])->with([false, true]);
