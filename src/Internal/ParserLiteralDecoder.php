<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node\Stmt;
use PhpParser\Parser;
use TypeError;

/**
 * Recover from resource-limit failures in PHP-Parser's literal decoder.
 * Retry only its known null-return TypeError, with bounded standard limits.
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
                    return $parser->parse($source);
                } catch (TypeError $error) {
                    // Do not retry ordinary parser errors or unrelated TypeErrors.
                    if (!str_starts_with(
                        $error->getMessage(),
                        'PhpParser\\Node\\Scalar\\String_::parseEscapeSequences():',
                    )) {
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
}
