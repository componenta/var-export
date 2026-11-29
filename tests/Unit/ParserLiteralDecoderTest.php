<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ParserLiteralDecoder;
use PhpParser\Error;
use PhpParser\ErrorHandler;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\Token;
use TypeError;

it('propagates unrelated parser type errors even when a previous PCRE operation failed', function (): void {
    $error = new TypeError('Unrelated parser failure.');
    $parser = new class ($error) implements Parser {
        public int $calls = 0;

        public function __construct(private readonly TypeError $error)
        {
        }

        /** @return list<Stmt>|null */
        public function parse(string $code, ?ErrorHandler $errorHandler = null): ?array
        {
            ++$this->calls;

            throw $this->error;
        }

        /** @return list<Token> */
        public function getTokens(): array
        {
            return [];
        }
    };

    $previous = ini_set('pcre.backtrack_limit', '0');
    try {
        // Ensure a stale PCRE error alone is not treated as retry evidence.
        expect(preg_match('/a+/', 'aaa'))->toBeFalse()
            ->and(preg_last_error())->toBe(PREG_BACKTRACK_LIMIT_ERROR);

        $caught = null;
        try {
            ParserLiteralDecoder::parse($parser, '<?php return 42;');
        } catch (TypeError $failure) {
            $caught = $failure;
        }

        expect($caught)->toBe($error)
            ->and($parser->calls)->toBe(1)
            ->and(ini_get('pcre.backtrack_limit'))->toBe('0');
    } finally {
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }
});

it('does not raise PCRE limits for a syntax error without literal decoding', function (): void {
    $parser = (new ParserFactory())->createForHostVersion();
    $previous = ini_set('pcre.backtrack_limit', '0');
    try {
        expect(fn (): ?array => ParserLiteralDecoder::parse($parser, '<?php return ('))
            ->toThrow(Error::class);
        expect(ini_get('pcre.backtrack_limit'))->toBe('0');
    } finally {
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }
});
