<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure as ClosureNode;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Property;
use ReflectionFunction;

/** @internal */
final class ClosureSourceOwnerMatcher
{
    public static function matches(
        ClosureNode|ArrowFunction $node,
        ReflectionFunction $reflection,
    ): bool {
        [$runtimeDepth, $runtimeName] = self::closureNameParts($reflection->getName());
        if (self::closureDepth($node) !== $runtimeDepth) {
            return false;
        }

        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node) {
            if ($parent instanceof Function_) {
                $function = $parent->namespacedName?->toString() ?? $parent->name->toString();

                return str_starts_with($runtimeName, $function . '():');
            }

            if ($parent instanceof ClassMethod || $parent instanceof PropertyHook) {
                if ($parent instanceof ClassMethod) {
                    $method = $parent->name->toString();
                } else {
                    $property = $parent->getAttribute('parent');
                    if ($property instanceof Property) {
                        $propertyName = $property->props[0]->name->toString();
                    } elseif ($property instanceof Param
                        && $property->var instanceof Variable
                        && is_string($property->var->name)
                    ) {
                        $propertyName = $property->var->name;
                    } else {
                        return false;
                    }

                    $method = '
                }
                $class = $parent->getAttribute('parent');
                while ($class instanceof Node && !$class instanceof ClassLike) {
                    $class = $class->getAttribute('parent');
                }

                if (!$class instanceof ClassLike || $class->name === null) {
                    return false;
                }

                $owner = $class->namespacedName?->toString() ?? $class->name->toString();

                return str_starts_with($runtimeName, $owner . '::' . $method . '():');
            }

            $parent = $parent->getAttribute('parent');
        }

        $filename = $reflection->getFileName();

        return $filename !== false && str_starts_with($runtimeName, $filename . ':');
    }

    private static function closureDepth(ClosureNode|ArrowFunction $node): int
    {
        $depth = 0;
        $current = $node;

        while (true) {
            if ($current instanceof ClosureNode || $current instanceof ArrowFunction) {
                ++$depth;
            }

            $parent = $current->getAttribute('parent');
            if (!$parent instanceof Node
                || $parent instanceof Function_
                || $parent instanceof ClassMethod
                || $parent instanceof PropertyHook
            ) {
                return $depth;
            }

            $current = $parent;
        }
    }

    /** @return array{int, string} */
    private static function closureNameParts(string $name): array
    {
        $depth = 0;
        while (str_starts_with($name, '{closure:')) {
            ++$depth;
            $name = substr($name, strlen('{closure:'));
        }

        return [$depth, $name];
    }
}
 . $propertyName . '::' . $parent->name->toString();
                }
                $class = $parent->getAttribute('parent');
                while ($class instanceof Node && !$class instanceof ClassLike) {
                    $class = $class->getAttribute('parent');
                }

                if (!$class instanceof ClassLike || $class->name === null) {
                    return false;
                }

                $owner = $class->namespacedName?->toString() ?? $class->name->toString();

                return str_starts_with($runtimeName, $owner . '::' . $method . '():');
            }

            $parent = $parent->getAttribute('parent');
        }

        $filename = $reflection->getFileName();

        return $filename !== false && str_starts_with($runtimeName, $filename . ':');
    }

    private static function closureDepth(ClosureNode|ArrowFunction $node): int
    {
        $depth = 0;
        $current = $node;

        while (true) {
            if ($current instanceof ClosureNode || $current instanceof ArrowFunction) {
                ++$depth;
            }

            $parent = $current->getAttribute('parent');
            if (!$parent instanceof Node || $parent instanceof Function_ || $parent instanceof ClassMethod) {
                return $depth;
            }

            $current = $parent;
        }
    }

    /** @return array{int, string} */
    private static function closureNameParts(string $name): array
    {
        $depth = 0;
        while (str_starts_with($name, '{closure:')) {
            ++$depth;
            $name = substr($name, strlen('{closure:'));
        }

        return [$depth, $name];
    }
}
