<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use Componenta\VarExport\ScalarExporter;
use LogicException;
use PhpParser\Comment;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\PrettyPrinter\Standard;

use function implode;
use function strtr;
use function substr;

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

    /** @param Comment[] $comments */
    protected function pComments(array $comments): string
    {
        // Zend may attach a statement's preceding doc comment to a nested
        // closure created by that statement. Reindentation changes its
        // Reflection-visible bytes. Preserve comment tokens as written and
        // insert indentation only between tokens, never within them.
        return implode($this->nl, array_map(
            static fn (Comment $comment): string => $comment->getText(),
            $comments,
        ));
    }

    protected function pScalar_Float(Float_ $node): string
    {
        // Keep overflowing source literals as literals rather than constant
        // fetches, which have different Reflection default-value metadata.
        if (!is_finite($node->value)) {
            return parent::pScalar_Float($node);
        }

        return self::scalarLiteral($node->value);
    }

    protected function pScalar_String(String_ $node): string
    {
        // The upstream string printer can silently discard bytes when a
        // PCRE replacement fails. Use the same encoding as scalar exports.
        return self::scalarLiteral($node->value);
    }

    protected function pScalar_InterpolatedString(InterpolatedString $node): string
    {
        // A double-quoted expression preserves interpolation without relying
        // on the upstream PCRE check for a conflicting heredoc delimiter.
        return '"' . $this->pEncapsList($node->parts, '"') . '"';
    }

    protected function escapeString(string $string, ?string $quote): string
    {
        if ($quote === null) {
            return parent::escapeString($string, $quote);
        }

        $escaped = substr(self::scalarLiteral($string), 1, -1);

        // The upstream shell-expression printer also uses pEncapsList().
        // Double quotes are ordinary bytes inside backtick expressions.
        return $quote === '`'
            ? strtr($escaped, ['\\"' => '"', '`' => '\\`'])
            : $escaped;
    }

    private static function scalarLiteral(string|float $value): string
    {
        return new ScalarExporter()->export($value)
            ?? throw new LogicException('Expected a supported scalar literal.');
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
