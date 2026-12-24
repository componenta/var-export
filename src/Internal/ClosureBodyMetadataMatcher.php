<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use Componenta\VarExport\Exception\ExportException;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Coalesce as CoalesceAssignment;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\Closure as ClosureNode;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Static_;
use ReflectionFunction;
use ReflectionReference;

/** @internal */
final class ClosureBodyMetadataMatcher
{
    private const bool NESTED_ARROW_PARAMETERS_SHADOW_CAPTURES = PHP_VERSION_ID >= 80600;

    public static function matches(ClosureNode|ArrowFunction $node, ReflectionFunction $reflection): bool
    {
        return self::nodeIsGenerator($node) === $reflection->isGenerator()
            && !self::ownScopeContains($node, Static_::class)
            && self::captureMetadataMatches($node, $reflection);
    }

    private static function captureMetadataMatches(
        ClosureNode|ArrowFunction $node,
        ReflectionFunction $reflection,
    ): bool {
        $usedVariables = $reflection->getClosureUsedVariables();
        $runtimeNames = array_keys($usedVariables);

        if ($node instanceof ArrowFunction) {
            $required = self::arrowCaptureNames($node);
            $possible = self::arrowCaptureNames($node, includeOptional: true);

            if (array_diff($runtimeNames, $possible) !== []) {
                return false;
            }

            // PHP does not capture an undefined variable, even if the arrow
            // reads it unconditionally. Missing required names are uncertain,
            // not proof that this is a different source expression.
            if (array_diff($required, $runtimeNames) !== []) {
                throw new ExportException(
                    'Closure source no longer matches verifiable runtime capture metadata.',
                    ['reason' => 'missing required arrow captures'],
                    $reflection->getFileName() ?: null,
                    $reflection->getStartLine() ?: null,
                );
            }

            // Reflection preserves implicit capture order. Compare it only
            // when every expression kind has a known Zend traversal order.
            if (count($runtimeNames) > 1) {
                $ordered = [];
                if (self::collectKnownCaptureOrder($node->expr, $ordered)) {
                    return array_values(array_intersect(array_keys($ordered), $runtimeNames)) === $runtimeNames;
                }
            }

            return true;
        }

        $sourceNames = [];
        foreach ($node->uses as $use) {
            if (!is_string($use->var->name)) {
                return false;
            }

            $name = $use->var->name;
            if (!array_key_exists($name, $usedVariables)) {
                return false;
            }

            if ($use->byRef !== (ReflectionReference::fromArrayElement($usedVariables, $name) !== null)) {
                return false;
            }

            $sourceNames[] = $name;
        }

        // Explicit use lists have a stable observable order in Reflection.
        // Do not collapse distinct same-line closure candidates into a set.
        return $sourceNames === $runtimeNames;
    }

    /**
     * @param array<string, true> $names
     */
    private static function collectKnownCaptureOrder(Node $node, array &$names): bool
    {
        if ($node instanceof Variable && is_string($node->name)) {
            $names[$node->name] = true;

            return true;
        }

        if ($node instanceof Node\Expr\BinaryOp) {
            return self::collectKnownCaptureOrder($node->left, $names)
                && self::collectKnownCaptureOrder($node->right, $names);
        }

        if ($node instanceof Node\Expr\Ternary) {
            return self::collectKnownCaptureOrder($node->cond, $names)
                && ($node->if === null || self::collectKnownCaptureOrder($node->if, $names))
                && self::collectKnownCaptureOrder($node->else, $names);
        }

        if ($node instanceof Node\Expr\UnaryMinus
            || $node instanceof Node\Expr\UnaryPlus
            || $node instanceof Node\Expr\BooleanNot
            || $node instanceof Node\Expr\BitwiseNot
            || $node instanceof Node\Expr\Cast
        ) {
            return self::collectKnownCaptureOrder($node->expr, $names);
        }

        if ($node instanceof ArrayDimFetch) {
            return self::collectKnownCaptureOrder($node->var, $names)
                && ($node->dim === null || self::collectKnownCaptureOrder($node->dim, $names));
        }

        if ($node instanceof ArrowFunction && self::NESTED_ARROW_PARAMETERS_SHADOW_CAPTURES) {
            // A shadowed read no longer reserves a position in the outer
            // capture list. A later outer read may still capture that name.
            $nested = [];
            if (!self::collectKnownCaptureOrder($node->expr, $nested)) {
                return false;
            }

            self::excludeParameters($node, $nested);
            $names += $nested;

            return true;
        }

        if ($node instanceof ArrowFunction || $node instanceof Empty_) {
            return self::collectKnownCaptureOrder($node->expr, $names);
        }

        if ($node instanceof ClosureNode) {
            // The outer arrow captures the nested closure's explicit use
            // list, never its body or parameters.
            foreach ($node->uses as $use) {
                if (!self::collectKnownCaptureOrder($use->var, $names)) {
                    return false;
                }
            }

            return true;
        }

        if ($node instanceof Node\Expr\FuncCall) {
            return self::collectKnownCaptureSequence([$node->name, ...$node->args], $names);
        }

        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            return self::collectKnownCaptureSequence([$node->var, $node->name, ...$node->args], $names);
        }

