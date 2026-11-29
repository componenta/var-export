<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ReflectionMetadataGuard;
use DomainException;
use ErrorException;
use LogicException;
use Throwable;

it('converts metadata diagnostics to exceptions and never calls the surrounding error handler', function (
    int $severity,
    string $message,
): void {
    $diagnostics = [];
    set_error_handler(static function (int $level, string $text) use (&$diagnostics): true {
        $diagnostics[] = [$level, $text];

        return true;
    });

    try {
        try {
            ReflectionMetadataGuard::evaluate(static fn (): true => trigger_error($message, $severity));
            throw new LogicException('Expected a metadata diagnostic.');
        } catch (ErrorException $error) {
            expect($error->getMessage())->toBe($message)
                ->and($error->getSeverity())->toBe($severity)
                ->and($error->getCode())->toBe(0)
                ->and($error->getFile())->toBe(__FILE__)
                ->and($diagnostics)->toBe([]);
        }

        trigger_error('outside metadata inspection', E_USER_NOTICE);
        expect($diagnostics)->toBe([[E_USER_NOTICE, 'outside metadata inspection']]);
    } finally {
        restore_error_handler();
    }
})->with([
    'notice' => [E_USER_NOTICE, 'metadata notice'],
    'warning' => [E_USER_WARNING, 'metadata warning'],
    'deprecation' => [E_USER_DEPRECATED, 'metadata deprecation'],
    'similar text is not a native null-key deprecation' => [
        E_USER_DEPRECATED,
        'Using null as an array offset is deprecated, use an empty string instead',
    ],
]);

it('returns the exact operation result and restores the caller handler after unrelated exceptions', function (): void {
    $diagnostics = [];
    $value = new \stdClass();
    $failure = new DomainException('metadata operation failed');
    set_error_handler(static function (int $level, string $text) use (&$diagnostics): true {
        $diagnostics[] = [$level, $text];

        return true;
    });

    try {
        expect(ReflectionMetadataGuard::evaluate(static fn (): object => $value))->toBe($value);
        $caught = null;
        try {
            ReflectionMetadataGuard::evaluate(static fn (): never => throw $failure);
        } catch (Throwable $error) {
            $caught = $error;
        }

        expect($caught)->toBe($failure)
            ->and($diagnostics)->toBe([]);

        trigger_error('after metadata inspection', E_USER_NOTICE);
        expect($diagnostics)->toBe([[E_USER_NOTICE, 'after metadata inspection']]);
    } finally {
        restore_error_handler();
    }
});
