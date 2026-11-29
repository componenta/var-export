<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ExpressionIndentation;

use function Componenta\VarExport\Tests\Support\evaluateExpression;

it('adds nesting indentation to PHP whitespace without changing literal string bytes', function (): void {
    $expression = <<<'PHP'
[
    "first
second",
    'third
fourth',
]
PHP;
    $expected = <<<'PHP'
[
            "first
second",
            'third
fourth',
        ]
PHP;

    expect(ExpressionIndentation::atDepth($expression, 0))->toBe($expression)
        ->and(ExpressionIndentation::atDepth($expression, 2))->toBe($expected)
        ->and(evaluateExpression($expected))->toBe(["first\nsecond", "third\nfourth"])
        ->and(evaluateExpression($expected))->toBe(evaluateExpression($expression));
});

it('leaves single-line expressions and PHP mode transitions unchanged at every nesting depth', function (
    string $expression,
): void {
    foreach ([0, 1, 3] as $depth) {
        expect(ExpressionIndentation::atDepth($expression, $depth))->toBe($expression);
    }
})->with([
    'single line' => ['[1, 2]'],
    'inline HTML' => ["static function () {\n?>literal\ntext<?php\n}"],
    'short echo' => ["static function () {\n?>\n<?= 'text' ?><?php\n}"],
    'no inline bytes between tags' => ["static function () {\n?><?php\nreturn 42;\n}"],
]);
