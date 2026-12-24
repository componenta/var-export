<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use AssertionError;
use Componenta\VarExport\Internal\ParserLiteralDecoder;
use ErrorException;
use LogicException;
use PhpParser\Error;
use PhpParser\ErrorHandler;
use PhpParser\Node\Stmt;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\Token;
use Throwable;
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
        $matched = preg_match('/a+/', 'aaa');
        $pcreError = preg_last_error();
        expect($matched)->toBeFalse()->and($pcreError)->toBe(PREG_BACKTRACK_LIMIT_ERROR);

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


/**
 * Fault injection at the parser boundary. Real PCRE calls establish the
 * native error state independently of the decoder's retry implementation.
 */
final class LiteralDecoderRetryProbe implements Parser
{
    /** @var list<array{string|false, string|false}> */
    public array $attempts = [];

    /** @var list<int> */
    public array $errors = [];

    public readonly TypeError $failure;

    /** @param list<string> $patterns */
    public function __construct(private readonly array $patterns)
    {
        $this->failure = new TypeError(
            'PhpParser\\Node\\Scalar\\String_::parseEscapeSequences(): Return value must be of type string, null returned',
        );
    }

    /** @return list<Stmt> */
    public function parse(string $code, ?ErrorHandler $errorHandler = null): array
    {
        $index = count($this->attempts);
        $this->attempts[] = [ini_get('pcre.backtrack_limit'), ini_get('pcre.recursion_limit')];

        if (isset($this->patterns[$index])) {
            $matched = preg_match($this->patterns[$index], 'aaa');
            $this->errors[] = preg_last_error();
            if ($matched !== false) {
                throw new LogicException('The injected PCRE exhaustion did not occur.');
            }

            throw $this->failure;
        }

        return [];
    }

    /** @return list<Token> */
    public function getTokens(): array
    {
        return [];
    }
}

it('retries both exhausted PCRE limits at most once and restores the caller configuration', function (bool $terminalFailure): void {
    $patterns = ['/(*NO_JIT)a+/', '/(*NO_JIT)a+/'];
    if ($terminalFailure) {
        $patterns[] = '/(*NO_JIT)(*LIMIT_MATCH=1)a+/';
    }

    $parser = new LiteralDecoderRetryProbe($patterns);
    $backtrack = ini_set('pcre.backtrack_limit', '0');
    $recursion = ini_set('pcre.recursion_limit', '0');

    try {
        $caught = null;
        $result = null;
        try {
            $result = ParserLiteralDecoder::parse($parser, '<?php');
        } catch (TypeError $error) {
            $caught = $error;
        }

        expect($parser->attempts)->toBe([
            ['0', '0'],
            ['1000000', '0'],
            ['1000000', '100000'],
        ])
            ->and($parser->errors)->toBe($terminalFailure
                ? [PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR, PREG_BACKTRACK_LIMIT_ERROR]
                : [PREG_BACKTRACK_LIMIT_ERROR, PREG_RECURSION_LIMIT_ERROR])
            ->and(ini_get('pcre.backtrack_limit'))->toBe('0')
            ->and(ini_get('pcre.recursion_limit'))->toBe('0')
            ->and($caught)->toBe($terminalFailure ? $parser->failure : null)
            ->and($result)->toBe($terminalFailure ? null : []);
    } finally {
        if ($backtrack !== false) {
            ini_set('pcre.backtrack_limit', $backtrack);
        }
        if ($recursion !== false) {
            ini_set('pcre.recursion_limit', $recursion);
        }
    }
})->with([false, true]);

it('does not retry a resource failure when its configured limit already meets the retry ceiling', function (
    string $pattern,
    int $errorCode,
    string $backtrackLimit,
    string $recursionLimit,
): void {
    $parser = new LiteralDecoderRetryProbe([$pattern]);
    $backtrack = ini_set('pcre.backtrack_limit', $backtrackLimit);
    $recursion = ini_set('pcre.recursion_limit', $recursionLimit);

    try {
        $caught = null;
        try {
            ParserLiteralDecoder::parse($parser, '<?php');
        } catch (TypeError $error) {
            $caught = $error;
        }

        expect($caught)->toBe($parser->failure)
            ->and($parser->attempts)->toBe([[$backtrackLimit, $recursionLimit]])
            ->and($parser->errors)->toBe([$errorCode])
            ->and(ini_get('pcre.backtrack_limit'))->toBe($backtrackLimit)
            ->and(ini_get('pcre.recursion_limit'))->toBe($recursionLimit);
    } finally {
        if ($backtrack !== false) {
            ini_set('pcre.backtrack_limit', $backtrack);
        }
        if ($recursion !== false) {
            ini_set('pcre.recursion_limit', $recursion);
        }
    }
})->with([
    'backtracking at ceiling' => ['/(*NO_JIT)(*LIMIT_MATCH=1)a+/', PREG_BACKTRACK_LIMIT_ERROR, '1000000', '100000'],
    'backtracking above ceiling' => ['/(*NO_JIT)(*LIMIT_MATCH=1)a+/', PREG_BACKTRACK_LIMIT_ERROR, '2000000', '100000'],
    'recursion at ceiling' => ['/(*NO_JIT)(*LIMIT_DEPTH=1)a+/', PREG_RECURSION_LIMIT_ERROR, '1000000', '100000'],
    'recursion above ceiling' => ['/(*NO_JIT)(*LIMIT_DEPTH=1)a+/', PREG_RECURSION_LIMIT_ERROR, '1000000', '200000'],
]);

