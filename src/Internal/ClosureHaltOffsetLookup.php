<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;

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
            $value = self::knownValue($argument->value, $captures)['value'] ?? null;
        } else {
            return false;
        }

        return is_string($value) && ltrim($value, '\\') === '__COMPILER_HALT_OFFSET__';
    }

    /** @param array<array-key, mixed> $captures */
    private static function unpackedValue(Node\Expr $expression, string $parameter, array $captures): mixed
    {
        $value = self::knownValue($expression, $captures)['value'] ?? null;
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

        $key = $item->key === null ? 0 : self::knownKey($item->key, $captures);
        if ($key === null) {
            return null;
        }

        // A numeric string key is normalized by PHP before argument unpacking.
        $key = array_key_first([$key => true]);

        return is_int($key) || $key === $parameter
            ? (self::knownValue($item->value, $captures)['value'] ?? null)
            : null;
    }

    /** @param array<array-key, mixed> $captures */
    private static function knownKey(Node\Expr $expression, array $captures): int|string|null
    {
        $known = self::knownValue($expression, $captures);

        return $known === null ? null : ClosureLiteralValueMatcher::normalizeArrayKey($known['value']);
    }

    /**
     * A null result means unknown; a known null value is represented separately.
     *
     * @param array<array-key, mixed> $captures
     * @return array{value: mixed}|null
     */
    private static function knownValue(Node\Expr $expression, array $captures): ?array
    {
        if ($expression instanceof Variable && is_string($expression->name)) {
            return array_key_exists($expression->name, $captures)
                ? ['value' => $captures[$expression->name]]
                : null;
        }

        if ($expression instanceof Concat) {
            $left = self::knownValue($expression->left, $captures)['value'] ?? null;
            $right = self::knownValue($expression->right, $captures)['value'] ?? null;

            return is_string($left) && is_string($right) ? ['value' => $left . $right] : null;
        }

        if ($expression instanceof Ternary) {
            $condition = self::knownValue($expression->cond, $captures);
            if ($condition === null) {
                return null;
            }

            // Do not convert objects or resources while analyzing source.
            $value = $condition['value'];
            if ($value !== null && !is_scalar($value) && !is_array($value)) {
                return null;
            }

            return $value
                ? ($expression->if === null ? $condition : self::knownValue($expression->if, $captures))
                : self::knownValue($expression->else, $captures);
        }

        if ($expression instanceof Coalesce) {
            $left = self::knownValue($expression->left, $captures);
            if ($left === null) {
                return null;
            }

            return $left['value'] !== null ? $left : self::knownValue($expression->right, $captures);
        }

        if ($expression instanceof ArrayDimFetch && $expression->dim !== null) {
            $array = self::knownValue($expression->var, $captures)['value'] ?? null;
            $key = self::knownKey($expression->dim, $captures);

            return is_array($array) && $key !== null && array_key_exists($key, $array)
                ? ['value' => $array[$key]]
                : null;
        }

        $literal = ClosureLiteralValueMatcher::evaluate($expression);

        return $literal['verifiable'] ? ['value' => $literal['value']] : null;
    }
}
