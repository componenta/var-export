<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use Componenta\VarExport\Exception\ExportException;
use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use ReflectionAttribute;
use ReflectionFunction;

/** @internal */
final class ClosureAttributeMatcher
{
    /**
     * @param array<array-key, Node\AttributeGroup> $nodeGroups
     * @param list<ReflectionAttribute<object>> $reflectionAttributes
     */
    public static function matches(
        array $nodeGroups,
        array $reflectionAttributes,
        ReflectionFunction $reflection,
    ): bool {
        $nodeAttributes = [];
        foreach ($nodeGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $nodeAttributes[] = $attribute;
            }
        }

        if (count($nodeAttributes) !== count($reflectionAttributes)) {
            return false;
        }

        $deferredError = null;
        foreach ($nodeAttributes as $index => $nodeAttribute) {
            $reflectionAttribute = $reflectionAttributes[$index];
            if (
                ltrim($nodeAttribute->name->toString(), '\\')
                !== ltrim($reflectionAttribute->getName(), '\\')
            ) {
                return false;
            }

            try {
                if (!self::attributeMatches($nodeAttribute, $reflectionAttribute, $reflection)) {
                    return false;
                }
            } catch (ExportException $error) {
                $deferredError ??= $error;
            }
        }

        if ($deferredError !== null) {
            throw $deferredError;
        }

        return true;
    }

    /** @param ReflectionAttribute<object> $reflectionAttribute */
    private static function attributeMatches(
        Node\Attribute $nodeAttribute,
        ReflectionAttribute $reflectionAttribute,
        ReflectionFunction $reflection,
    ): bool {
        $runtimeSyntax = self::reflectionAttributeArgumentSyntax($reflectionAttribute);
        if ($runtimeSyntax === null) {
            throw ExportException::nonPortableClosure(
                sprintf('attribute arguments for "%s" cannot be verified safely', $reflectionAttribute->getName()),
                $reflection->getFileName() ?: null,
                $reflection->getStartLine() ?: null,
            );
        }

        if (count($nodeAttribute->args) !== count($runtimeSyntax)) {
            return false;
        }

        if ($nodeAttribute->args === []) {
            return true;
        }

        foreach ($nodeAttribute->args as $argumentIndex => $argument) {
            if ($argument->value instanceof New_
                && !ClosureLiteralValueMatcher::reflectionExpressionMayExecute($runtimeSyntax[$argumentIndex])
            ) {
                return false;
            }
        }

        if (array_any($runtimeSyntax, ClosureLiteralValueMatcher::reflectionExpressionMayExecute(...))) {
            throw ExportException::nonPortableClosure(
                sprintf(
                    'attribute arguments for "%s" cannot be verified without executing user code',
                    $reflectionAttribute->getName(),
                ),
                $reflection->getFileName() ?: null,
                $reflection->getStartLine() ?: null,
            );
        }

        $sourceArguments = [];
        foreach ($nodeAttribute->args as $argumentIndex => $argument) {
            $source = ClosureLiteralValueMatcher::evaluate($argument->value);
            if (!$source['verifiable']) {
                throw ExportException::nonPortableClosure(
                    sprintf(
                        'attribute arguments for "%s" cannot be verified safely',
                        $reflectionAttribute->getName(),
                    ),
                    $reflection->getFileName() ?: null,
                    $reflection->getStartLine() ?: null,
                );
            }

            $sourceArguments[$argument->name?->toString() ?? $argumentIndex] = $source['value'];
        }

        try {
            $runtimeArguments = ReflectionMetadataGuard::evaluate($reflectionAttribute->getArguments(...));
        } catch (\Error | \ErrorException $error) {
            throw new ExportException(
                sprintf('Cannot verify runtime arguments for attribute "%s".', $reflectionAttribute->getName()),
                ['attribute' => $reflectionAttribute->getName()],
                $reflection->getFileName() ?: null,
                $reflection->getStartLine() ?: null,
                $error,
            );
        }

        if (!ClosureLiteralValueMatcher::sameValue($sourceArguments, $runtimeArguments)) {
            return false;
        }

        return true;
    }

    /**
     * @param ReflectionAttribute<object> $attribute
     * @return list<string>|null
     */
    private static function reflectionAttributeArgumentSyntax(ReflectionAttribute $attribute): ?array
    {
        // Reflection renders a fixed, line-oriented representation. Validate
        // the complete structure before inspecting potentially executable
        // argument syntax. Do not depend on application PCRE limits.
        $description = str_replace("\r\n", "\n", (string) $attribute);
        $lines = explode("\n", rtrim($description, "\n"));
        $heading = 'Attribute [ ' . $attribute->getName() . ' ]';
        if ($lines === [$heading]) {
            return [];
        }

        if (count($lines) < 5 || $lines[0] !== $heading . ' {' || array_slice($lines, -2) !== ['  }', '}']) {
            return null;
        }

        $arguments = array_slice($lines, 2, -2);
        if ($lines[1] !== sprintf('  - Arguments [%d] {', count($arguments))) {
            return null;
        }

        $syntax = [];
        foreach ($arguments as $index => $argument) {
            $prefix = sprintf('    Argument #%d [ ', $index);
            if (!str_starts_with($argument, $prefix) || !str_ends_with($argument, ' ]')) {
                return null;
            }

            $syntax[] = self::stripArgumentName(substr($argument, strlen($prefix), -2));
        }

        return $syntax;
    }

    private static function stripArgumentName(string $syntax): string
    {
        $separator = strpos($syntax, ' = ');
        if ($separator === false) {
            return $syntax;
        }

        // PHP's lexer validates the identifier, including non-ASCII bytes
        // and keywords allowed as named arguments. A separator inside a
        // quoted value must not cause any of its syntax to be discarded.
        $tokens = \PhpToken::tokenize('<?php $' . substr($syntax, 0, $separator));
        if (count($tokens) !== 2 || !$tokens[1]->is(T_VARIABLE)) {
            return $syntax;
        }

        return substr($syntax, $separator + 3);
    }
}
