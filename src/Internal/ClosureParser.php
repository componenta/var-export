<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Lexer;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Parser\Php8;
use PhpParser\PhpVersion;

/**
 * Match Zend's simple string interpolation offset conversion.
 *
 * PHP-Parser's default implementation uses PCRE and can silently convert
 * integer offsets to strings on a resource-limit error. It also accepts
 * PHP_INT_MIN as an integer although Zend lexes its positive magnitude
 * as a string before applying the minus sign.
 *
 * @internal
 */
final class ClosureParser extends Php8
{
    public static function create(): self
    {
        return new self(new Lexer(), PhpVersion::getHostVersion());
    }

    /** @param array<string, mixed> $attributes */
    protected function parseNumString(string $str, array $attributes): Int_|String_
    {
        $value = (int) $str;

        // The lexer recognizes only canonical decimal magnitudes that fit
        // in a positive signed integer, plus zero. The cast/string check
        // also excludes leading zeros, other bases and digit separators.
        if ((string) $value === $str && $value !== PHP_INT_MIN) {
            return new Int_($value, $attributes);
        }

        return new String_($str, $attributes);
    }
}
