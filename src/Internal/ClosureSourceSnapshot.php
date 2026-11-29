<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure as ClosureNode;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\NodeFinder;
use PhpParser\Token;

/** @internal */
final readonly class ClosureSourceSnapshot
{
    /** @var array<int, array<int, list<ClosureNode|ArrowFunction>>> */
    private array $byLocation;

    /** @var list<Declare_> */
    private array $declarations;

    /**
     * @param array<array-key, Node> $statements
     * @param array<array-key, Token> $tokens
     */
    public function __construct(private string $source, array $statements, array $tokens)
    {
        $finder = new NodeFinder();
        $nodes = $finder->find(
            $statements,
            static fn (Node $node): bool => $node instanceof ClosureNode || $node instanceof ArrowFunction,
        );
        $byLocation = [];
        foreach ($nodes as $node) {
            if ($node instanceof ClosureNode || $node instanceof ArrowFunction) {
                $start = self::keywordLine($node, $tokens);
                $end = self::reflectionEndLine($node, $tokens);
                $byLocation[$end][$start][] = $node;
            }
        }

        $this->byLocation = $byLocation;
        $this->declarations = array_values($finder->findInstanceOf($statements, Declare_::class));
    }

    public function matchesSource(string $source): bool
    {
        return $this->source === $source;
    }

    public function sourceByteLength(): int
    {
        return strlen($this->source);
    }

    /** @return list<ClosureNode|ArrowFunction> */
    public function candidatesAt(int $startLine, int $endLine): array
    {
        return $this->byLocation[$endLine][$startLine] ?? [];
    }

    /** @return list<Declare_> */
    public function declarations(): array
    {
        return $this->declarations;
    }

    /** @param array<array-key, Token> $tokens */
    private static function keywordLine(ClosureNode|ArrowFunction $node, array $tokens): int
    {
        // Reflection starts at function/fn, not at an attribute or static modifier.
        $position = $node->getStartTokenPos();
        foreach ($node->attrGroups as $group) {
            $position = $group->getEndTokenPos() + 1;
        }

        $keyword = $node instanceof ArrowFunction ? T_FN : T_FUNCTION;
        while (isset($tokens[$position])) {
            $token = $tokens[$position++];
            if ($token->id === $keyword) {
                return $token->line;
            }

            if (!in_array($token->id, [T_STATIC, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                break;
            }
        }

        throw new \LogicException('Unable to locate the closure keyword in the parsed source.');
    }

    /** @param array<array-key, Token> $tokens */
    private static function reflectionEndLine(ClosureNode|ArrowFunction $node, array $tokens): int
    {
        if ($node instanceof ClosureNode) {
            return $node->getEndLine();
        }

        // Zend reduces an arrow expression with a lookahead token already
        // read. Reflection records that token's line, even if the delimiter
        // is on a later line than the last token of the arrow's body.
        $position = $node->getEndTokenPos() + 1;
        while (isset($tokens[$position])) {
            $token = $tokens[$position++];
            if (!in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $token->line;
            }
        }

        return $node->getEndLine();
    }
}
