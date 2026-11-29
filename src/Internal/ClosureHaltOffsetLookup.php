<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;

/** @internal Recognize potentially file-dependent constant lookups without running user code. */
final class ClosureHaltOffsetLookup
{
    /** @param array<array-key, mixed> $captures */
    public static function matches(FuncCall $call, array $captures): bool
    {
        if (!$call->name instanceof Name || count($call->args) !== 1) {
            return false;
        }

        $parameter = match (strtolower($call->name->toString())) {
            'constant' => 'name',
            'defined' => 'constant_name',
            default => null,
        };
        $argument = $call->args[0];
        if ($parameter === null || !$argument instanceof Node\Arg) {
            return false;
        }

        if ($argument->unpack) {
            $value = self::unpackedValue($argument->value, $parameter, $captures);
        } elseif ($argument->name === null || $argument->name->toString() === $parameter) {
            $value = self::knownValue($argument->value, $captures);
        } else {
            return false;
        }

        return is_string($value) && ltrim($value, '\\') === '__COMPILER_HALT_OFFSET__';
    }

    /** @param array<array-key, mixed> $captures */
    private static function unpackedValue(Node\Expr $expression, string $parameter, array $captures): mixed
    {
        $value = self::knownValue($expression, $captures);
        if (is_array($value)) {
            if (count($value) !== 1) {
                return null;
            }

            $key = array_key_first($value);

            return is_int($key) || $key === $parameter ? $value[$key] : null;
        }

        if (!$expression instanceof Array_ || count($expression->items) !== 1) {
            return null;
        }

        $item = $expression->items[0];
        if ($item === null || $item->byRef) {
            return null;
        }

        if ($item->unpack) {
            return self::unpackedValue($item->value, $parameter, $captures);
        }

        $key = $item->key === null ? 0 : self::knownValue($item->key, $captures);
        if (!is_int($key) && !is_string($key)) {
            return null;
        }

        // A numeric string key is normalized by PHP before argument unpacking.
        $key = array_key_first([$key => true]);

        return is_int($key) || $key === $parameter
            ? self::knownValue($item->value, $captures)
            : null;
    }

    /** @param array<array-key, mixed> $captures */
    private static function knownValue(Node\Expr $expression, array $captures): mixed
    {
        if ($expression instanceof String_ || $expression instanceof Int_) {
            return $expression->value;
        }

        if ($expression instanceof Array_) {
            $literal = ClosureLiteralValueMatcher::evaluate($expression);

            return $literal['verifiable'] ? $literal['value'] : null;
        }

        if ($expression instanceof Variable && is_string($expression->name)) {
            return $captures[$expression->name] ?? null;
        }

        if ($expression instanceof Concat) {
            $left = self::knownValue($expression->left, $captures);
            $right = self::knownValue($expression->right, $captures);

            return is_string($left) && is_string($right) ? $left . $right : null;
        }

        if ($expression instanceof ArrayDimFetch && $expression->dim !== null) {
            $array = self::knownValue($expression->var, $captures);
            $key = self::knownValue($expression->dim, $captures);

            return is_array($array) && (is_int($key) || is_string($key))
                ? ($array[$key] ?? null)
                : null;
        }

        return null;
    }
}
