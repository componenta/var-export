<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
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
