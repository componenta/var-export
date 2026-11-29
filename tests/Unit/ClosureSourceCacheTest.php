<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ClosureSourceCache;
use Componenta\VarExport\Internal\ClosureSourceSnapshot;
use LogicException;
use PhpParser\ParserFactory;

function parsedSourceSnapshot(string $source): ClosureSourceSnapshot
{
    $parser = (new ParserFactory())->createForHostVersion();
    $statements = $parser->parse($source);
    if ($statements === null) {
        throw new LogicException('Expected parsed source statements.');
    }

    return new ClosureSourceSnapshot($source, $statements, $parser->getTokens());
}

it('requires identical source bytes and keeps filenames independent', function (): void {
    $cache = new ClosureSourceCache();
    $source = '<?php return static fn (): int => 11;';
    $changed = '<?php return static fn (): int => 22;';
    $first = parsedSourceSnapshot($source);
    $other = parsedSourceSnapshot($source);

    expect($cache->find('a.php', $source))->toBeNull();
    $cache->store('a.php', $first);
    $cache->store('b.php', $other);

    expect($cache->find('a.php', $source))->toBe($first)
        ->and($cache->find('b.php', $source))->toBe($other)
        ->and($cache->find('a.php', $changed))->toBeNull()
        ->and($cache->find('a.php', $source))->toBeNull()
        ->and($cache->find('b.php', $source))->toBe($other);

    $replacement = parsedSourceSnapshot($changed);
    $cache->store('a.php', $replacement);
    expect($cache->find('a.php', $changed))->toBe($replacement);
});

it('retains exactly four distinct sources and evicts the least recently used', function (): void {
    $cache = new ClosureSourceCache();
    $source = '<?php return static fn (): int => 42;';
    $snapshots = [];
    foreach (['a', 'b', 'c', 'd'] as $name) {
        $snapshot = parsedSourceSnapshot($source);
        $snapshots[$name] = $snapshot;
        $cache->store($name, $snapshot);
    }

    // Each of the four entries must still be retained. Reading in insertion
    // order also restores the original recency order.
    foreach ($snapshots as $name => $snapshot) {
        expect($cache->find($name, $source))->toBe($snapshot);
    }

    // Refresh a, so b is the least recently used.
    expect($cache->find('a', $source))->toBe($snapshots['a']);
    $fifth = parsedSourceSnapshot($source);
    $cache->store('e', $fifth);

    expect($cache->find('b', $source))->toBeNull()
        ->and($cache->find('a', $source))->toBe($snapshots['a'])
        ->and($cache->find('c', $source))->toBe($snapshots['c'])
        ->and($cache->find('d', $source))->toBe($snapshots['d'])
        ->and($cache->find('e', $source))->toBe($fifth);
});

it('replaces an existing entry without evicting a different file', function (): void {
    $cache = new ClosureSourceCache();
    $source = '<?php return static fn (): int => 42;';
    $entries = [];
    foreach (['a', 'b', 'c', 'd'] as $name) {
        $entries[$name] = parsedSourceSnapshot($source);
        $cache->store($name, $entries[$name]);
    }

    $replacement = parsedSourceSnapshot($source);
    $cache->store('a', $replacement);

    foreach (['b', 'c', 'd'] as $name) {
        expect($cache->find($name, $source))->toBe($entries[$name]);
    }

    expect($cache->find('a', $source))->toBe($replacement);
});

it('retains a source at the byte limit but never retains larger sources or evicts on oversized insertion', function (
    int $size,
    bool $retained,
): void {
    $cache = new ClosureSourceCache();
    $prefix = '<?php /*';
    $suffix = '*/ return static fn (): int => 42;';
    $source = $prefix . str_repeat('x', $size - strlen($prefix) - strlen($suffix)) . $suffix;
    $snapshot = parsedSourceSnapshot($source);
    expect(strlen($source))->toBe($size)
        ->and($snapshot->sourceByteLength())->toBe($size);

    $smallSource = '<?php return static fn (): int => 1;';
    $small = parsedSourceSnapshot($smallSource);
    foreach (['a', 'b', 'c', 'd'] as $name) {
        $cache->store($name, $small);
    }

    $cache->store('large', $snapshot);
    expect($cache->find('large', $source))->toBe($retained ? $snapshot : null)
        ->and($cache->find('a', $smallSource))->toBe($retained ? null : $small);

    foreach (['b', 'c', 'd'] as $name) {
        expect($cache->find($name, $smallSource))->toBe($small);
    }
})->with([
    'one byte below' => [262143, true],
    'exact limit' => [262144, true],
    'one byte above' => [262145, false],
]);

it('invalidates an older source even when its replacement is too large to cache', function (): void {
    $cache = new ClosureSourceCache();
    $old = '<?php return static fn (): int => 1;';
    $new = '<?php /*' . str_repeat('x', 262145) . '*/ return static fn (): int => 2;';

    $cache->store('provider.php', parsedSourceSnapshot($old));
    $cache->store('provider.php', parsedSourceSnapshot($new));

    expect($cache->find('provider.php', $old))->toBeNull()
        ->and($cache->find('provider.php', $new))->toBeNull();
});

it('keeps independently constructed caches isolated', function (): void {
    $first = new ClosureSourceCache();
    $second = new ClosureSourceCache();
    $source = '<?php return static fn (): int => 42;';
    $snapshot = parsedSourceSnapshot($source);
    $first->store('a.php', $snapshot);

    expect($second->find('a.php', $source))->toBeNull()
        ->and($first->find('a.php', $source))->toBe($snapshot);
});
