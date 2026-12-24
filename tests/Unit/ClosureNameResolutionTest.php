<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ClosureConstantLookup;
use Componenta\VarExport\Internal\ClosurePortabilityAnalyzer;
use LogicException;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;

it('leaves ordinary calls outside source-dependent constant metadata', function (): void {
    $source = <<<'PHP'
<?php
return static fn () => [
    strlen('catalog'),
    microtime(),
    $formatter('label'),
    defined('PHP_VERSION_ID'),
    defined(...['constant_name' => 'PHP_VERSION_ID']),
];
PHP;
    $nodes = (new ParserFactory())->createForHostVersion()->parse($source) ?? [];
    $calls = (new NodeFinder())->findInstanceOf($nodes, FuncCall::class);
    expect($calls)->toHaveCount(5);
    foreach ($calls as $index => $call) {
        expect(ClosureConstantLookup::name($call, [], true))->toBe($index < 3 ? null : 'PHP_VERSION_ID');
    }
});

it('qualifies the global builtin names in a plain parsed expression', function (): void {
    $parser = (new ParserFactory())->createForHostVersion();
    $nodes = $parser->parse('<?php return static fn () => [strlen("catalog"), PHP_VERSION_ID];') ?? [];
    $resolved = (new NodeTraverser(new ClosurePortabilityAnalyzer(__FILE__, 1, true)))->traverse($nodes);
    $finder = new NodeFinder();
    [$call] = $finder->findInstanceOf($resolved, FuncCall::class);
    [$constant] = $finder->findInstanceOf($resolved, ConstFetch::class);
    if (!$call->name instanceof FullyQualified || !$constant->name instanceof FullyQualified) {
        throw new LogicException('Expected explicit names for both global builtins.');
    }

    expect($call->name->toCodeString())->toBe('\strlen')
        ->and($constant->name->toCodeString())->toBe('\PHP_VERSION_ID');
});
