<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\ScalarExporter;
use stdClass;

use function Componenta\VarExport\Tests\Support\evaluateExpression;
use function Componenta\VarExport\Tests\Support\evaluateFloatExpression;
use function Componenta\VarExport\Tests\Support\requireExpression;

it('exports canonical scalar literals', function (mixed $value, string $expected): void {
    expect((new ScalarExporter())->export($value))->toBe($expected);
})->with([
    'null' => [null, 'null'],
    'true' => [true, 'true'],
    'false' => [false, 'false'],
    'zero' => [0, '0'],
    'negative integer' => [-42, '-42'],
    'minimum integer' => [PHP_INT_MIN, '(' . (PHP_INT_MIN + 1) . ' - 1)'],
    'maximum integer' => [PHP_INT_MAX, '9223372036854775807'],
    'integer-valued float' => [1.0, '1.0'],
    'positive signed zero' => [0.0, '0.0'],
    'negative signed zero' => [-0.0, '-0.0'],
    'positive infinity' => [INF, '\\INF'],
    'negative infinity' => [-INF, '-\\INF'],
    'not a number' => [NAN, '\\NAN'],
    'plain string' => ['value', '"value"'],
    'empty string' => ['', '""'],
    'control and binary bytes' => ["a\n\0\xFF", '"a\\n\\x00\\xFF"'],
    'remaining control escapes' => ["\t\v\f\r\e", '"\\t\\v\\f\\r\\e"'],
]);

it('round-trips integer boundaries without changing their type', function (int $value): void {
    $expression = requireExpression(new ScalarExporter()->export($value));

    expect(evaluateExpression($expression))->toBe($value);
})->with([
    'minimum integer' => [PHP_INT_MIN],
    'maximum integer' => [PHP_INT_MAX],
]);

it('preserves the minimum integer when composed with higher precedence operators', function (): void {
    $expression = requireExpression(new ScalarExporter()->export(PHP_INT_MIN));

    expect(evaluateExpression($expression . ' * 0'))->toBe(0)
        ->and(evaluateExpression('~' . $expression))->toBe(~PHP_INT_MIN);
});

it('round-trips finite floats without losing their bit representation', function (float $value): void {
    $expression = requireExpression(new ScalarExporter()->export($value));
    $restored = evaluateFloatExpression($expression);

    expect(pack('d', $restored))->toBe(pack('d', $value));
})->with([
    0.1,
    1.2345678901234567,
    PHP_FLOAT_MIN,
    PHP_FLOAT_MAX,
    5.0E-324,
    -5.0E-324,
]);

it('round-trips quotes, slashes, dollar signs and valid unicode', function (): void {
    $value = "Componenta: \\ \" \\$ Привет";
    $expression = requireExpression(new ScalarExporter()->export($value));

    expect(evaluateExpression($expression))->toBe($value);
});

it('round-trips every possible byte in a binary string', function (): void {
    $value = implode('', array_map(chr(...), range(0, 255)));
    $expression = requireExpression(new ScalarExporter()->export($value));

    expect(evaluateExpression($expression))->toBe($value);
});

it('exports floats independently of serialize_precision', function (): void {
    $value = 1.0000000000000002;
    $previous = ini_get('serialize_precision');
    $expressions = [];

    try {
        foreach ([3, 6, 14, 17, -1] as $precision) {
            ini_set('serialize_precision', (string) $precision);
            $expression = requireExpression(new ScalarExporter()->export($value));
            $expressions[] = $expression;

            expect(pack('d', evaluateFloatExpression($expression)))->toBe(pack('d', $value));
        }
    } finally {
        if ($previous !== false) {
            ini_set('serialize_precision', $previous);
        }
    }

    expect(array_values(array_unique($expressions)))->toHaveCount(1);
});

it('returns null for non-scalar values', function (mixed $value): void {
    expect((new ScalarExporter())->export($value))->toBeNull();
})->with([
    'array' => [[]],
    'object' => [new stdClass()],
]);

