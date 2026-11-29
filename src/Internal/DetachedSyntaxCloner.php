<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node;
use PhpParser\Node\Const_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeVisitorAbstract;

/**
 * Copy a syntax subtree for transformation, without retaining mutable links
 * to its original cache or lexical ancestors. Format-preserving printing is
 * not used, so PHP-Parser's origNode links are unnecessary.
 *
 * @internal
 */
final class DetachedSyntaxCloner extends NodeVisitorAbstract
{
    public function enterNode(Node $node): Node
    {
        $copy = clone $node;
        $attributes = $copy->getAttributes();
        unset($attributes['parent'], $attributes['origNode'], $attributes['weak_parent']);

        // NameResolver stores namespace fallback names in attributes, outside
        // the structural children that NodeTraverser visits.
        foreach ($attributes as $name => $value) {
            if ($value instanceof Name) {
                $attributes[$name] = clone $value;
            }
        }
        $copy->setAttributes($attributes);

        // Names of named declarations are also nonstructural metadata.
        if (($copy instanceof ClassLike || $copy instanceof Function_ || $copy instanceof Const_)
            && isset($copy->namespacedName)
        ) {
            $copy->namespacedName = clone $copy->namespacedName;
        }

        return $copy;
    }
}
