<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Symfony\Component\Process\Process;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\phpSubprocessCommand;

it('applies an active Pest source replacement in a PHP subprocess without changing the original file', function (): void {
    $source = createTemporaryPhpFile('componenta-subprocess-source-', '<?php return "original";');
    $mutant = createTemporaryPhpFile('componenta-subprocess-mutant-', '<?php return "mutated";');
    $runner = createTemporaryPhpFile('componenta-subprocess-runner-', '<?php echo require $argv[1];');

    try {
        $command = phpSubprocessCommand($runner, $source);
        $normal = new Process($command, env: [
            'PEST_MUTATION_TESTING' => false,
            'PEST_MUTATION_FILE' => false,
        ], timeout: 30);
        $normal->run();
        expect($normal->getErrorOutput())->toBe('')
            ->and($normal->getExitCode())->toBe(0)
            ->and($normal->getOutput())->toBe('original');

        $mutated = new Process($command, env: [
            'PEST_MUTATION_TESTING' => $source,
            'PEST_MUTATION_FILE' => $mutant,
        ], timeout: 30);
        $mutated->run();
        expect($mutated->getErrorOutput())->toBe('')
            ->and($mutated->getExitCode())->toBe(0)
            ->and($mutated->getOutput())->toBe('mutated')
            ->and(file_get_contents($source))->toBe('<?php return "original";');

        $normal->run();
        expect($normal->getErrorOutput())->toBe('')
            ->and($normal->getExitCode())->toBe(0)
            ->and($normal->getOutput())->toBe('original');
    } finally {
        unlink($runner);
        unlink($mutant);
        unlink($source);
    }
});

it('fails rather than running unmutated code when the subprocess mutation configuration is incomplete', function (): void {
    $runner = createTemporaryPhpFile('componenta-subprocess-incomplete-', '<?php echo "unexpected";');

    try {
        $process = new Process(phpSubprocessCommand('-d', 'display_errors=stderr', $runner), env: [
            'PEST_MUTATION_TESTING' => $runner,
            'PEST_MUTATION_FILE' => false,
        ], timeout: 30);
        $process->run();

        expect($process->getExitCode())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain('Incomplete subprocess mutation configuration.')
            ->and($process->getOutput())->not->toContain('unexpected');
    } finally {
        unlink($runner);
    }
});
