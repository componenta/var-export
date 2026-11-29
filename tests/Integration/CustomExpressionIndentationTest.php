<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Closure;
use Componenta\VarExport\ArrayExporter;
use Componenta\VarExport\Tests\Double\CallbackExporter;
use Componenta\VarExport\VarExport;
use ReflectionFunction;
use stdClass;

use function Componenta\VarExport\Tests\Support\evaluateArrayExpression;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;

it('preserves PHP mode switches and inline output in a custom nested expression', function (string $expression): void {
    $marker = new stdClass();
    $chain = new VarExport(
        new CallbackExporter(static fn (mixed $value): ?string => $value === $marker ? $expression : null),
        new ArrayExporter(),
    );
    $root = evaluateClosureExpression($chain->export($marker));
    $nested = evaluateArrayExpression($chain->export([$marker]))[0];

    expect($nested)->toBeInstanceOf(Closure::class);
    if (!$nested instanceof Closure) {
        throw new \LogicException('Expected the custom expression to return a closure.');
    }

    $output = static function (Closure $closure): string {
        ob_start();
        try {
            $closure();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    };

    expect($output($root))->toBe("a\nb")
        ->and($output($nested))->toBe($output($root));
})->with([
    'ordinary tags' => ["static function () { ?>a\nb<?php }"],
    'short echo tag' => ["static function () { ?>a\n<?= 'b' ?><?php }"],
]);

it('preserves reflection-visible doc comments in a custom nested expression', function (): void {
    $marker = new stdClass();
    $expression = <<<'PHP'
/**
 * Keep this comment verbatim.
 */
static function (): int {
    return 42;
}
PHP;
    $chain = new VarExport(
        new CallbackExporter(static fn (mixed $value): ?string => $value === $marker ? $expression : null),
        new ArrayExporter(),
    );
    $root = evaluateClosureExpression($chain->export($marker));
    $nested = evaluateArrayExpression($chain->export([$marker]))[0];

    if (!$nested instanceof Closure) {
        throw new \LogicException('Expected the custom expression to return a closure.');
    }

    expect($nested())->toBe(42)
        ->and((new ReflectionFunction($nested))->getDocComment())
        ->toBe((new ReflectionFunction($root))->getDocComment());
});
