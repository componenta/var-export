<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\PrettyPrinter\Standard;

/**
 * Preserve runtime documentation on the exported closure and source
 * documentation attached directly to nested closure expressions. The
 * standard expression printer omits those comments.
 *
 * @internal
 */
final class ClosurePrettyPrinter extends Standard
{
    public const string DOC_COMMENT_ATTRIBUTE = 'componentaRuntimeClosureDocComment';

    protected function pExpr_Closure(Closure $node): string
    {
        return $this->documentation($node) . parent::pExpr_Closure($node);
    }

    protected function pExpr_ArrowFunction(ArrowFunction $node, int $precedence, int $lhsPrecedence): string
    {
        return $this->documentation($node) . parent::pExpr_ArrowFunction($node, $precedence, $lhsPrecedence);
    }

    private function documentation(Closure|ArrowFunction $node): string
    {
        // A false runtime value is authoritative for the root. Nested
        // closures have not been executed and only have source metadata.
        $comment = $node->hasAttribute(self::DOC_COMMENT_ATTRIBUTE)
            ? $node->getAttribute(self::DOC_COMMENT_ATTRIBUTE)
            : $node->getDocComment()?->getText();

        return is_string($comment) ? $comment . ' ' : '';
    }
}
