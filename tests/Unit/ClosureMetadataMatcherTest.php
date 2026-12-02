<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Closure;
use Componenta\VarExport\Internal\ClosureBodyMetadataMatcher;
use Componenta\VarExport\Internal\ClosureSignatureMatcher;
use LogicException;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use ReflectionFunction;

final readonly class MetadataCatalogItem
{
    public function __construct(public string $value)
    {
    }

    public static function format(string $value): string
    {
        return strtoupper($value);
    }

    public function withPrefix(string $prefix): string
    {
        return $prefix . $this->value;
    }
}

function findMetadataArrow(Closure $closure): ArrowFunction
{
    /** @var list<Node\Stmt>|null $nodes */
    static $nodes = null;
    if ($nodes === null) {
        $source = file_get_contents(__FILE__);
        if ($source === false) {
            throw new LogicException('Could not read the declared closure fixtures.');
        }
        $nodes = (new ParserFactory())->createForHostVersion()->parse($source) ?? [];
    }

    $line = (new ReflectionFunction($closure))->getStartLine();
    $matches = (new NodeFinder())->find(
        $nodes,
        static fn (Node $node): bool => $node instanceof ArrowFunction && $node->getStartLine() === $line,
    );
    if (count($matches) !== 1 || !$matches[0] instanceof ArrowFunction) {
        throw new LogicException('Expected one arrow function at the reflected line.');
    }

    return $matches[0];
}

it('keeps the native capture order of method calls and construction', function (): void {
    $class = MetadataCatalogItem::class;
    $formatter = 'format';
    $value = 'draft';
    $item = new MetadataCatalogItem('record');
    $method = 'withPrefix';

    $staticCall = static fn (): string => $class::$formatter($value);
    $reverse = static fn (): string => $value . $formatter . $class;
    $construction = static fn (): MetadataCatalogItem => new $class($value);
    $instanceCall = static fn (): string => $item->{$method}($value);

    foreach ([$staticCall, $construction, $instanceCall] as $closure) {
        expect(ClosureBodyMetadataMatcher::matches(findMetadataArrow($closure), new ReflectionFunction($closure)))
            ->toBeTrue();
    }

    expect(ClosureBodyMetadataMatcher::matches(findMetadataArrow($reverse), new ReflectionFunction($staticCall)))
        ->toBeFalse()
        ->and($staticCall())->toBe('DRAFT')
        ->and($construction()->value)->toBe('draft')
        ->and($instanceCall())->toBe('draftrecord');
});

it('matches capture names when an array expression has no known capture order', function (): void {
    $first = 'color';
    $entry = new MetadataCatalogItem('indigo');
    $last = 'complete';
    $closure = static fn (): array => [$first, $entry->value, $last];

    expect(ClosureBodyMetadataMatcher::matches(findMetadataArrow($closure), new ReflectionFunction($closure)))
        ->toBeTrue()
        ->and($closure())->toBe(['color', 'indigo', 'complete']);
});

it('distinguishes an absent parameter default from a declared null default', function (): void {
    $required = static fn (?int $count): ?int => $count;
    $optional = static fn (?int $count = null): ?int => $count;
    $reflection = new ReflectionFunction($optional);
    $parameter = $reflection->getParameters()[0];
    $withoutDefault = findMetadataArrow($required)->params[0]->default;
    $withDefault = findMetadataArrow($optional)->params[0]->default;

    expect(ClosureSignatureMatcher::matchesDefault($withoutDefault, $parameter, $reflection))
        ->toBeFalse()
        ->and(ClosureSignatureMatcher::matchesDefault($withDefault, $parameter, $reflection))
        ->toBeTrue();
});
