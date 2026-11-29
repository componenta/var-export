<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use LogicException;
use Symfony\Component\Process\Process;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\phpSubprocessCommand;

it('preserves source-access diagnostics and allows loaded external functions under open_basedir', function (): void {
    $directory = createTemporaryPhpFile('componenta-allowed-provider-', '');
    unlink($directory);
    if (!mkdir($directory)) {
        throw new LogicException('Unable to allocate the permitted provider directory.');
    }

    $allowed = $directory . '/provider.php';
    $denied = null;
    $runner = null;

    try {
        overwriteFile(
            $allowed,
            '<?php declare(strict_types=1); return static fn (): int => \componenta_filesystem_probe();',
        );
        $denied = createTemporaryPhpFile(
            'componenta-denied-provider-',
            "<?php\nfunction componenta_filesystem_probe(): int { return 42; }\nreturn static fn (): int => 43;",
        );
        $runner = createTemporaryPhpFile(
            'componenta-filesystem-runner-',
            <<<'PHP'
<?php declare(strict_types=1);
require $argv[1];

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;

$allowed = require $argv[2];
$denied = require $argv[3];
$exporter = VarExport::withDefaults();

if ($allowed() !== 42 || $denied() !== 43) {
    throw new LogicException('The original providers did not execute correctly.');
}

$restriction = dirname($argv[1], 2) . PATH_SEPARATOR . dirname($argv[2]);
if (ini_set('open_basedir', $restriction) === false) {
    throw new LogicException('Cannot establish the source access restriction.');
}

set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

try {
    try {
        $exporter->export($denied);
        throw new LogicException('The inaccessible provider was accepted.');
    } catch (ExportException $error) {
        if ($error->context !== ['filename' => $argv[3]]
            || $error->getFile() !== $argv[3]
            || $error->getLine() !== 3
            || !str_contains($error->getMessage(), 'Cannot read closure source file')
        ) {
            throw new LogicException('Incorrect inaccessible-source diagnostics.', previous: $error);
        }
    }

    // The callable's defining file is inaccessible, but the function itself
    // was loaded before the restriction and is external to the provider.
    $expression = $exporter->export($allowed);
    $restored = eval('declare(strict_types=1); return ' . $expression . ';');
    if (!$restored instanceof Closure || $restored() !== $allowed()) {
        throw new LogicException('Export changed an already loaded external function.');
    }

    try {
        trigger_error('outside filesystem guard', E_USER_WARNING);
        throw new LogicException('The caller error handler was lost.');
    } catch (ErrorException $error) {
        if ($error->getMessage() !== 'outside filesystem guard' || $error->getSeverity() !== E_USER_WARNING) {
            throw $error;
        }
    }

    echo 'verified';
} finally {
    restore_error_handler();
}
PHP,
        );

        $process = new Process(phpSubprocessCommand(
            $runner,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            $allowed,
            $denied,
        ), timeout: 30);
        $process->run();

        expect($process->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe('verified');
    } finally {
        if (is_file($allowed)) {
            unlink($allowed);
        }
        rmdir($directory);
        if ($denied !== null) {
            unlink($denied);
        }
        if ($runner !== null) {
            unlink($runner);
        }
    }
});
