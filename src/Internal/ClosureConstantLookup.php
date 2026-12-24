<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;

/** @internal Resolve constant() and defined() arguments without running user code. */
final class ClosureConstantLookup
{
    public static function parameterName(FuncCall $call): ?string
    {
        if (!$call->name instanceof Name) {
            return null;
        }

        return match (strtolower($call->name->toString())) {
            'constant' => 'name',
            'defined' => 'constant_name',
            default => null,
        };
    }

    /** @param array<array-key, mixed> $captures */
    public static function name(FuncCall $call, array $captures, bool $sourceUsesStrictTypes): ?string
    {
        $parameter = self::parameterName($call);
        if ($parameter === null) {
            return null;
        }

        // An empty spread contributes no arguments, even in a call with
        // several syntactic arguments. Both builtins accept exactly one name.
        $name = null;
        foreach ($call->args as $argument) {
            if (!$argument instanceof Node\Arg) {
                return null;
            }

            $value = self::knownValue($argument->value, $captures)['value'] ?? null;
            $key = $argument->name?->toString();
            if ($argument->unpack) {
                if ($value === []) {
                    continue;
                }
                if (!is_array($value) || count($value) !== 1) {
                    return null;
                }
                $key = array_key_first($value);
                $value = $value[$key];
            }
            if (!$sourceUsesStrictTypes && is_scalar($value)) {
                $value = (string) $value;
            }
            if ($name !== null || !is_string($value) || (is_string($key) && $key !== $parameter)) {
                return null;
            }
            $name = $value;
        }

        return $name;
    }

    /**
     * @param array<array-key, mixed> $captures
     * @return array{value: mixed}|null
     */
    private static function offsetValue(mixed $base, Node\Expr $dim, array $captures, bool $coalescing): ?array
    {
        if ($coalescing && ($base === null || is_bool($base) || is_int($base) || is_float($base))) {
            return ['value' => null];
        }

        $offset = self::knownValue($dim, $captures);
        if ($offset === null) {
            return null;
        }

        $key = ClosureLiteralValueMatcher::normalizeArrayKey($offset['value']);
        if ($key === null) {
            return null;
        }

        if (is_string($base)) {
            // String offsets use byte positions, including negative indices.
            // A null index selects byte zero. A malformed numeric prefix can warn.
            $index = $offset['value'] === null ? 0 : $key;
            $byte = WarningGuard::run(static fn (): ?string => $base[$index] ?? null);

            return $byte === null && !$coalescing ? null : ['value' => $byte];
        }

        if (!is_array($base) || (!$coalescing && !array_key_exists($key, $base))) {
            return null;
        }

        $value = $base[$key] ?? null;

        return $value instanceof Node\Expr ? null : ['value' => $value];
    }

    /** @param array<array-key, mixed> $captures */
    private static function stringPart(Node\Expr $expression, array $captures): ?string
    {
        $known = self::knownValue($expression, $captures);
        if ($known === null) {
            return null;
        }

        $value = $known['value'];

        return $value === null || is_scalar($value) ? (string) $value : null;
    }

    /**
     * Keep the original value for the short ternary. Never coerce an object or resource.
     *
     * @param array<array-key, mixed> $captures
     * @return array{value: mixed}|null
     */
    private static function condition(Node\Expr $expression, array $captures): ?array
    {
        $known = self::knownValue($expression, $captures);
        $value = $known['value'] ?? null;

        return $value === null || is_scalar($value) || is_array($value) ? $known : null;
    }

    /**
     * @param array<array-key, mixed> $captures
     * @return array{value: bool}|null
     */
    private static function logicalValue(
        BooleanAnd|LogicalAnd|BooleanOr|LogicalOr $expression,
        array $captures,
    ): ?array {
        $left = self::condition($expression->left, $captures);
        if ($left === null) {
            return null;
        }

        $isAnd = $expression instanceof BooleanAnd || $expression instanceof LogicalAnd;
        if (($isAnd && !$left['value']) || (!$isAnd && $left['value'])) {
            return ['value' => (bool) $left['value']];
        }

        $right = self::condition($expression->right, $captures);

        return $right === null ? null : ['value' => (bool) $right['value']];
    }