it('round-trips deterministic binary payloads of different lengths', function (): void {
    $exporter = new ScalarExporter();
    for ($index = 0; $index < 256; ++$index) {
        $value = substr(hash('sha256', pack('N', $index), true), 0, $index % 33);
        $expression = requireExpression($exporter->export($value));

        expect(evaluateExpression($expression))->toBe($value);
    }
});

it('preserves the bit representation of deterministic finite floating point values', function (): void {
    $exporter = new ScalarExporter();
    for ($index = 0; $index < 256; ++$index) {
        $bits = substr(hash('sha256', pack('N', $index), true), 0, 8);
        $unpacked = unpack('dvalue', $bits);
        $value = $unpacked === false ? null : $unpacked['value'];
        if (!is_float($value) || !is_finite($value)) {
            continue;
        }

        $expression = requireExpression($exporter->export($value));

        expect(pack('d', evaluateFloatExpression($expression)))->toBe($bits);
    }
});

it('emits canonical escapes for every control character in valid UTF-8 strings', function (): void {
    $exporter = new ScalarExporter();
    $shortEscapes = [
        9 => '\t',
        10 => '\n',
        11 => '\v',
        12 => '\f',
        13 => '\r',
        27 => '\e',
    ];

    foreach ([...range(0, 31), 127] as $byte) {
        $value = 'å' . chr($byte) . '漢';
        $expected = '"å' . ($shortEscapes[$byte] ?? sprintf('\x%02X', $byte)) . '漢"';
        $expression = requireExpression($exporter->export($value));

        expect($expression)->toBe($expected)
            ->and(evaluateExpression($expression))->toBe($value);
    }

    expect($exporter->export(chr(34)))->toBe('"' . chr(92) . '"' . '"')
        ->and($exporter->export(chr(36)))->toBe('"' . chr(92) . '$' . '"')
        ->and($exporter->export(chr(92)))->toBe('"' . str_repeat(chr(92), 2) . '"')
        ->and($exporter->export('å漢🙂'))->toBe('"å漢🙂"');
});

it('emits a printable escaped expression for each invalid UTF-8 byte', function (): void {
    $exporter = new ScalarExporter();

    // Ascending and descending iteration exercise both initialization and
    // reuse of the byte escape table without relying on test execution order.
    foreach ([range(128, 255), range(255, 128)] as $bytes) {
        foreach ($bytes as $byte) {
            $value = chr($byte);
            $expression = requireExpression($exporter->export($value));

            expect($expression)->toBe('"' . sprintf('\x%02X', $byte) . '"')
                ->and(evaluateExpression($expression))->toBe($value);
        }
    }

    // A prior invalid UTF-8 input must not change the text encoding path.
    expect($exporter->export('å漢🙂'))->toBe('"å漢🙂"');
});

it('preserves floating point special values when executing their exported expressions', function (): void {
    $exporter = new ScalarExporter();

    foreach ([INF, -INF, 0.0, -0.0] as $value) {
        $expression = requireExpression($exporter->export($value));
        expect(pack('d', evaluateFloatExpression($expression)))->toBe(pack('d', $value));
    }

    expect(is_nan(evaluateFloatExpression(requireExpression($exporter->export(NAN)))))->toBeTrue();
});

it('preserves float types and signed zero under restricted PCRE backtracking', function (int $limit): void {
    $exporter = new ScalarExporter();
    $previous = ini_set('pcre.backtrack_limit', (string) $limit);

    try {
        foreach ([[1.0, '1.0'], [0.0, '0.0'], [-0.0, '-0.0'], [1.25, '1.25']] as [$value, $expected]) {
            $expression = requireExpression($exporter->export($value));

            expect($expression)->toBe($expected)
                ->and(pack('d', evaluateFloatExpression($expression)))->toBe(pack('d', $value));
        }
    } finally {
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }
})->with([0, 1]);

