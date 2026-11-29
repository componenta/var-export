<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use Componenta\VarExport\Exception\ExportException;
use PhpParser\Node;
use PhpParser\Node\ComplexType;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure as ClosureNode;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

/** @internal */
final class ClosureSignatureMatcher
{
    /** @param list<ReflectionParameter> $parameters */
    public static function matchesShape(
        ClosureNode|ArrowFunction $node,
        ReflectionFunction $reflection,
        array $parameters,
    ): bool {
        if (
            (bool) $node->static !== $reflection->isStatic()
            || (bool) $node->byRef !== $reflection->returnsReference()
            || count($node->params) !== $reflection->getNumberOfParameters()
            || self::nodeType($node->returnType)
                !== self::reflectionType($reflection->getReturnType())
        ) {
            return false;
        }

        // Zend treats every parameter before the last required parameter as
        // required, including parameters with a syntactic default. Reflection
        // does not expose those discarded defaults.
        $requiredCount = 0;
        foreach ($node->params as $index => $parameter) {
            if ($parameter->default === null && !$parameter->variadic) {
                $requiredCount = $index + 1;
            }
        }

        if ($requiredCount !== $reflection->getNumberOfRequiredParameters()) {
            return false;
        }

        foreach ($parameters as $index => $parameter) {
            $variable = $node->params[$index]->var;
            if (
                !$variable instanceof Variable
                || !is_string($variable->name)
                || $variable->name !== $parameter->getName()
                || $node->params[$index]->byRef !== $parameter->isPassedByReference()
                || $node->params[$index]->variadic !== $parameter->isVariadic()
                || !self::parameterTypeMatches($node->params[$index], $parameter)
                || ($index >= $requiredCount && $node->params[$index]->default !== null)
                    !== $parameter->isDefaultValueAvailable()
            ) {
                return false;
            }
        }

        return true;
    }

    private static function parameterTypeMatches(
        Node\Param $node,
        ReflectionParameter $parameter,
    ): bool {
        $sourceType = self::nodeType($node->type);
        $runtimeType = self::reflectionType($parameter->getType());

        if ($sourceType === $runtimeType) {
            return true;
        }

        if (
            $sourceType === null
            || $node->type instanceof NullableType
            || $node->default === null
            || !$parameter->allowsNull()
            || ($parameter->isDefaultValueAvailable() && $parameter->isDefaultValueConstant())
        ) {
            return false;
        }

        // PHP implicitly adds null to a parameter type whose default is
        // compiled to null, including folded expressions. An unverifiable
        // default must remain a possible candidate: matchesDefault() will
        // reject or defer it without executing the source expression.
        $default = ClosureLiteralValueMatcher::evaluate($node->default);
        if ($default['verifiable'] && $default['value'] !== null) {
            return false;
        }

        $nullable = $node->type instanceof UnionType
            ? self::nodeType(new UnionType([...$node->type->types, new Identifier('null')]))
            : self::typeSet('union', ['null', $sourceType]);

        return $nullable === $runtimeType;
    }

    public static function matchesDefault(
        ?Node\Expr $default,
        ReflectionParameter $parameter,
        ReflectionFunction $reflection,
    ): bool {
        // matchesShape() has already verified effective default availability.
        // A default discarded by Zend cannot distinguish two runtime closures.
        if (!$parameter->isDefaultValueAvailable()) {
            return true;
        }

        if ($default === null) {
            return false;
        }

        if ($parameter->isDefaultValueConstant()) {
            $runtimeName = $parameter->getDefaultValueConstantName();
            $sourceName = self::constantDefaultName($default);

            if ($sourceName !== null) {
                return is_string($runtimeName)
                    && ltrim($runtimeName, '\\') === ltrim($sourceName, '\\');
            }

            // Zend can fold a conditional or a dynamic class-constant
            // expression into a direct constant fetch. A literal or direct
            // construction cannot match that metadata; an otherwise
            // unverifiable expression remains a possible source candidate.
            if ($default instanceof New_ || ClosureLiteralValueMatcher::evaluate($default)['verifiable']) {
                return false;
            }

            throw self::unverifiableDefault($parameter, $reflection);
        }

        $sourceValue = ClosureLiteralValueMatcher::evaluate($default);
        $runtimeSyntax = self::reflectionParameterDefaultSyntax($parameter);
        // A direct construction cannot be the source of a literal runtime
        // default. This rules out an unrelated object-default candidate without
        // evaluating that default or any user code.
        if ($default instanceof New_
            && $runtimeSyntax !== null
            && !ClosureLiteralValueMatcher::reflectionExpressionMayExecute($runtimeSyntax)
        ) {
            return false;
        }

        if (
            !$sourceValue['verifiable']
            || $runtimeSyntax === null
            || ClosureLiteralValueMatcher::reflectionExpressionMayExecute($runtimeSyntax)
        ) {
            throw self::unverifiableDefault($parameter, $reflection);
        }

        try {
            $runtimeValue = ReflectionMetadataGuard::evaluate($parameter->getDefaultValue(...));
        } catch (\Error | \ReflectionException | \ErrorException $error) {
            throw new ExportException(
                sprintf('Cannot verify runtime default for parameter $%s.', $parameter->getName()),
                ['parameter' => $parameter->getName()],
                $reflection->getFileName() ?: null,
                $reflection->getStartLine() ?: null,
                $error,
            );
        }

        $expected = $sourceValue['value'];
        if (is_int($expected) && self::promotesIntegerDefault($parameter->getType())) {
            $expected = (float) $expected;
        }

        return ClosureLiteralValueMatcher::sameValue($runtimeValue, $expected);
    }