        if ($node instanceof Node\Expr\StaticCall) {
            return self::collectKnownCaptureSequence([$node->class, $node->name, ...$node->args], $names);
        }

        if ($node instanceof Node\Expr\New_) {
            return self::collectKnownCaptureSequence([$node->class, ...$node->args], $names);
        }

        if ($node instanceof Node\Arg) {
            return self::collectKnownCaptureOrder($node->value, $names);
        }

        if ($node instanceof Node\Scalar\InterpolatedString) {
            return self::collectKnownCaptureSequence($node->parts, $names);
        }

        if ($node instanceof Isset_) {
            return self::collectKnownCaptureSequence($node->vars, $names);
        }

        if (!$node instanceof Array_) {
            return $node instanceof Node\Name
                || $node instanceof Node\Identifier
                || $node instanceof Node\VariadicPlaceholder
                || $node instanceof Node\InterpolatedStringPart
                || $node instanceof Node\Scalar\Int_
                || $node instanceof Node\Scalar\Float_
                || $node instanceof Node\Scalar\String_
                || $node instanceof Node\Expr\ConstFetch;
        }

        foreach ($node->items as $item) {
            // Zend's ZEND_AST_ARRAY_ELEM stores the value before the key.
            // The PHP-Parser node visits them in the opposite order.
            if ($item === null
                || !self::collectKnownCaptureOrder($item->value, $names)
                || ($item->key !== null && !self::collectKnownCaptureOrder($item->key, $names))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array-key, Node> $nodes
     * @param array<string, true> $names
     */
    private static function collectKnownCaptureSequence(array $nodes, array &$names): bool
    {
        foreach ($nodes as $node) {
            if (!self::collectKnownCaptureOrder($node, $names)) {
                return false;
            }
        }

        return true;
    }

    private static function nodeIsGenerator(ClosureNode|ArrowFunction $node): bool
    {
        return self::ownScopeContains($node, Yield_::class)
            || self::ownScopeContains($node, YieldFrom::class);
    }

    /** @param class-string<Node> $nodeClass */
    private static function ownScopeContains(Node $node, string $nodeClass): bool
    {
        foreach ($node->getSubNodeNames() as $subNodeName) {
            $value = $node->{$subNodeName};
            if ($value instanceof Node) {
                if (self::ownScopeChildContains($value, $nodeClass)) {
                    return true;
                }

                continue;
            }

            if (!is_array($value)) {
                continue;
            }

            foreach ($value as $child) {
                if ($child instanceof Node && self::ownScopeChildContains($child, $nodeClass)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param class-string<Node> $nodeClass */
    private static function ownScopeChildContains(Node $node, string $nodeClass): bool
    {
        if ($node instanceof $nodeClass) {
            return true;
        }

        if ($node instanceof Node\FunctionLike || $node instanceof ClassLike) {
            return false;
        }

        return self::ownScopeContains($node, $nodeClass);
    }

    /** @return list<string> */
    public static function arrowCaptureNames(ArrowFunction $node, bool $includeOptional = false): array
    {
        $names = [];
        self::collectReadVariableNames($node->expr, $names, $includeOptional);

        foreach ([
            'GLOBALS',
            '_SERVER',
            '_GET',
            '_POST',
            '_FILES',
            '_COOKIE',
            '_SESSION',
            '_REQUEST',
            '_ENV',
        ] as $automaticGlobal) {
            unset($names[$automaticGlobal]);
        }

        self::excludeParameters($node, $names);

        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /** @param array<string, true> $names */
    private static function excludeParameters(ArrowFunction $node, array &$names): void
    {
        foreach ($node->params as $parameter) {
            if ($parameter->var instanceof Variable && is_string($parameter->var->name)) {
                unset($names[$parameter->var->name]);
            }
        }
    }

    /**
     * @param Node|array<mixed>|null $node
     * @param array<string, true> $names
     */
    private static function collectReadVariableNames(Node|array|null $node, array &$names, bool $includeOptional = false): void
    {
        if ($node === null) {
            return;
        }

        if (is_array($node)) {
            foreach ($node as $child) {
                if ($child instanceof Node) {
                    self::collectReadVariableNames($child, $names, $includeOptional);
                }
            }

            return;
        }

        if ($node instanceof Variable) {
            if (is_string($node->name)) {
                $names[$node->name] = true;
            } elseif ($node->name instanceof Node) {
                self::collectReadVariableNames($node->name, $names, $includeOptional);
            }

            return;
        }

        if ($node instanceof Assign || $node instanceof AssignRef) {
            if ($includeOptional) {
                self::collectReadVariableNames($node->var, $names, true);
            } else {
                self::collectAssignmentTargetReads($node->var, $names);
            }
            self::collectReadVariableNames($node->expr, $names, $includeOptional);

            return;
        }

        if (!$includeOptional && $node instanceof Isset_) {
            foreach ($node->vars as $variable) {
                self::collectQuietAccessReads($variable, $names);
            }

            return;
        }

        if (!$includeOptional && $node instanceof Empty_) {
            self::collectQuietAccessReads($node->expr, $names);

            return;
        }

        if (!$includeOptional && $node instanceof Coalesce) {
            self::collectQuietAccessReads($node->left, $names);
            self::collectReadVariableNames($node->right, $names);

            return;
        }

        if (!$includeOptional && $node instanceof CoalesceAssignment) {
            self::collectQuietAccessReads($node->var, $names);
            self::collectReadVariableNames($node->expr, $names);

            return;
        }

        if ($node instanceof ClosureNode) {
            foreach ($node->uses as $use) {
                if (is_string($use->var->name)) {
                    $names[$use->var->name] = true;
                }
            }

            return;
        }

        if ($node instanceof ArrowFunction) {
            if ($includeOptional && !self::NESTED_ARROW_PARAMETERS_SHADOW_CAPTURES) {
                // PHP 8.4 and 8.5 can capture a shadowed name if it exists.
                self::collectReadVariableNames($node->expr, $names, true);
            } else {
                foreach (self::arrowCaptureNames($node, $includeOptional) as $name) {
                    $names[$name] = true;
                }
            }

            return;
        }

        foreach ($node->getSubNodeNames() as $subNodeName) {
            $subNode = $node->{$subNodeName};
            if ($subNode instanceof Node || is_array($subNode)) {
                self::collectReadVariableNames($subNode, $names, $includeOptional);
            }
        }
    }

    /**
     * A quiet access may read a missing base variable without an undefined-variable warning.
     * Index and property-name expressions still have their ordinary read semantics.
     *
     * @param array<string, true> $names
     */
    private static function collectQuietAccessReads(Node\Expr $target, array &$names): void
    {
        if ($target instanceof Variable && is_string($target->name)) {
            return;
        }

        if ($target instanceof ArrayDimFetch) {
            self::collectQuietAccessReads($target->var, $names);
            self::collectReadVariableNames($target->dim, $names);

            return;
        }

        if ($target instanceof PropertyFetch || $target instanceof NullsafePropertyFetch) {
            self::collectQuietAccessReads($target->var, $names);
            self::collectReadVariableNames($target->name, $names);

            return;
        }

        self::collectReadVariableNames($target, $names);
    }

    /** @param array<string, true> $names */
    private static function collectAssignmentTargetReads(Node\Expr $target, array &$names): void
    {
        if ($target instanceof Variable) {
            return;
        }

        if ($target instanceof ArrayDimFetch) {
            self::collectAssignmentTargetReads($target->var, $names);
            self::collectReadVariableNames($target->dim, $names);

            return;
        }

        if ($target instanceof Array_ || $target instanceof List_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    self::collectReadVariableNames($item->key, $names);
                    self::collectAssignmentTargetReads($item->value, $names);
                }
            }

            return;
        }

        self::collectReadVariableNames($target, $names);
    }
}