it('does not mistake an assertion or an unrelated type error for the known decoder failure', function (Throwable $failure): void {
    $parser = new class ($failure) implements Parser {
        public int $calls = 0;

        public function __construct(private readonly Throwable $failure)
        {
        }

        /** @return list<Stmt>|null */
        public function parse(string $code, ?ErrorHandler $errorHandler = null): ?array
        {
            ++$this->calls;
            simulateBacktrackLimit();

            throw $this->failure;
        }

        /** @return list<Token> */
        public function getTokens(): array
        {
            return [];
        }
    };

    $previous = ini_set('pcre.backtrack_limit', '0');
    try {
        $caught = null;
        try {
            ParserLiteralDecoder::parse($parser, '<?php');
        } catch (Throwable $error) {
            $caught = $error;
        }

        expect($caught)->toBe($failure)
            ->and($parser->calls)->toBe(1)
            ->and(ini_get('pcre.backtrack_limit'))->toBe('0');
    } finally {
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }
})->with([
    'same text but assertion failure' => [new AssertionError(
        'PhpParser\\Node\\Scalar\\String_::parseEscapeSequences(): Return value must be of type string, null returned',
    )],
    'similar but unrelated type error' => [new TypeError(
        'PhpParser\\Node\\Scalar\\String_::parseEscapeSequences(): Argument #1 must be of type string',
    )],
]);

it('propagates a parser warning with exact diagnostics and restores the surrounding handler', function (): void {
    // Pest replaces the file:// stream wrapper during mutation testing.
    // A native php:// warning is independent of that instrumentation and
    // originates at this call site in both ordinary and mutated processes.
    $parser = new class () implements Parser {
        public int $calls = 0;

        /** @return list<Stmt> */
        public function parse(string $code, ?ErrorHandler $errorHandler = null): array
        {
            ++$this->calls;
            simulateBacktrackLimit();
            file_get_contents('php://componenta-invalid-parser-stream');

            return [];
        }

        /** @return list<Token> */
        public function getTokens(): array
        {
            return [];
        }
    };

    $diagnostics = [];
    $previous = ini_set('pcre.backtrack_limit', '0');
    set_error_handler(static function (int $severity, string $message) use (&$diagnostics): true {
        $diagnostics[] = [$severity, $message];

        return true;
    });

    try {
        // The first native message for an invalid stream changed in PHP 8.6.
        file_get_contents('php://componenta-invalid-parser-stream');
        $native = $diagnostics[0] ?? throw new LogicException('Expected a native stream warning.');
        $diagnostics = [];

        $caught = null;
        try {
            ParserLiteralDecoder::parse($parser, '<?php');
        } catch (ErrorException $error) {
            $caught = $error;
        }

        if (!$caught instanceof ErrorException) {
            throw new LogicException('Expected a parser warning to be converted.');
        }

        expect($caught->getSeverity())->toBe(E_WARNING)
            ->and($caught->getCode())->toBe(0)
            ->and($caught->getFile())->toBe(__FILE__)
            ->and([$caught->getSeverity(), $caught->getMessage()])->toBe($native)
            ->and($parser->calls)->toBe(1)
            ->and($diagnostics)->toBe([])
            ->and(ini_get('pcre.backtrack_limit'))->toBe('0');

        trigger_error('after parser warning', E_USER_WARNING);
        expect($diagnostics)->toBe([[E_USER_WARNING, 'after parser warning']]);
    } finally {
        restore_error_handler();
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }
});

function simulateBacktrackLimit(): void
{
    if (preg_match('/(*NO_JIT)a+/', 'aaa') !== false || preg_last_error() !== PREG_BACKTRACK_LIMIT_ERROR) {
        throw new LogicException('Expected the parser attempt to exhaust the PCRE backtrack limit.');
    }
}