    private static function unverifiableDefault(
        ReflectionParameter $parameter,
        ReflectionFunction $reflection,
    ): ExportException {
        return ExportException::nonPortableClosure(
            sprintf(
                'parameter default for $%s cannot be verified without executing user code',
                $parameter->getName(),
            ),
            $reflection->getFileName() ?: null,
            $reflection->getStartLine() ?: null,
        );
    }

    private static function nodeType(null|Identifier|Name|ComplexType $type): ?string
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof NullableType) {
            return self::typeSet('union', [
                'null',
                self::nodeType($type->type) ?? '',
            ]);
        }

        if ($type instanceof UnionType || $type instanceof IntersectionType) {
            $members = [];
            foreach ($type->types as $member) {
                $name = self::nodeType($member) ?? '';
                if ($type instanceof UnionType && $name === 'iterable') {
                    $members[] = 'Traversable';
                    $members[] = 'array';

                    continue;
                }

                $members[] = $name;
            }

            return self::typeSet($type instanceof UnionType ? 'union' : 'intersection', $members);
        }

        if ($type instanceof Identifier) {
            return strtolower($type->name);
        }

        if (!$type instanceof Name) {
            throw new \LogicException(sprintf('Unsupported parser type node %s.', $type::class));
        }

        // Reflection retains the spelling of lexical self/parent types,
        // which is distinct from explicitly naming the current class.
        // Unlike those types, the late-static return type is canonicalized.
        $name = $type->toString();

        return strtolower($name) === 'static' ? 'static' : ltrim($name, '\\');
    }

    private static function reflectionType(?ReflectionType $type): ?string
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            return self::typeSet(
                $type instanceof ReflectionUnionType ? 'union' : 'intersection',
                array_values(array_map(
                    static fn (ReflectionType $member): string => self::reflectionType($member) ?? '',
                    $type->getTypes(),
                )),
            );
        }

        if (!$type instanceof ReflectionNamedType) {
            return (string) $type;
        }

        $name = $type->isBuiltin()
            ? strtolower($type->getName())
            : ltrim($type->getName(), '\\');

        if ($type->allowsNull() && !in_array($name, ['mixed', 'null'], true)) {
            return self::typeSet('union', ['null', $name]);
        }

        return $name;
    }

    /** @param list<string> $members */
    private static function typeSet(string $kind, array $members): string
    {
        if ($kind === 'union') {
            // Zend retains the relative order of class and intersection
            // members, but normalizes the order of builtin union members.
            // Preserve the observable distinction without confusing
            // equivalent builtin orderings or nullable shorthand.
            $classMembers = [];
            $builtinMembers = [];
            foreach ($members as $member) {
                if (in_array($member, [
                    'array', 'bool', 'callable', 'false', 'float', 'int',
                    'iterable', 'mixed', 'never', 'null', 'object', 'static',
                    'string', 'true', 'void',
                ], true)) {
                    $builtinMembers[] = $member;
                } else {
                    $classMembers[] = $member;
                }
            }

            sort($builtinMembers);
            $members = [...$classMembers, ...$builtinMembers];
        }

        return sprintf('%s(%s)', $kind, implode(',', $members));
    }

    private static function promotesIntegerDefault(?ReflectionType $type): bool
    {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName() === 'float';
        }

        if (!$type instanceof ReflectionUnionType) {
            return false;
        }

        $hasFloat = false;
        foreach ($type->getTypes() as $member) {
            if (!$member instanceof ReflectionNamedType) {
                continue;
            }

            if ($member->getName() === 'int') {
                return false;
            }

            if ($member->getName() === 'float') {
                $hasFloat = true;
            }
        }

        return $hasFloat;
    }

    private static function reflectionParameterDefaultSyntax(ReflectionParameter $parameter): ?string
    {
        $signature = (string) $parameter;
        $marker = ' = ';
        $start = strpos($signature, $marker);
        $end = strrpos($signature, ' ]');
        if ($start === false || $end === false) {
            return null;
        }

        $start += strlen($marker);

        return $end < $start ? null : substr($signature, $start, $end - $start);
    }

    private static function constantDefaultName(Node\Expr $default): ?string
    {
        if ($default instanceof ConstFetch) {
            $namespaced = $default->name->getAttribute('namespacedName');

            return $namespaced instanceof Name
                ? $namespaced->toString()
                : $default->name->toString();
        }

        if (!$default instanceof ClassConstFetch || !$default->class instanceof Name || !$default->name instanceof Identifier) {
            return null;
        }

        // Reflection retains self:: and parent:: for default constants even
        // when the class scope is known. NameResolver has already qualified
        // ordinary class names; special class names must remain lexical.
        return $default->class->toString() . '::' . $default->name->name;
    }
}