    /**
     * A null result means unknown; a known null value is represented separately.
     *
     * @param array<array-key, mixed> $captures
     * @return array{value: mixed}|null
     */
    private static function knownValue(Node\Expr $expression, array $captures, bool $coalescing = false): ?array
    {
        if ($expression instanceof Variable && is_string($expression->name)) {
            return array_key_exists($expression->name, $captures)
                ? ['value' => $captures[$expression->name]]
                : null;
        }

        if ($expression instanceof Array_) {
            // Keep unknown values as opaque nodes so other elements remain
            // selectable. Unknown keys and spreads still prevent resolution.
            $value = ClosureLiteralValueMatcher::arrayValue(
                $expression,
                // Taking a reference creates missing array elements with an initial null.
                static fn (Node\Expr $node, bool $byRef): array =>
                    self::knownValue($node, $captures, coalescing: $byRef) ?? ['value' => $node],
            );

            return $value === null ? null : ['value' => $value];
        }

        if ($expression instanceof InterpolatedString) {
            $value = '';
            foreach ($expression->parts as $part) {
                $text = $part instanceof InterpolatedStringPart
                    ? $part->value
                    : self::stringPart($part, $captures);
                if ($text === null) {
                    return null;
                }
                $value .= $text;
            }

            return ['value' => $value];
        }

        if ($expression instanceof Concat) {
            $left = self::stringPart($expression->left, $captures);
            $right = self::stringPart($expression->right, $captures);

            return $left !== null && $right !== null ? ['value' => $left . $right] : null;
        }

        if ($expression instanceof UnaryMinus || $expression instanceof UnaryPlus) {
            $operand = self::knownValue($expression->expr, $captures);
            if ($operand === null) {
                return null;
            }

            $value = $operand['value'];
            if (is_bool($value) || $value === null) {
                $value = (int) $value;
            } elseif (is_string($value) && is_numeric($value)) {
                $value = +$value;
            }

            return ClosureLiteralValueMatcher::signedNumber($expression, $value);
        }

        if ($expression instanceof BooleanNot) {
            $operand = self::condition($expression->expr, $captures);

            return $operand === null ? null : ['value' => !$operand['value']];
        }

        if ($expression instanceof BooleanAnd || $expression instanceof LogicalAnd
            || $expression instanceof BooleanOr || $expression instanceof LogicalOr
        ) {
            return self::logicalValue($expression, $captures);
        }

        if ($expression instanceof Identical || $expression instanceof NotIdentical) {
            $left = self::knownValue($expression->left, $captures);
            $right = self::knownValue($expression->right, $captures);
            // Partially known arrays can contain unresolved expressions.
            if ($left === null || $right === null || is_array($left['value']) || is_array($right['value'])) {
                return null;
            }

            $same = $left['value'] === $right['value'];

            return ['value' => $expression instanceof Identical ? $same : !$same];
        }

        if ($expression instanceof Ternary) {
            $condition = self::condition($expression->cond, $captures);
            if ($condition === null) {
                return null;
            }

            return $condition['value']
                ? ($expression->if === null ? $condition : self::knownValue($expression->if, $captures))
                : self::knownValue($expression->else, $captures);
        }

        if ($expression instanceof Coalesce) {
            $left = self::knownValue($expression->left, $captures, coalescing: true);
            if ($left === null) {
                return null;
            }

            return $left['value'] !== null ? $left : self::knownValue($expression->right, $captures);
        }

        if ($expression instanceof ArrayDimFetch && $expression->dim !== null) {
            $base = self::knownValue($expression->var, $captures, $coalescing);

            return $base === null
                ? null
                : self::offsetValue($base['value'], $expression->dim, $captures, $coalescing);
        }

        return ClosureLiteralValueMatcher::literalValue($expression);
    }
}
