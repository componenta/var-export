<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\VarExport;
use Symfony\Component\Process\Process;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\phpSubprocessCommand;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('restores a named closure scope or reports that it is unavailable in a fresh process', function (string $environment, string $expected): void {
    $class = 'ComponentaRestoredScope' . bin2hex(random_bytes(8));
    $provider = createTemporaryPhpFile(
        'componenta-scope-provider-',
        '<?php declare(strict_types=1); class ' . $class
        . ' { public static function make(): \Closure { return static fn (): int => 42; } } return ' . $class . '::make();',
    );
    $artifact = null;
    $runner = null;

    try {
        $original = requireClosureFile($provider);
        $expression = VarExport::withDefaults()->export($original);
        $artifact = createTemporaryPhpFile(
            'componenta-scope-artifact-',
            '<?php declare(strict_types=1); return ' . $expression . ';',
        );

        $setup = match ($environment) {
            'available' => 'require ' . var_export($provider, true) . ';',
            'internal' => 'class_alias(\DateTime::class, ' . var_export($class, true) . ');',
            'missing' => '$autoloadCalls = 0; spl_autoload_register(static function (string $name) use (&$autoloadCalls): void { '
                . 'if ($name === ' . var_export($class, true) . ') { ++$autoloadCalls; } });',
            default => '',
        };
        $runner = createTemporaryPhpFile(
            'componenta-scope-runner-',
            '<?php declare(strict_types=1); require '
            . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; '
            . 'set_error_handler(static function (int $severity, string $message): never { '
            . 'throw new \ErrorException($message, 0, $severity); }); '
            . $setup . ' try { $closure = require ' . var_export($artifact, true)
            . '; if (!$closure instanceof \Closure) { throw new \LogicException("Expected a closure."); } '
            . 'echo $closure(); } catch (\Componenta\VarExport\Exception\ExportException $error) { '
            . 'echo str_contains($error->getMessage(), "Cannot restore closure class scope") ? "rejected" : "unexpected"; }'
            . ($environment === 'missing' ? ' echo ":", $autoloadCalls;' : ''),
        );

        $process = new Process(phpSubprocessCommand($runner), timeout: 30);
        $process->run();
        expect($process->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe($expected);
    } finally {
        unlink($provider);
        if ($artifact !== null) {
            unlink($artifact);
        }
        if ($runner !== null) {
            unlink($runner);
        }
    }
})->with([
    'available user-defined scope' => ['available', '42'],
    'unavailable scope is autoloaded only once' => ['missing', 'rejected:1'],
    'incompatible internal scope' => ['internal', 'rejected'],
]);

it('preserves the observable scope of a closure rebound to an interface or trait', function (string $kind): void {
    $scope = 'ComponentaReboundScope' . bin2hex(random_bytes(8));
    $provider = createTemporaryPhpFile(
        'componenta-rebound-scope-',
        '<?php declare(strict_types=1); ' . $kind . ' ' . $scope
        . ' {} return \Closure::bind(static fn (): int => 42, null, ' . $scope . '::class);',
    );

    try {
        $original = requireClosureFile($provider);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $reflection = new \ReflectionFunction($restored);

        expect($restored())->toBe($original())
            ->and($reflection->getClosureThis())->toBeNull()
            ->and($reflection->getClosureScopeClass()?->getName())->toBe($scope)
            ->and($reflection->getClosureCalledClass()?->getName())->toBe($scope);
    } finally {
        unlink($provider);
    }
})->with(['interface', 'trait']);

it('leaves class dependencies declared in the provider to runtime autoloading', function (bool $available, string $expected): void {
    $class = 'ComponentaProviderDependency' . bin2hex(random_bytes(8));
    $provider = createTemporaryPhpFile(
        'componenta-dependency-provider-',
        '<?php declare(strict_types=1); class ' . $class
        . ' { public function value(): int { return 42; } } return static fn (): int => (new ' . $class . '())->value();',
    );
    $artifact = null;
    $runner = null;

    try {
        $original = requireClosureFile($provider);
        expect($original())->toBe(42);
        $expression = VarExport::withDefaults()->export($original);
        $artifact = createTemporaryPhpFile(
            'componenta-dependency-artifact-',
            '<?php declare(strict_types=1); return ' . $expression . ';',
        );
        $runner = createTemporaryPhpFile(
            'componenta-dependency-runner-',
            '<?php declare(strict_types=1); require '
            . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; '
            . '$autoloadCalls = 0; spl_autoload_register(static function (string $name) use (&$autoloadCalls): void { '
            . 'if ($name === ' . var_export($class, true) . ') { ++$autoloadCalls; '
            . ($available ? 'require ' . var_export($provider, true) . ';' : '')
            . '} }); $closure = require ' . var_export($artifact, true) . '; '
            . 'if (!$closure instanceof \\Closure) { throw new \\LogicException("Expected a closure."); } '
            . 'echo $autoloadCalls, ":"; try { echo $closure(); } catch (\\Error $error) { '
            . 'if (!str_contains($error->getMessage(), ' . var_export('Class "' . $class . '" not found', true)
            . ')) { throw $error; } echo "missing"; } echo ":", $autoloadCalls;',
        );

        $process = new Process(phpSubprocessCommand($runner), timeout: 30);
        $process->run();
        expect($process->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe($expected);
    } finally {
        unlink($provider);
        if ($artifact !== null) {
            unlink($artifact);
        }
        if ($runner !== null) {
            unlink($runner);
        }
    }
})->with([
    'autoloadable provider class' => [true, '0:42:1'],
    'missing provider class' => [false, '0:missing:1'],
]);
