<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ClosurePrettyPrinter;
use LogicException;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;

it('round-trips every byte in interpolated and shell expression literals without executing a command', function (
    bool $shell,
    int $limit,
): void {
    $bytes = implode('', array_map(chr(...), range(0, 255)));
    $prefix = $bytes . '\\"';
    $suffix = '"\\' . $bytes;
    $parts = [
        new InterpolatedStringPart($prefix),
        new Variable('value'),
        new InterpolatedStringPart($suffix),
    ];
    $node = $shell ? new ShellExec($parts) : new InterpolatedString($parts);
    $printer = new ClosurePrettyPrinter();
    $baseline = $printer->prettyPrintExpr($node);

    $previous = ini_set('pcre.backtrack_limit', (string) $limit);
    try {
        $expression = $printer->prettyPrintExpr($node);
    } finally {
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    // Parse only: never execute a generated shell expression.
    $statements = (new ParserFactory())->createForHostVersion()->parse('<?php return ' . $expression . ';');
    $return = $statements[0] ?? null;
    if (!$return instanceof Return_
        || (!$return->expr instanceof ShellExec && !$return->expr instanceof InterpolatedString)
    ) {
        throw new LogicException('Expected a parsed interpolated expression.');
    }

    $actual = $return->expr->parts;
    if (count($actual) !== 3
        || !$actual[0] instanceof InterpolatedStringPart
        || !$actual[1] instanceof Variable
        || !$actual[2] instanceof InterpolatedStringPart
    ) {
        throw new LogicException('Expected two literal parts surrounding a variable.');
    }

    expect($expression)->toBe($baseline)
        ->and($return->expr::class)->toBe($node::class)
        ->and($actual[0]->value)->toBe($prefix)
        ->and($actual[1]->name)->toBe('value')
        ->and($actual[2]->value)->toBe($suffix);
})->with([false, true])->with([0, 1]);
