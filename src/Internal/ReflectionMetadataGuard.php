<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use Error;
use ErrorException;
use ReflectionException;

/**
 * Prevent native metadata diagnostics from invoking the caller's error
 * handler or allowing an invalid expression to match a literal value.
 *
 * This is not an execution sandbox: the caller must first rule out
 * metadata expressions that may execute user code.
 *
 * @internal
 */
final class ReflectionMetadataGuard
{
    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws ErrorException On an unexpected diagnostic during metadata inspection.
     * @throws Error|ReflectionException Propagated from the native reflection operation.
     */
    public static function evaluate(callable $operation): mixed
    {
        set_error_handler(
            static function (int $severity, string $message, string $file, int $line): bool {
                // PHP 8.5 deprecates the lossless normalization of a null
                // array key to an empty string. The source literal verifier
                // accepts that normalization. Keep the original literal,
                // but do not emit diagnostics during internal inspection.
                if ($severity === E_DEPRECATED
                    && $message === 'Using null as an array offset is deprecated, use an empty string instead'
                ) {
                    return true;
                }

                throw new ErrorException($message, 0, $severity, $file, $line);
            },
            E_ALL,
        );

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
