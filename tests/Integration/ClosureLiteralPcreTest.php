<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Tests\Fixture\InterpolationOffsetProbe;
use Componenta\VarExport\VarExport;
use LogicException;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('preserves the types and bytes of closure literals under restrictive PCRE settings', function (
    int $limit,
    bool $warm,
): void {
    $path = createTemporaryPhpFile(
        'componenta-literal-pcre-',
        <<<'PHP'
<?php declare(strict_types=1);
return static fn () => [1.0, -0.0, 1.2345678901234567, 1e999, 'O\'Brien', 'ends\\'];
PHP,
    );

    try {
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        $baseline = VarExport::withDefaults()->export($original);
        if ($warm) {
            $exporter->export($original);
        }

        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        try {
            $expression = $exporter->export($original);
            $configuredLimit = ini_get('pcre.backtrack_limit');
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        $actual = evaluateClosureExpression($expression)();
        if (!is_array($actual) || !is_float($actual[1] ?? null)) {
            throw new LogicException('Expected a restored array containing a float.');
        }

        expect($expression)->toBe($baseline)
            ->and($configuredLimit)->toBe((string) $limit)
            ->and($actual)->toBe($original())
            ->and(pack('d', $actual[1]))->toBe(pack('d', -0.0));
    } finally {
        unlink($path);
    }
})->with([0, 1])->with([false, true]);

it('preserves reflected float defaults and interpolated string bytes with a cached source', function (int $limit): void {
    $path = createTemporaryPhpFile(
        'componenta-interpolation-pcre-',
        <<<'PHP'
<?php declare(strict_types=1);
return static function (string $name = 'O\'Brien', mixed $number = -0.0): array {
    return [
        $number,
        "prefix {$name}\r\n\"quoted\" \$ \\",
        <<<TEXT
        {$name}
            second line
        TEXT,
        <<<'TEXT'
        literal $name
            second line
        TEXT,
    ];
};
PHP,
    );

    try {
        $original = requireClosureFile($path);
        $exporter = VarExport::withDefaults();
        $baseline = $exporter->export($original);

        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        try {
            $expression = $exporter->export($original);
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        $restored = evaluateClosureExpression($expression);
        $parameter = new ReflectionFunction($restored)->getParameters()[1];
        $default = $parameter->getDefaultValue();
        if (!is_float($default)) {
            throw new LogicException('Expected a float default.');
        }

        expect($expression)->toBe($baseline)
            ->and($restored())->toBe($original())
            ->and($restored('another', 7))->toBe($original('another', 7))
            ->and($parameter->isDefaultValueConstant())->toBeFalse()
            ->and(pack('d', $default))->toBe(pack('d', -0.0));
    } finally {
        unlink($path);
    }
})->with([0, 1]);

it('exports escaped source and frozen binary captures even when parsing starts with a low PCRE limit', function (
    string $source,
    int $limit,
    bool $warm,
): void {
    $path = createTemporaryPhpFile('componenta-parser-pcre-', '<?php declare(strict_types=1); ' . $source);

    try {
        $original = requireClosureFile($path);
        $baseline = VarExport::withDefaults()->export($original);
        $exporter = VarExport::withDefaults();
        if ($warm) {
            $exporter->export($original);
        }

        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        $recursion = ini_get('pcre.recursion_limit');
        try {
            $expression = $exporter->export($original);
            $configuredLimit = ini_get('pcre.backtrack_limit');
            $configuredRecursion = ini_get('pcre.recursion_limit');
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        expect($expression)->toBe($baseline)
            ->and($configuredLimit)->toBe((string) $limit)
            ->and($configuredRecursion)->toBe($recursion)
            ->and(evaluateClosureExpression($expression)())->toBe($original());
    } finally {
        unlink($path);
    }
})->with([
    'escaped literal' => ['return static fn (): string => "\xFF\n\u{1F600}";'],
    'interpolated source' => ['$name = "name"; return static fn (): string => "\xFF{$name}\n\u{1F600}";'],
    'frozen binary capture' => ['$value = hex2bin("00ff5c22"); return static fn () => $value;'],
    'frozen nested array capture' => ['$value = ["key" => hex2bin("00ff5c22")]; return static fn (): array => $value;'],
])->with([0, 1])->with([false, true]);

it('restores the caller PCRE limit if the retried source is invalid', function (int $limit): void {
    $source = '<?php declare(strict_types=1); return static fn (): string => "\xFF";';
    $path = createTemporaryPhpFile('componenta-parser-pcre-error-', $source);

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, '<?php declare(strict_types=1); $unused = "\xFF"; return static fn (');
        $exporter = VarExport::withDefaults();

        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        try {
            expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'Cannot parse');
            expect(ini_get('pcre.backtrack_limit'))->toBe((string) $limit);

            overwriteFile($path, $source);
            $restored = evaluateClosureExpression($exporter->export($original));
            expect(ini_get('pcre.backtrack_limit'))->toBe((string) $limit);
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        expect($restored())->toBe($original());
    } finally {
        unlink($path);
    }
})->with([0, 1]);


it('preserves cold docstring parsing under restricted PCRE limits without leaking diagnostics', function (
    string $source,
    int $limit,
): void {
    $path = createTemporaryPhpFile('componenta-docstring-pcre-', '<?php declare(strict_types=1); ' . $source);
    $diagnostics = [];

    try {
        $original = requireClosureFile($path);
        $baseline = VarExport::withDefaults()->export($original);
        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        set_error_handler(static function (int $severity, string $message) use (&$diagnostics): true {
            $diagnostics[] = [$severity, $message];

            return true;
        });

        try {
            $expression = VarExport::withDefaults()->export($original);
            $configuredLimit = ini_get('pcre.backtrack_limit');

            // The caller's handler must still be installed after recovery.
            trigger_error('caller handler after docstring parsing', E_USER_NOTICE);
        } finally {
            restore_error_handler();
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        expect($diagnostics)->toBe([[E_USER_NOTICE, 'caller handler after docstring parsing']])
            ->and($configuredLimit)->toBe((string) $limit)
            ->and($expression)->toBe($baseline)
            ->and(evaluateClosureExpression($expression)())->toBe($original());
    } finally {
        unlink($path);
    }
})->with([
    'indented nowdoc' => [<<<'SOURCE'
return static function (): string {
    return <<<'TEXT'
        literal $name
            second line
        TEXT;
};
SOURCE],
    'indented heredoc' => [<<<'SOURCE'
return static function (): string {
    return <<<TEXT
        first \xFF
            second line
        TEXT;
};
SOURCE],
    'interpolated heredoc' => [<<<'SOURCE'
$name = 'value';
return static function () use ($name): string {
    return <<<TEXT
        {$name}
            second line
        TEXT;
};
SOURCE],
])->with([0, 1]);

it('does not leak docstring decoder diagnostics or leave a changed PCRE limit after a subsequent syntax error', function (): void {
    $source = <<<'SOURCE'
<?php declare(strict_types=1);
$unused = <<<'TEXT'
    first
    TEXT;
return static fn (): int => 42;
SOURCE;
    $path = createTemporaryPhpFile('componenta-docstring-pcre-failure-', $source);
    $diagnostics = [];

    try {
        $original = requireClosureFile($path);
        overwriteFile($path, $source . "\nfunction (");
        $previous = ini_set('pcre.backtrack_limit', '0');
        set_error_handler(static function (int $severity, string $message) use (&$diagnostics): true {
            $diagnostics[] = [$severity, $message];

            return true;
        });

        try {
            $exporter = VarExport::withDefaults();
            expect(fn (): string => $exporter->export($original))->toThrow(ExportException::class, 'Cannot parse');
            expect(ini_get('pcre.backtrack_limit'))->toBe('0');
            overwriteFile($path, $source);
            $restored = evaluateClosureExpression($exporter->export($original));
            expect(ini_get('pcre.backtrack_limit'))->toBe('0');
            trigger_error('caller handler after failed parse', E_USER_NOTICE);
        } finally {
            restore_error_handler();
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        expect($diagnostics)->toBe([[E_USER_NOTICE, 'caller handler after failed parse']])
            ->and($restored())->toBe(42);
    } finally {
        unlink($path);
    }
});


it('preserves native simple interpolation offset types for ArrayAccess regardless of PCRE settings', function (
    int $limit,
    bool $warm,
): void {
    $max = (string) PHP_INT_MAX;
    $min = (string) PHP_INT_MIN;
    $overflow = substr($min, 1);
    $source = '<?php declare(strict_types=1); return static fn (\ArrayAccess $value): string => '
        . '"$value[1]|$value[0]|$value[-1]|$value[-0]|$value[01]|$value[-01]'
        . '|$value[0x10]|$value[0b11]|$value[1_000]|$value[' . $max . ']|$value[' . $min
        . ']|$value[' . $overflow . ']";';
    $path = createTemporaryPhpFile('componenta-interpolation-offset-types-', $source);

    try {
        $original = requireClosureFile($path);
        $nativeProbe = new InterpolationOffsetProbe();
        $nativeResult = $original($nativeProbe);
        $expected = [1, 0, -1, '-0', '01', '-01', '0x10', '0b11', '1_000', PHP_INT_MAX, $min, $overflow];
        expect($nativeProbe->offsets)->toBe($expected);

        $exporter = VarExport::withDefaults();
        if ($warm) {
            $exporter->export($original);
        }

        $previous = ini_set('pcre.backtrack_limit', (string) $limit);
        try {
            $expression = $exporter->export($original);
            $configuredLimit = ini_get('pcre.backtrack_limit');
        } finally {
            if ($previous !== false) {
                ini_set('pcre.backtrack_limit', $previous);
            }
        }

        $probe = new InterpolationOffsetProbe();
        $restored = evaluateClosureExpression($expression);

        expect($restored($probe))->toBe($nativeResult)
            ->and($probe->offsets)->toBe($expected)
            ->and($configuredLimit)->toBe((string) $limit);
    } finally {
        unlink($path);
    }
})->with([0, 1, 1000000])->with([false, true]);

it('does not reinterpret explicit quoted or arithmetic indexes inside braced interpolation', function (): void {
    $min = (string) PHP_INT_MIN;
    $source = '<?php declare(strict_types=1); return static fn (\ArrayAccess $value): string => '
        . '"{$value["1"]}|{$value[1]}|{$value[' . (PHP_INT_MIN + 1) . ' - 1]}|{$value["' . $min . '"]}";';
    $path = createTemporaryPhpFile('componenta-braced-offset-types-', $source);

    try {
        $original = requireClosureFile($path);
        $nativeProbe = new InterpolationOffsetProbe();
        $nativeResult = $original($nativeProbe);

        $probe = new InterpolationOffsetProbe();
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($nativeProbe->offsets)->toBe(['1', 1, PHP_INT_MIN, $min])
            ->and($restored($probe))->toBe($nativeResult)
            ->and($probe->offsets)->toBe($nativeProbe->offsets);
    } finally {
        unlink($path);
    }
});
