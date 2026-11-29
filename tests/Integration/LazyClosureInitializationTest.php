<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use LogicException;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;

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
        $process = proc_open([PHP_BINARY, $runner], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new LogicException('Unable to start the PHP lazy-initialization test process.');
        }

        try {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
        }

        expect($status)->toBe(0)
            ->and($stderr)->toBe('')
            ->and($stdout)->toBe('42');
    } finally {
        unlink($runner);
    }
});