it('keeps canonical text and binary escaping under restricted PCRE backtracking', function (int $limit): void {
    $exporter = new ScalarExporter();
    $previous = ini_set('pcre.backtrack_limit', (string) $limit);

    try {
        foreach ([
            ['å漢🙂', '"å漢🙂"'],
            ["å\0漢", '"å\x00漢"'],
            ["\xFF\x80", '"\xFF\x80"'],
            ['', '""'],
        ] as [$value, $expected]) {
            $expression = requireExpression($exporter->export($value));

            expect($expression)->toBe($expected)
                ->and(evaluateExpression($expression))->toBe($value);
        }
    } finally {
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }
})->with([0, 1]);

it('applies canonical ASCII escapes also to strings containing malformed UTF-8', function (): void {
    $exporter = new ScalarExporter();
    $shortEscapes = [
        9 => '\t',
        10 => '\n',
        11 => '\v',
        12 => '\f',
        13 => '\r',
        27 => '\e',
        34 => '\"',
        36 => '\$',
        92 => '\\\\',
    ];

    // A malformed byte forces the binary path. The following hexadecimal
    // digits must not extend any preceding two-digit PHP byte escape.
    foreach ([...range(0, 31), 34, 36, 92, 127] as $byte) {
        $value = "\xFF" . chr($byte) . 'A0';
        $expected = '"\xFF' . ($shortEscapes[$byte] ?? sprintf('\x%02X', $byte)) . 'A0"';
        $expression = requireExpression($exporter->export($value));

        expect($expression)->toBe($expected)
            ->and(evaluateExpression($expression))->toBe($value);
    }
});

it('preserves malformed UTF-8 sequences without emitting raw invalid bytes', function (string $value, string $expected): void {
    $expression = requireExpression(new ScalarExporter()->export($value));

    expect($expression)->toBe($expected)
        ->and(evaluateExpression($expression))->toBe($value);
})->with([
    'overlong encoding' => ["\xC0\xAF", '"\xC0\xAF"'],
    'truncated sequence' => ["\xE2\x82", '"\xE2\x82"'],
    'surrogate encoding' => ["\xED\xA0\x80", '"\xED\xA0\x80"'],
    'outside Unicode range' => ["\xF4\x90\x80\x80", '"\xF4\x90\x80\x80"'],
    'valid prefix followed by invalid byte' => ["å\xFF", '"\xC3\xA5\xFF"'],
    'valid sequence after invalid byte' => ["\xFFå", '"\xFF\xC3\xA5"'],
]);

it('uses the shorter round-tripping float representation without rounding the value', function (
    float $value,
    string $expected,
): void {
    $expression = requireExpression(new ScalarExporter()->export($value));

    expect($expression)->toBe($expected)
        ->and(pack('d', evaluateFloatExpression($expression)))->toBe(pack('d', $value));
})->with([
    'short positive fraction' => [0.1, '0.1'],
    'short negative fraction' => [-0.1, '-0.1'],
    'short fraction with binary rounding' => [0.3, '0.3'],
    'seventeen digits needed near one' => [1.0000000000000002, '1.0000000000000002'],
    'seventeen digits needed for a fraction' => [1.2345678901234567, '1.2345678901234567'],
]);

it('keeps ordinary printable spaces and punctuation in canonical string expressions', function (string $value, string $expected): void {
    $expression = requireExpression(new ScalarExporter()->export($value));

    expect($expression)->toBe($expected)
        ->and(evaluateExpression($expression))->toBe($value);
})->with([
    'spaces at both ends' => [' hello world ', '" hello world "'],
    'spaces beside control bytes' => [" \n \t ", '" \n \t "'],
    'spaces beside invalid UTF-8 bytes' => [" \xFF ", '" \xFF "'],
    'printable Unicode' => [' hello å 漢 ', '" hello å 漢 "'],
]);
