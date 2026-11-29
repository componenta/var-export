<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\PrettyPrinter\Standard;

/**
 * Preserve the root closure's runtime documentation comment. The standard
 * expression printer ignores comments attached to closure expressions.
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
        $comment = $node->getAttribute(self::DOC_COMMENT_ATTRIBUTE);

        return is_string($comment) ? $comment . ' ' : '';
    }
}
