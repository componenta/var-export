<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

/** @internal */
final class ExpressionIndentation
{
    public static function atDepth(string $expression, int $depth): string
    {
        if ($depth === 0 || !str_contains($expression, "\n")) {
            return $expression;
        }

        $indent = str_repeat(' ', $depth * 4);
        $tokens = token_get_all('<?php ' . $expression);
        // Strip only the synthetic opening tag, not tags in a user expression.
        array_shift($tokens);
        $result = '';

        foreach ($tokens as $token) {
            if (!is_array($token)) {
                $result .= $token;

                continue;
            }

            [$id, $text] = $token;
            if (in_array($id, [T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_INLINE_HTML], true)) {
                // Outside PHP, whitespace is output and even a tag's trailing
                // newline can be significant. Keep the entire expression intact.
                return $expression;
            }

            // In particular, preserve doc comments (visible via Reflection),
            // literal strings and interpolated/heredoc text byte for byte.
            $result .= $id === T_WHITESPACE
                ? str_replace("\n", "\n" . $indent, $text)
                : $text;
        }

        return $result;
    }
}
