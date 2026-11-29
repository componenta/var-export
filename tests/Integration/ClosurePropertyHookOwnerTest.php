<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('preserves the class scope of a closure declared inside a property hook', function (string $source): void {
    $class = 'ComponentaHookOwner' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-hook-owner-',
        '<?php declare(strict_types=1); ' . str_replace('{owner}', $class, $source),
    );

    try {
        $original = requireClosureFile($path);
        $reflection = new ReflectionFunction($original);

        expect($original())->toBe(42)
            ->and($reflection->getClosureScopeClass()?->getName())->toBe($class)
            ->and($reflection->getName())->toContain($class . '::$factory::get():');

        $exporter = VarExport::withDefaults();
        $expression = $exporter->export($original);
        $restored = evaluateClosureExpression($expression);

        expect($restored())->toBe(42)
            ->and((new ReflectionFunction($restored))->getClosureScopeClass()?->getName())->toBe($class)
            ->and($exporter->export($original))->toBe($expression);
    } finally {
        unlink($path);
    }
})->with([
    'ordinary hook' => [
        'class {owner} { private const int VALUE = 42; public \Closure $factory { get => static fn (): int => self::VALUE; } } return (new {owner}())->factory;',
    ],
    'promoted hook' => [
        'class {owner} { private const int VALUE = 42; public function __construct(public \Closure $factory { get => static fn (): int => self::VALUE; set => $value; }) {} } return (new {owner}(static fn (): int => 1))->factory;',
    ],
    'hook in dynamically declared class' => [
        'return (static function (): \Closure { class {owner} { private const int VALUE = 42; public \Closure $factory { get => static fn (): int => self::VALUE; } } return (new {owner}())->factory; })();',
    ],
    'promoted hook in dynamically declared class' => [
        'return (static function (): \Closure { class {owner} { private const int VALUE = 42; public function __construct(public \Closure $factory { get => static fn (): int => self::VALUE; set => $value; }) {} } return (new {owner}(static fn (): int => 1))->factory; })();',
    ],
]);

it('does not confuse a promoted property hook with another promoted property on the same line', function (): void {
    $class = 'ComponentaPromotedHook' . bin2hex(random_bytes(8));
    $source = '<?php declare(strict_types=1); class ' . $class
        . ' { public function __construct(public \Closure $first { get => static fn (): int => 11; set => $value; },'
        . ' public \Closure $second { get => static fn (): int => 22; set => $value; }) {} }'
        . ' return (new ' . $class . '(static fn (): int => 1, static fn (): int => 2))->first;';
    $path = createTemporaryPhpFile('componenta-promoted-hook-pair-', $source);

    try {
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        expect($original())->toBe(11)
            ->and(evaluateClosureExpression($exporter->export($original))())->toBe(11);

        // The original runtime owner is the first property, not merely the
        // constructor. Changing that property's name invalidates the source.
        overwriteFile($path, str_replace('$first', '$renamed', $source));
        expect(fn (): string => $exporter->export($original))
            ->toThrow(ExportException::class, 'no longer matches');
    } finally {
        unlink($path);
    }
});
