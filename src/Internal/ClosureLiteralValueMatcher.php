<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;

/** @internal */
final class ClosureLiteralValueMatcher
{
    /** @return array{verifiable: bool, value: mixed} */
    public static function evaluate(Node\Expr $expression): array
    {
        if ($expression instanceof Int_ || $expression instanceof Float_ || $expression instanceof String_) {
            return ['verifiable' => true, 'value' => $expression->value];
        }

        if ($expression instanceof ConstFetch) {
            $value = match (strtolower($expression->name->toString())) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => $expression,
            };

            return $value === $expression
                ? ['verifiable' => false, 'value' => null]
                : ['verifiable' => true, 'value' => $value];
        }

        if ($expression instanceof UnaryMinus || $expression instanceof UnaryPlus) {
            $inner = self::evaluate($expression->expr);
            if (!$inner['verifiable'] || !is_int($inner['value']) && !is_float($inner['value'])) {
                return ['verifiable' => false, 'value' => null];
            }

            return [
                'verifiable' => true,
                'value' => $expression instanceof UnaryMinus ? -$inner['value'] : +$inner['value'],
            ];
        }

        if (!$expression instanceof Array_) {
            return ['verifiable' => false, 'value' => null];
        }

        $value = [];
        foreach ($expression->items as $item) {
            if ($item === null || $item->unpack || $item->byRef) {
                return ['verifiable' => false, 'value' => null];
            }

            $itemValue = self::evaluate($item->value);
            if (!$itemValue['verifiable']) {
                return ['verifiable' => false, 'value' => null];
            }

            if ($item->key === null) {
                if (array_key_exists(PHP_INT_MAX, $value)) {
                    return ['verifiable' => false, 'value' => null];
                }

                $value[] = $itemValue['value'];

                continue;
            }

            $key = self::evaluate($item->key);
            if (!$key['verifiable']) {
                return ['verifiable' => false, 'value' => null];
            }

            $index = self::normalizeArrayKey($key['value']);
            if ($index === null) {
                return ['verifiable' => false, 'value' => null];
            }

            $value[$index] = $itemValue['value'];
        }

        return ['verifiable' => true, 'value' => $value];
    }

    /** Normalize keys without lossy conversions or native diagnostics. */
    public static function normalizeArrayKey(mixed $key): int|string|null
    {
        if ($key === null) {
            return '';
        }

        if (is_bool($key)) {
            return (int) $key;
        }

        if (is_int($key) || is_string($key)) {
            return $key;
        }

        // The positive bound is exclusive because PHP_INT_MAX rounds up
        // to 2^63 when converted to a float on a 64-bit host.
        if (is_float($key) && is_finite($key)
            && $key >= (float) PHP_INT_MIN && $key < -(float) PHP_INT_MIN
            && floor($key) === $key
        ) {
            return (int) $key;
        }

        return null;
    }

    public static function sameValue(mixed $left, mixed $right): bool
    {
        if (is_float($left) && is_float($right)) {
            if (is_nan($left) || is_nan($right)) {
                return is_nan($left) && is_nan($right);
            }

            return pack('d', $left) === pack('d', $right);
        }

        if (is_array($left) && is_array($right)) {
            if (array_keys($left) !== array_keys($right)) {
                return false;
            }

            foreach ($left as $key => $value) {
                if (!self::sameValue($value, $right[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $left === $right;
    }

    public static function reflectionExpressionMayExecute(string $expression): bool
    {
        $userConstants = null;
        foreach (\PhpToken::tokenize('<?php ' . $expression) as $token) {
            if ($token->is([T_NEW, T_DOUBLE_COLON])) {
                return true;
            }

            if (!$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
                continue;
            }

            if (in_array(strtolower($token->text), ['true', 'false', 'null'], true)) {
                continue;
            }

            // Global user constants can contain objects, including objects
            // inside arrays. Evaluating an expression with such a constant can
            // invoke user code (e.g. __toString) without new or class access.
            // Inspect names only, never evaluate the reflected expression.
            $userConstants ??= RuntimeUserConstants::names();
            if (RuntimeUserConstants::mayResolveToUserConstant($userConstants, $token->text)) {
                return true;
            }
        }

        return false;
    }
}
