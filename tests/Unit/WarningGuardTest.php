<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\WarningGuard;
use DomainException;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;

it('suppresses only the scoped filesystem warning and restores the surrounding error handler', function (): void {
    $path = createTemporaryPhpFile('componenta-warning-guard-', 'contents');
    unlink($path);
    $messages = [];
    $displayErrors = ini_set('display_errors', '1');
    $logErrors = ini_set('log_errors', '0');
    $reporting = error_reporting(E_ALL);

    set_error_handler(static function (int $severity, string $message) use (&$messages): true {
        $messages[] = [$severity, $message];

        return true;
    });

    ob_start();
    try {
        $result = WarningGuard::run(static fn (): string|false => file_get_contents($path));
        trigger_error('outside the guard', E_USER_WARNING);
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
        restore_error_handler();
        error_reporting($reporting);
        if ($displayErrors !== false) {
            ini_set('display_errors', $displayErrors);
        }
        if ($logErrors !== false) {
            ini_set('log_errors', $logErrors);
        }
    }

    expect($result)->toBeFalse()
        ->and($output)->toBe('')
        ->and($messages)->toBe([[E_USER_WARNING, 'outside the guard']]);
});

it('restores the surrounding handler after an exception and preserves the original exception', function (): void {
    $messages = [];
    $failure = new DomainException('operation failed');

    set_error_handler(static function (int $severity, string $message) use (&$messages): true {
        $messages[] = [$severity, $message];

        return true;
    });

    $caught = null;
    try {
        try {
            WarningGuard::run(static fn (): never => throw $failure);
        } catch (DomainException $error) {
            $caught = $error;
        }

        trigger_error('after exception', E_USER_WARNING);
    } finally {
        restore_error_handler();
    }

    expect($caught)->toBe($failure)
        ->and($messages)->toBe([[E_USER_WARNING, 'after exception']]);
});
