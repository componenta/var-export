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
