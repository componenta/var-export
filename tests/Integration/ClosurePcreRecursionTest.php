<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Symfony\Component\Process\Process;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\phpSubprocessCommand;

it('recovers from native PCRE recursion exhaustion without changing the caller settings or hiding syntax errors', function (
    int $backtrackLimit,
): void {
    // PCRE's compiled-pattern cache can retain JIT code even when pcre.jit
    // changes. A fresh PHP process is needed to force the interpreter path.
    $runner = createTemporaryPhpFile(
        'componenta-recursion-pcre-runner-',
        <<<'PHP'
<?php declare(strict_types=1);
require $argv[1];

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;
use PhpParser\Error as ParserError;
use PhpParser\ParserFactory;

$provider = tempnam(sys_get_temp_dir(), 'componenta-recursion-provider-');
if ($provider === false) {
    throw new RuntimeException('Cannot allocate a provider file.');
}

$source = '<?php declare(strict_types=1); $value = "\xFF"; return static fn (): array => [$value, "\x00\u{1F600}"];';
try {
    file_put_contents($provider, $source);
    $original = require $provider;

    // Prove that the actual dependency encounters recursion exhaustion,
    // rather than assuming a low configured limit necessarily triggers it.
    ini_set('pcre.recursion_limit', '0');
    try {
        (new ParserFactory())->createForHostVersion()->parse($source);
        throw new LogicException('Expected native parser recursion exhaustion.');
    } catch (TypeError $error) {
        if (preg_last_error() !== PREG_RECURSION_LIMIT_ERROR) {
            throw $error;
        }
    }

    ini_set('pcre.backtrack_limit', $argv[2]);
    $checkSettings = static function () use ($argv): void {
        if (ini_get('pcre.recursion_limit') !== '0'
            || ini_get('pcre.backtrack_limit') !== $argv[2]
            || ini_get('pcre.jit') !== '0'
        ) {
            throw new LogicException('Export changed the caller PCRE configuration.');
        }
    };

    $exporter = VarExport::withDefaults();
    $expression = $exporter->export($original);
    $checkSettings();

    $restored = eval('declare(strict_types=1); return ' . $expression . ';');
    if (!$restored instanceof Closure || $restored() !== $original()) {
        throw new LogicException('Export changed binary or Unicode literal bytes.');
    }

    // The failure must still be a syntax error after a resource-limit retry.
    file_put_contents($provider, '<?php $unused = "\xFF"; return static fn (');
    try {
        $exporter->export($original);
        throw new LogicException('Invalid source was accepted.');
    } catch (ExportException $error) {
        if (!$error->getPrevious() instanceof ParserError) {
            throw $error;
        }
    }
    $checkSettings();

    file_put_contents($provider, $source);
    if ($exporter->export($original) !== $expression) {
        throw new LogicException('Failed parsing poisoned the reusable exporter.');
    }
    $checkSettings();

    echo 'verified';
} finally {
    unlink($provider);
}
PHP,
    );

    try {
        $process = new Process(phpSubprocessCommand(
            '-d',
            'pcre.jit=0',
            '-d',
            'pcre.backtrack_limit=1000000',
            '-d',
            'pcre.recursion_limit=100000',
            $runner,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            (string) $backtrackLimit,
        ), timeout: 30);
        $process->run();

        expect($process->getErrorOutput())->toBe('')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe('verified');
    } finally {
        unlink($runner);
    }
})->with([
    'recursion limit only' => [1000000],
    'both PCRE limits' => [0],
]);
