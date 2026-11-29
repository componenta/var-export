<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use AssertionError;
use ErrorException;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserAbstract;
use TypeError;

/**
 * Recover from resource-limit failures in PHP-Parser's literal decoder.
 * Retry only failures from known literal decoding routines, with bounded
 * standard limits.
 *
 * @internal
 */
final class ParserLiteralDecoder
{
    /** @return array<array-key, Stmt>|null */
    public static function parse(Parser $parser, string $source): ?array
    {
        $changed = [];

        try {
            while (true) {
                try {
                    return self::parseAttempt($parser, $source);
                } catch (AssertionError | ErrorException | TypeError $error) {
                    // Do not retry ordinary syntax errors or unrelated failures.
                    if (!self::isLiteralDecodingFailure($error)) {
                        throw $error;
                    }

                    $setting = match (preg_last_error()) {
                        PREG_BACKTRACK_LIMIT_ERROR => ['pcre.backtrack_limit', '1000000'],
                        PREG_RECURSION_LIMIT_ERROR => ['pcre.recursion_limit', '100000'],
                        default => null,
                    };

                    if ($setting === null) {
                        throw $error;
                    }

                    [$name, $limit] = $setting;
                    $current = ini_get($name);
                    if (isset($changed[$name]) || $current === false || (int) $current >= (int) $limit) {
                        throw $error;
                    }

                    $previous = ini_set($name, $limit);
                    if ($previous === false) {
                        throw $error;
                    }

                    $changed[$name] = $previous;
                }
            }
        } finally {
            foreach (array_reverse($changed, true) as $name => $previous) {
                ini_set($name, $previous);
            }
        }
    }

    /** @return array<array-key, Stmt>|null */
    private static function parseAttempt(Parser $parser, string $source): ?array
    {
        // With assertions disabled, a failed heredoc/nowdoc header match
        // can emit undefined-offset warnings and continue with invalid data.
        // Turn native parser warnings into failures before that can happen.
        set_error_handler(
            static function (int $severity, string $message, string $file, int $line): never {
                throw new ErrorException($message, 0, $severity, $file, $line);
            },
            E_WARNING,
        );

        try {
            return $parser->parse($source);
        } finally {
            restore_error_handler();
        }
    }

    private static function isLiteralDecodingFailure(AssertionError|ErrorException|TypeError $error): bool
    {
        if ($error instanceof TypeError
            && $error->getMessage() === 'PhpParser\\Node\\Scalar\\String_::parseEscapeSequences(): Return value must be of type string, null returned'
        ) {
            return true;
        }

        // PHP-Parser uses PCRE for docstring delimiters, indentation and
        // trailing newlines. Depending on zend.assertions, a failed match
        // can surface as an assertion, a warning, or a return-type error.
        foreach ($error->getTrace() as $frame) {
            if (($frame['class'] ?? null) === ParserAbstract::class
                && in_array($frame['function'], ['parseDocString', 'stripIndentation'], true)
            ) {
                return true;
            }
        }

        return false;
    }

}
