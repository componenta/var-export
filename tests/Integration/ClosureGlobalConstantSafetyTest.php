<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\ClosurePayloadAttribute;
use Componenta\VarExport\VarExport;
use LogicException;
use ReflectionFunction;
use Symfony\Component\Process\Process;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\phpSubprocessCommand;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('rejects stale defaults and attribute arguments without invoking conversions on global constant objects', function (
    string $location,
    string $lookup,
): void {
    // PHP constants cannot be undefined. Use an isolated PHP process so
    // these object-valued constants never leak into another test.
    $runner = createTemporaryPhpFile(
        'componenta-global-constant-runner-',
        '<?php declare(strict_types=1); require '
        . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; '
        . '$location = ' . var_export($location, true) . '; $lookup = ' . var_export($lookup, true) . '; '
        . <<<'PHP'
class ConstantConversionProbe {
    public static int $calls = 0;
    public function __toString(): string {
        ++self::$calls;
        return 'converted';
    }
}
define('COMPONENTA_OBJECT', new ConstantConversionProbe());
// A named attribute argument called value is not a constant reference.
define('value', 123);
define('ComponentaConstantNs\LOCAL_OBJECT', new ConstantConversionProbe());
define('ComponentaConstantNs\LOCAL_ARRAY', [new ConstantConversionProbe()]);
$expression = match ($lookup) {
    'global fallback' => "COMPONENTA_OBJECT . ''",
    'qualified global' => "\COMPONENTA_OBJECT . ''",
    'local case variant' => "\componentaconstantns\LOCAL_OBJECT . ''",
    'nested array' => "LOCAL_ARRAY[0] . ''",
    default => throw new LogicException('Unknown lookup'),
};
$attribute = '\Componenta\VarExport\Tests\Fixture\ClosurePayloadAttribute';
$source = static fn (string $value): string => '<?php declare(strict_types=1); namespace ComponentaConstantNs; '
    . match ($location) {
        'default' => 'return static fn (string $value = ' . $value . '): int => 42;',
        'attribute' => 'return #[' . $attribute . '(' . $value . ')] static fn (): int => 42;',
        'parameter attribute' => 'return static fn (#[' . $attribute . '(value: ' . $value . ')] string $value): int => 42;',
        default => throw new LogicException('Unknown location'),
    };
$provider = tempnam(sys_get_temp_dir(), 'componenta-constant-provider-');
try {
    file_put_contents($provider, $source($expression));
    $original = require $provider;
    file_put_contents($provider, $source("'converted'"));
    $exporter = \Componenta\VarExport\VarExport::withDefaults();
    try {
        $exporter->export($original);
        echo 'accepted';
    } catch (\Componenta\VarExport\Exception\ExportException $e) {
        echo 'rejected';
    }
    echo ':', ConstantConversionProbe::$calls;
    $current = require $provider;
    $expression = $exporter->export($current);
    $restored = eval('declare(strict_types=1); return ' . $expression . ';');
    echo ':', $restored('converted');
} finally {
    unlink($provider);
}
PHP,
    );

    try {
        $process = new Process(phpSubprocessCommand($runner), timeout: 30);
        $process->run();
        expect($process->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe('rejected:0:42');
    } finally {
        unlink($runner);
    }
})->with(['default', 'attribute', 'parameter attribute'])
    ->with(['global fallback', 'qualified global', 'local case variant', 'nested array']);

it('rejects a user constant even when only the case of its namespace differs', function (): void {
    // A unique scalar constant avoids collision with other tests in this process.
    $namespace = 'ComponentaConstantCase' . bin2hex(random_bytes(8));
    define($namespace . '\\VALUE', 42);
    $reference = '\\' . strtolower($namespace) . '\\VALUE';
    $path = createTemporaryPhpFile(
        'componenta-constant-case-',
        '<?php declare(strict_types=1); return static fn (): int => ' . $reference . ';',
    );

    try {
        $closure = \Componenta\VarExport\Tests\Support\requireClosureFile($path);
        expect($closure())->toBe(42);
        expect(fn (): string => \Componenta\VarExport\VarExport::withDefaults()->export($closure))
            ->toThrow(\Componenta\VarExport\Exception\ExportException::class, 'runtime user-defined constant');
    } finally {
        unlink($path);
    }
});

it('rejects statically known runtime user constants in builtin lookups', function (
    string $call,
    int|bool $expected,
): void {
    $name = 'ComponentaLookup' . bin2hex(random_bytes(8)) . '\VALUE';
    define($name, 37);
    $literal = var_export($name, true);
    $source = '<?php declare(strict_types=1); $name = ' . $literal . '; '
        . 'return static fn () => ' . str_replace('NAME_LITERAL', $literal, $call) . ';';
    $path = createTemporaryPhpFile('componenta-constant-lookup-', $source);

    try {
        $original = requireClosureFile($path);
        expect($original())->toBe($expected)
            ->and(fn (): string => VarExport::withDefaults()->export($original))
            ->toThrow(ExportException::class, 'runtime user-defined constant');
    } finally {
        unlink($path);
    }
})->with([
    'constant literal' => ['constant(NAME_LITERAL)', 37],
    'defined literal' => ['defined(NAME_LITERAL)', true],
    'named captured value' => ['\constant(name: $name)', 37],
    'unpacked argument' => ['DeFiNeD(...["constant_name" => $name])', true],
    'normalized name' => ['constant("\\\\" . $name)', 37],
]);

it('checks scalar constant names using the source strictness', function (string $call, int|bool $expected, int $strict): void {
    // Keep numeric and empty constant names out of the parent process.
    $runner = createTemporaryPhpFile(
        'componenta-coercion-',
        "<?php declare(strict_types={$strict}); require " . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; '
        . '$number = 123; $fn = static fn () => ' . $call . '; '
        . <<<'PHP'
define('123', 37);
define('1', 37);
define('', 37);
define('1.25', 37);
try {
    echo json_encode($fn(), JSON_THROW_ON_ERROR);
} catch (TypeError) {
    echo 'type error';
}
try {
    \Componenta\VarExport\VarExport::withDefaults()->export($fn);
} catch (\Componenta\VarExport\Exception\ExportException $error) {
    if (!str_contains($error->getMessage(), 'runtime user-defined constant')) {
        throw $error;
    }
    echo ' rejected';
}
PHP,
    );

    try {
        $process = new Process(phpSubprocessCommand($runner), timeout: 30);
        $process->run();
        expect($process->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe($strict === 1 ? 'type error' : json_encode($expected, JSON_THROW_ON_ERROR) . ' rejected');
    } finally {
        unlink($runner);
    }
})->with([
    'integer literal' => ['constant(123)', 37],
    'integer capture' => ['defined($number)', true],
    'unpacked integer' => ['constant(...[123])', 37],
    'named boolean' => ['defined(constant_name: true)', true],
    'empty name' => ['constant(false)', 37],
    'float' => ['constant(1.25)', 37],
])->with([0, 1]);

it('does not evaluate stale constant expressions in the exporting process', function (string $location): void {
    // The unique name makes this test independent of execution order. Unlike
    // subprocess tests, this also exercises the source mutated by Pest.
    $constantName = 'COMPONENTA_CONVERSION_' . strtoupper(bin2hex(random_bytes(8)));
    $probe = new class () {
        public int $calls = 0;

        public function __toString(): string
        {
            ++$this->calls;

            return 'converted';
        }
    };
    expect(define($constantName, $probe))->toBeTrue();

    $attribute = '\\' . ClosurePayloadAttribute::class;
    $source = static fn (string $value): string => '<?php declare(strict_types=1); '
        . match ($location) {
            'default' => 'return static fn (string $value = ' . $value . '): int => 42;',
            'attribute' => 'return #[' . $attribute . '(' . $value . ')] static fn (): int => 42;',
            default => throw new LogicException('Unknown metadata location.'),
        };
    $path = createTemporaryPhpFile('componenta-in-process-constant-', $source($constantName . ' . ""'));
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, $source('"converted"'));

        expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class);
        expect($probe->calls)->toBe(0);

        // Validate the test fixture itself: evaluating the original metadata
        // really invokes the conversion that export must avoid.
        $reflection = new ReflectionFunction($original);
        $value = match ($location) {
            'default' => $reflection->getParameters()[0]->getDefaultValue(),
            'attribute' => $reflection->getAttributes(ClosurePayloadAttribute::class)[0]->getArguments()[0],
            default => throw new LogicException('Unknown metadata location.'),
        };
        expect($value)->toBe('converted')
            ->and($probe->calls)->toBe(1);

        $current = requireClosureFile($path);
        $restored = evaluateClosureExpression($exporter->export($current));
        expect($restored())->toBe(42)
            ->and($probe->calls)->toBe(1);
    } finally {
        unlink($path);
    }
})->with(['default', 'attribute']);
