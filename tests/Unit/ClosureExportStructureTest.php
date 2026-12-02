<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Internal\ClosurePrettyPrinter;
use Componenta\VarExport\Internal\DetachedSyntaxCloner;
use Componenta\VarExport\Internal\ExportContext;
use Componenta\VarExport\Internal\UseVariableInliner;
use Componenta\VarExport\Internal\UseVariableValueNodeFactory;
use Componenta\VarExport\VarExport;
use LogicException;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

it('detaches resolved names for declarations in an ordinary parsed namespace', function (): void {
    $source = <<<'PHP'
<?php
namespace Catalog;

final class Item {}
function label(): string { return 'catalog'; }
const VERSION = 1;
PHP;
    $parser = (new ParserFactory())->createForHostVersion();
    $original = (new NodeTraverser(new NameResolver(), new ParentConnectingVisitor()))
        ->traverse($parser->parse($source) ?? []);
    $copy = (new NodeTraverser(new DetachedSyntaxCloner()))->traverse($original);
    expect($original[0])->toBeInstanceOf(Namespace_::class)
        ->and($copy[0])->toBeInstanceOf(Namespace_::class);
    if (!$original[0] instanceof Namespace_ || !$copy[0] instanceof Namespace_) {
        throw new LogicException('Expected a namespace declaration.');
    }

    foreach ($original[0]->stmts as $index => $declaration) {
        $detached = $copy[0]->stmts[$index];
        if (
            ($declaration instanceof Class_ && $detached instanceof Class_)
            || ($declaration instanceof Function_ && $detached instanceof Function_)
        ) {
            expect($detached->namespacedName?->toString())->toBe($declaration->namespacedName?->toString())
                ->and($detached->namespacedName)->not->toBe($declaration->namespacedName)
                ->and($detached->hasAttribute('parent'))->toBeFalse();
        } elseif ($declaration instanceof Const_ && $detached instanceof Const_) {
            expect($detached->consts[0]->namespacedName?->toString())
                ->toBe($declaration->consts[0]->namespacedName?->toString())
                ->and($detached->consts[0]->namespacedName)->not->toBe($declaration->consts[0]->namespacedName)
                ->and($detached->consts[0]->hasAttribute('parent'))->toBeFalse();
        }
    }
});

it('also detaches plain parsed declarations before namespace resolution', function (): void {
    $ast = (new ParserFactory())->createForHostVersion()->parse(
        "<?php final class Item {} function label(): string { return 'catalog'; } const VERSION = 1;",
    ) ?? [];
    $copy = (new NodeTraverser(new DetachedSyntaxCloner()))->traverse($ast);
    expect($copy[0])->not->toBe($ast[0])
        ->and($copy[1])->not->toBe($ast[1])
        ->and($copy[2])->not->toBe($ast[2]);
});

it('prints a documented closure as a readable canonical expression', function (): void {
    $ast = (new ParserFactory())->createForHostVersion()
        ->parse('<?php return /** Catalog label. */ static fn (): string => "catalog";') ?? [];
    $return = $ast[0] ?? null;
    if (!$return instanceof Return_ || $return->expr === null) {
        throw new LogicException('Expected a returned closure expression.');
    }

    expect((new ClosurePrettyPrinter())->prettyPrintExpr($return->expr))
        ->toBe('/** Catalog label. */ static fn(): string => "catalog"');
});

it('starts an export context at its root depth with the supplied callable', function (): void {
    $visits = [];
    /** @param list<int|string> $path */
    $context = new ExportContext(static function (mixed $value, int $depth, array $path) use (&$visits): string {
        $visits[] = [$value, $depth, $path];

        return 'label';
    });

    expect($context->depth)->toBe(0)
        ->and($context->exportChild('first item', 'original'))->toBe('label')
        ->and($context->exportChild('second item', 4))->toBe('label')
        ->and($visits)->toBe([['first item', 1, ['original']], ['second item', 1, [4]]]);
});

it('keeps a variable-free closure direct and gives a captured value an independent scope', function (): void {
    $parser = (new ParserFactory())->createForHostVersion();
    $nodes = $parser->parse('<?php return [static fn () => "direct", static fn () => $label];') ?? [];
    $arrows = (new NodeFinder())->findInstanceOf($nodes, ArrowFunction::class);
    [$plain, $capturing] = $arrows;
    $inliner = new UseVariableInliner();
    $exporter = VarExport::withDefaults();

    expect($inliner->inline($plain, [], 4, $exporter))->toBe($plain);
    $wrapped = $inliner->inline($capturing, ['label' => 'catalog'], 4, $exporter);
    expect($wrapped)->toBeInstanceOf(FuncCall::class);
    if (!$wrapped instanceof FuncCall || !$wrapped->name instanceof Closure) {
        throw new LogicException('Expected an independent closure to hold the captured values.');
    }

    expect($wrapped->name->static)->toBeTrue()
        ->and($wrapped->name->uses)->toBe([])
        ->and($wrapped->name->params)->toBe([]);
    $returned = $wrapped->name->stmts[1];
    if (!$returned instanceof Return_) {
        throw new LogicException('Expected the setup to return the original closure expression.');
    }
    expect($returned->expr)->toBe($capturing);
});

it('counts capture depth from the root and accepts leaves at the exact limit', function (): void {
    $parser = (new ParserFactory())->createForHostVersion();
    $exporter = VarExport::withDefaults();
    $literal = UseVariableValueNodeFactory::fromValue('title', 'name', 0, $exporter, $parser);
    expect($literal)->toBeInstanceOf(String_::class);
    if (!$literal instanceof String_) {
        throw new LogicException('Expected a scalar capture expression.');
    }

    expect($literal->value)->toBe('title')
        ->and(static fn () => UseVariableValueNodeFactory::fromValue(['title'], 'name', 0, $exporter, $parser))
        ->toThrow(ExportException::class, 'depth');
});

it('reports an ordinary unsupported capture and preserves caller ownership of its stream', function (): void {
    $stream = fopen('php://temp', 'w+b');
    if (!is_resource($stream)) {
        throw new LogicException('Could not create the local stream.');
    }

    try {
        $closure = static fn () => $stream;

        expect(static fn () => VarExport::withDefaults()->export($closure))
            ->toThrow(ExportException::class, 'resource (stream)')
            ->and(fwrite($stream, 'caller-owned'))->toBe(12);
    } finally {
        fclose($stream);
    }
});
