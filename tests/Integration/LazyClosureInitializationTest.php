<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Symfony\Component\Process\Process;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\phpSubprocessCommand;

it('does not initialize the PHP pretty printer on the non-closure export path', function (): void {
    $runner = createTemporaryPhpFile(
        'componenta-lazy-printer-',
        '<?php declare(strict_types=1); require '
        . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; '
        . '$printer = \PhpParser\PrettyPrinter\Standard::class; '
        . '$exporter = \Componenta\VarExport\VarExport::withDefaults(); '
        . 'if (class_exists($printer, false)) { exit(2); } '
        . 'if ($exporter->export(42) !== "42") { exit(3); } '
        . 'if (class_exists($printer, false)) { exit(4); } '
        . '$closure = static fn (): int => 42; '
        . '$expression = $exporter->export($closure); '
        . 'if (!class_exists($printer, false)) { exit(5); } '
        . '$restored = eval("declare(strict_types=1); return " . $expression . ";"); '
        . 'echo $restored();',
    );

    try {
        $process = new Process(phpSubprocessCommand($runner), timeout: 30);
        $process->run();
        expect($process->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe('42');
    } finally {
        unlink($runner);
    }
});
