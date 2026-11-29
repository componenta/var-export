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
        $description = (string) $attribute;
        if (preg_match('/^Attribute \[ [^\r\n]+ \]\r?\n?$/D', $description) === 1) {
            return [];
        }

        if (preg_match('/^\s*- Arguments \[(\d+)\] \{$/m', $description, $header) !== 1) {
            return null;
        }

        $count = preg_match_all('/^\s*Argument #\d+ \[ (.*) \]$/m', $description, $matches);
        if ($count === false || $count !== (int) $header[1]) {
            return null;
        }

        return array_map(
            // Reflection renders named arguments as "name = value". Strip
            // the label: it is not a reference to a constant.
            static fn (string $syntax): string => preg_replace('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]* = /', '', $syntax)
                ?? $syntax,
            $matches[1],
        );
    }
}
