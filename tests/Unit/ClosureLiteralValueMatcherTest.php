<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Internal\ClosureLiteralValueMatcher;
use LogicException;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Return_;
use PhpParser\ParserFactory;

function parseMetadataExpression(string $expression): Expr
{
    $statements = (new ParserFactory())->createForHostVersion()->parse('<?php return ' . $expression . ';');
    $statement = $statements[0] ?? null;
    if (!$statement instanceof Return_ || !$statement->expr instanceof Expr) {
        throw new LogicException('Expected a PHP expression.');
    }

    return $statement->expr;
}

it('classifies literal metadata and returns its exact typed value', function (string $expression, mixed $expected): void {
    $result = ClosureLiteralValueMatcher::evaluate(parseMetadataExpression($expression));

    expect($result)->toBe(['verifiable' => true, 'value' => $expected]);
    if (is_float($expected) && is_float($result['value'])) {
        expect(pack('d', $result['value']))->toBe(pack('d', $expected));
    }
})->with([
    'case-insensitive true' => ['TrUe', true],
    'case-insensitive false' => ['FaLsE', false],
    'case-insensitive null' => ['NuLl', null],
    'integer' => ['42', 42],
    'unary plus integer' => ['+42', 42],
    'unary minus integer' => ['-42', -42],
    'unary plus negative' => ['+(-42)', -42],
    'unary plus float' => ['+1.25', 1.25],
    'unary minus float' => ['-1.25', -1.25],
    'signed zero' => ['-0.0', -0.0],
    'overflowing float literal' => ['1e999', INF],
    'negative overflowing float literal' => ['-1e999', -INF],
    'empty string' => ['""', ''],
    'empty array' => ['[]', []],
    'normalized keys and nested values' => [
        '[TRUE => +4, FALSE => -2, NULL => ["nested" => +1.25], "01" => 7]',
        [1 => 4, 0 => -2, '' => ['nested' => 1.25], '01' => 7],
    ],
    'integral float keys' => [
        '[-0.0 => "zero", -2.0 => "negative", 2.0 => "positive"]',
        [0 => 'zero', -2 => 'negative', 2 => 'positive'],
    ],
    'minimum integral float key' => [
        '[' . sprintf('%.0F', (float) PHP_INT_MIN) . '.0 => "minimum"]',
        [PHP_INT_MIN => 'minimum'],
    ],
    'integer limits' => [
        '[' . PHP_INT_MAX . ' => "max", ' . PHP_INT_MIN . ' => "min"]',
        [PHP_INT_MAX => 'max', PHP_INT_MIN => 'min'],
    ],
]);

it('does not pretend that nonliteral or unsafe metadata is a verified value', function (string $expression): void {
    expect(ClosureLiteralValueMatcher::evaluate(parseMetadataExpression($expression)))
        ->toBe(['verifiable' => false, 'value' => null]);
})->with([
    'unresolved constant' => ['COMPONENTA_UNDEFINED_TEST_CONSTANT'],
    'class constant' => ['\stdClass::class'],
    'object construction' => ['new \stdClass()'],
    'arithmetic' => ['1 + 1'],
    'nonliteral unary operand' => ['+COMPONENTA_UNDEFINED_TEST_CONSTANT'],
    'nonnumeric unary operand' => ['+"42"'],
    'nested unsupported value' => ['[1, ["key" => new \stdClass()]]'],
    'unresolved key' => ['[COMPONENTA_UNDEFINED_TEST_CONSTANT => 1]'],
    'reference item' => ['[&$value]'],
    'unpacked item' => ['[...[1, 2]]'],
    'occupied maximum index followed by append' => ['[' . PHP_INT_MAX . ' => 1, 2]'],
    'fractional positive key' => ['[1.5 => 1]'],
    'fractional negative key' => ['[-1.5 => 1]'],
    'infinite key' => ['[1e999 => 1]'],
    'negative infinite key' => ['[-1e999 => 1]'],
    'positive overflow key' => ['[1e30 => 1]'],
    'first integral float beyond the maximum integer' => [
        '[' . sprintf('%.0F', -(float) PHP_INT_MIN) . '.0 => 1]',
    ],
    'negative overflow key' => ['[-1e30 => 1]'],
    'array key' => ['[[] => 1]'],
]);

it('compares metadata by type order and floating point representation', function (mixed $left, mixed $right, bool $expected): void {
    expect(ClosureLiteralValueMatcher::sameValue($left, $right))->toBe($expected);
    expect(ClosureLiteralValueMatcher::sameValue($right, $left))->toBe($expected);
})->with([
    'equal scalars' => [42, 42, true],
    'different integer and float' => [42, 42.0, false],
    'different integer and string' => [42, '42', false],
    'different signed zero' => [0.0, -0.0, false],
    'same signed zero' => [-0.0, -0.0, true],
    'nan values' => [NAN, NAN, true],
    'nan and finite' => [NAN, 42.0, false],
    'nan and infinity' => [NAN, INF, false],
    'opposite infinities' => [INF, -INF, false],
    'array and scalar' => [[1], 1, false],
    'array and null' => [[], null, false],
    'different keys' => [[1 => 'x'], [2 => 'x'], false],
    'different key order' => [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1], false],
    'different lengths' => [[1], [1, 2], false],
    'different nested values' => [[['value' => 1]], [['value' => 2]], false],
    'nested signed zero' => [[[-0.0]], [[0.0]], false],
    'equal nested values' => [[['value' => NAN]], [['value' => NAN]], true],
    'empty arrays' => [[], [], true],
]);

it('treats distinct NaN payloads as the same literal metadata value', function (): void {
    // Network-order binary64 quiet NaNs, with two different payloads.
    $firstBits = "\x7f\xf8\x00\x00\x00\x00\x00\x01";
    $secondBits = "\x7f\xf8\x00\x00\x00\x00\x00\x02";
    $first = unpack('Evalue', $firstBits);
    $second = unpack('Evalue', $secondBits);
    $a = $first === false ? null : $first['value'];
    $b = $second === false ? null : $second['value'];
    if (!is_float($a) || !is_float($b)) {
        throw new LogicException('Expected binary64 NaN values.');
    }

    expect(is_nan($a))->toBeTrue()
        ->and(is_nan($b))->toBeTrue()
        ->and(pack('E', $a))->toBe($firstBits)
        ->and(pack('E', $b))->toBe($secondBits)
        ->and(ClosureLiteralValueMatcher::sameValue($a, $b))->toBeTrue()
        ->and(ClosureLiteralValueMatcher::sameValue([$b], [$a]))->toBeTrue();
});
