<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('rejects direct access to the compiler halt offset tied to the provider file', function (
    string $prefix,
    string $expression,
): void {
    $header = '<?php declare(strict_types=1); ' . $prefix
        . 'return static fn (): int => ' . $expression . '; __halt_compiler();';
    $path = createTemporaryPhpFile('componenta-halt-offset-', $header . 'payload');
    $exporter = VarExport::withDefaults();

    try {
        $original = requireClosureFile($path);
        expect($original())->toBe(strlen($header));
        expect(fn (): string => $exporter->export($original))
            ->toThrow(ExportException::class, '__COMPILER_HALT_OFFSET__');
    } finally {
        unlink($path);
    }
})->with([
    'global constant' => ['', '__COMPILER_HALT_OFFSET__'],
    'fully qualified constant' => ['', '\__COMPILER_HALT_OFFSET__'],
    'namespaced fallback' => ['namespace ComponentaHaltOffset; ', '__COMPILER_HALT_OFFSET__'],
    'constant function' => ['', 'constant("__COMPILER_HALT_OFFSET__")'],
    'mixed-case constant function' => ['', 'CoNsTaNt("__COMPILER_HALT_OFFSET__")'],
    'qualified constant function' => ['namespace ComponentaHaltOffset; ', '\constant("__COMPILER_HALT_OFFSET__")'],
    'aliased constant function' => ['namespace ComponentaHaltOffset; use function constant as readConstant; ', 'readConstant("__COMPILER_HALT_OFFSET__")'],
    'named argument' => ['', 'constant(name: "__COMPILER_HALT_OFFSET__")'],
    'concatenated literal' => ['', 'constant("__COMPILER" . "_HALT_OFFSET__")'],
    'nested concatenation' => ['', 'constant("__" . ("COMPILER_" . "HALT_OFFSET") . "__")'],
    'concatenated alias' => ['namespace ComponentaHaltConcat; use function constant as readConstant; ', 'readConstant("__COMPILER_HALT_" . "OFFSET__")'],
    'concatenated named argument' => ['', 'constant(name: "__COMPILER" . "_HALT_OFFSET__")'],
    'true conditional' => ['', 'constant(true ? "__COMPILER_HALT_OFFSET__" : "PHP_VERSION_ID")'],
    'false conditional' => ['', 'constant(false ? "PHP_VERSION_ID" : "__COMPILER_HALT_OFFSET__")'],
    'shorthand conditional' => ['', 'constant("__COMPILER_HALT_OFFSET__" ?: "PHP_VERSION_ID")'],
    'null coalescing' => ['', 'constant(null ?? "__COMPILER_HALT_OFFSET__")'],
    'boolean array index' => ['', 'constant([true => "__COMPILER_HALT_OFFSET__"][true])'],
    'integral float array index' => ['', 'constant([1 => "__COMPILER_HALT_OFFSET__"][1.0])'],
]);

it('does not reject a portable closure merely because its provider contains a compiler halt directive', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-halt-portable-',
        '<?php declare(strict_types=1); return static fn (): int => 42; __halt_compiler();payload',
    );

    try {
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export(requireClosureFile($path)));
        expect($restored())->toBe(42);
    } finally {
        unlink($path);
    }
});

it('rejects literal defined lookups of the compiler halt offset in the source file', function (string $prefix, string $expression): void {
    $path = createTemporaryPhpFile(
        'componenta-halt-defined-',
        '<?php declare(strict_types=1); ' . $prefix . 'return static fn (): bool => '
        . $expression . '; __halt_compiler();payload',
    );

    try {
        $original = requireClosureFile($path);
        // The leading backslash makes defined() recognize the special
        // constant in the provider's file on PHP 8.4.
        expect($original())->toBeTrue()
            ->and(fn (): string => VarExport::withDefaults()->export($original))
            ->toThrow(ExportException::class, '__COMPILER_HALT_OFFSET__');
    } finally {
        unlink($path);
    }
})->with([
    'global' => ['', 'defined("\\\\__COMPILER_HALT_OFFSET__")'],
    'mixed-case defined function' => ['', 'DeFiNeD("\\\\__COMPILER_HALT_OFFSET__")'],
    'alias' => ['namespace ComponentaHaltDefined; use function defined as hasConstant; ', 'hasConstant("\\\\__COMPILER_HALT_OFFSET__")'],
    'named argument' => ['', 'defined(constant_name: "\\\\__COMPILER_HALT_OFFSET__")'],
    'concatenated literal' => ['', 'defined("\\\\" . "__COMPILER" . "_HALT_OFFSET__")'],
    'concatenated alias' => ['namespace ComponentaHaltDefinedConcat; use function defined as hasConstant; ', 'hasConstant("\\\\__COMPILER_" . "HALT_OFFSET__")'],
    'concatenated named argument' => ['', 'defined(constant_name: "\\\\__COMPILER_HALT_" . "OFFSET__")'],
    'conditional defined name' => ['', 'defined(true ? "\\\\__COMPILER_HALT_OFFSET__" : "PHP_VERSION_ID")'],
    'boolean index defined name' => ['', 'defined([1 => "\\\\__COMPILER_HALT_OFFSET__"][true])'],
]);

it('rejects file-dependent names selected through nested offsets', function (string $argument, string $function): void {
    $header = '<?php declare(strict_types=1); $name = "__COMPILER_HALT_OFFSET__"; return static fn () => '
        . $function . '(' . $argument . '); __halt_compiler();';
    $path = createTemporaryPhpFile('componenta-halt-offset-selection-', $header . 'payload');

    try {
        $original = requireClosureFile($path);
        expect($original())->toBe($function === 'defined' ? true : strlen($header))
            ->and(fn (): string => VarExport::withDefaults()->export($original))
            ->toThrow(ExportException::class, '__COMPILER_HALT_OFFSET__');
    } finally {
        unlink($path);
    }
})->with([
    'integer offset base' => '["k" => 1]["k"]["absent"] ?? $name',
    'boolean offset base' => '["k" => false]["k"]["absent"] ?? $name',
    'float offset base' => '["k" => 1.5]["k"]["absent"] ?? $name',
    'empty string' => '["k" => ""]["k"][0] ?? $name',
    'offset past the last byte' => '["k" => "x"]["k"][7] ?? $name',
    'unrelated nonliteral value' => '["k" => $name, "other" => PHP_INT_MAX]["k"]',
])->with(['constant', 'defined']);

it('rejects a computed file-dependent name but preserves the same expression for a portable name', function (
    string $argument,
    string $function,
): void {
    $exporter = VarExport::withDefaults();
    foreach (['PHP_VERSION_ID', '__COMPILER_HALT_OFFSET__'] as $name) {
        $header = '<?php declare(strict_types=1); $name = ' . var_export($name, true) . '; '
            . '$first = $name[0]; $tail = substr($name, 1); '
            . '$i = 1; $zero = 0; $indices = ["one" => 1]; '
            . '$empty = []; $map = ["present" => $name, "nil" => null]; '
            . 'return static fn ($x = 0) => ' . $function . '(' . $argument . '); __halt_compiler();';
        $path = createTemporaryPhpFile('componenta-computed-name-', $header . 'payload');

        try {
            $original = requireClosureFile($path);
            if ($name === 'PHP_VERSION_ID') {
                $restored = evaluateClosureExpression($exporter->export($original));
                expect($restored())->toBe($function === 'defined' ? true : PHP_VERSION_ID);
            } else {
                expect($original())->toBe($function === 'defined' ? true : strlen($header))
                    ->and(fn (): string => $exporter->export($original))
                    ->toThrow(ExportException::class, '__COMPILER_HALT_OFFSET__');
            }
        } finally {
            unlink($path);
        }
    }
})->with([
    'string byte' => '$first[0] . $tail',
    'interpolated byte' => '"{$first[0]}{$tail}"',
    'negative byte index' => '$first[-1] . $tail',
    'negative capture' => '$first[-$i] . $tail',
    'negative numeric string' => '$first[-"1"] . $tail',
    'positive boolean' => '[1 => $name][+true]',
    'positive null' => '[$name][+null]',
    'negative conditional' => '$first[-(true ? 1 : 2)] . $tail',
    'positive capture' => '[$name][+$zero]',
    'positive conditional' => '[$name][+(false ? 1 : 0)]',
    'negative array key' => '[-$i => $name][-1]',
    'negative array element' => '$first[-$indices["one"]] . $tail',
    'signed comparison' => '-$i === -1 ? $name : "PHP_INT_MAX"',
    'byte as condition' => '$first[0] ? $name : "PHP_INT_MAX"',
    'byte as key' => '[$first => $name][$first[0]]',
    'unrelated reference' => '["key" => $name, "other" => &$x]["key"]',
    'local reference' => '[&$name][0]',
    'reference to an existing element' => '[&$map["present"]][0] ?? "PHP_INT_MAX"',
    'reference to a null element' => '[&$map["nil"]][0] ?? $name',
    'reference to a new element' => '[&$empty["k"]][0] ?? $name',
    'reference to a new nested element' => '[&$empty["a"]["b"]][0] ?? $name',
    'absent arrow capture' => '$missing ?? $name',
    'absent arrow capture offset' => '$missing["k"] ?? $name',
    'absent nested arrow capture offset' => '$missing["k"]["inner"] ?? $name',
    'unpacked local reference' => '...[&$name]',
    'overwritten reference' => '[0 => &$x, 0 => $name][0]',
    'false prefix' => 'false . $name',
    'null suffix' => '$name . null',
    'negation' => '!false ? $name : "PHP_INT_MAX"',
    'strict comparison' => '1 === 1 ? $name : "PHP_INT_MAX"',
    'strict comparison preserves types' => '1 !== "1" ? $name : "PHP_INT_MAX"',
    'boolean conjunction' => '(true && true) ? $name : "PHP_INT_MAX"',
    'boolean disjunction' => '(false || true) ? $name : "PHP_INT_MAX"',
    'short circuit or' => '(true or $x) ? $name : "PHP_INT_MAX"',
    'short circuit and' => '(false and $x) ? "PHP_INT_MAX" : $name',
])->with(['constant', 'defined']);

it('preserves ordinary literal constant existence checks', function (): void {
    $path = createTemporaryPhpFile(
        'componenta-defined-portable-',
        '<?php declare(strict_types=1); return static fn (): bool => defined("PHP_VERSION_ID");',
    );

    try {
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export(requireClosureFile($path)));
        expect($restored())->toBeTrue();
    } finally {
        unlink($path);
    }
});


it('preserves ordinary constant lookups with literal concatenation and runtime-supplied names', function (
    string $body,
    array $arguments,
): void {
    $path = createTemporaryPhpFile(
        'componenta-portable-constant-name-',
        '<?php declare(strict_types=1); return static fn (string $name): int => ' . $body . ';',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($restored(...$arguments))->toBe(PHP_VERSION_ID)
            ->and($restored(...$arguments))->toBe($original(...$arguments));
    } finally {
        unlink($path);
    }
})->with([
    'literal concatenation' => ['constant("PHP_" . "VERSION_ID")', ['unused']],
    'runtime name' => ['constant($name)', ['PHP_VERSION_ID']],
    'runtime suffix' => ['constant("PHP_" . $name)', ['VERSION_ID']],
    'runtime prefix' => ['constant($name . "_VERSION_ID")', ['PHP']],
    'unknown prefix is not an empty string' => ['constant(($name . "") ?: "__COMPILER_HALT_OFFSET__")', ['PHP_VERSION_ID']],
    'unknown negation' => ['constant(!$name ? "__COMPILER_HALT_OFFSET__" : "PHP_VERSION_ID")', ['yes']],
    'unknown comparison' => ['constant($name === null ? "__COMPILER_HALT_OFFSET__" : "PHP_VERSION_ID")', ['yes']],
    'unknown right operand' => ['constant((true && $name) ? "PHP_VERSION_ID" : "__COMPILER_HALT_OFFSET__")', ['yes']],
    'unknown left operand' => ['constant(($name || false) ? "PHP_VERSION_ID" : "__COMPILER_HALT_OFFSET__")', ['yes']],
    'runtime reference' => ['constant([&$name][0] ?? "__COMPILER_HALT_OFFSET__")', ['PHP_VERSION_ID']],
    'runtime conditional' => ['constant($name ? "PHP_VERSION_ID" : "__COMPILER_HALT_OFFSET__")', ['yes']],
    'runtime coalescing' => ['constant($name ?? "__COMPILER_HALT_OFFSET__")', ['PHP_VERSION_ID']],
    'runtime element' => ['constant(["k" => $name]["k"] ?? "__COMPILER_HALT_OFFSET__")', ['PHP_VERSION_ID']],
    'runtime key overwrites name' => ['constant(["k" => "__COMPILER_HALT_OFFSET__", $name => "PHP_VERSION_ID"]["k"])', ['k']],
    'runtime spread overwrites name' => ['constant(["k" => "__COMPILER_HALT_OFFSET__", ...[$name => "PHP_VERSION_ID"]]["k"])', ['k']],
]);

it('rejects halt-offset lookups hidden in a capture or unpacked argument', function (
    string $setup,
    string $body,
    bool $defined,
): void {
    $header = '<?php declare(strict_types=1); ' . $setup . 'return ' . $body . '; __halt_compiler();';
    $path = createTemporaryPhpFile('componenta-halt-capture-', $header . 'payload');

    try {
        $original = requireClosureFile($path);
        expect($original())->toBe($defined ? true : strlen($header))
            ->and(fn (): string => VarExport::withDefaults()->export($original))
            ->toThrow(ExportException::class, '__COMPILER_HALT_OFFSET__');
    } finally {
        unlink($path);
    }
})->with([
    'unpacked literal' => ['', 'static fn () => constant(...["__COMPILER_HALT_OFFSET__"])', false],
    'unpacked named literal' => ['', 'static fn () => constant(...["name" => "__COMPILER_HALT_OFFSET__"])', false],
    'unpacked concat' => ['', 'static fn () => constant(...["__COMPILER_" . "HALT_OFFSET__"])', false],
    'numeric string unpack key' => ['', 'static fn () => constant(...["0" => "__COMPILER_HALT_OFFSET__"])', false],
    'normalized literal unpack key' => ['', 'static fn () => constant(...[true => "__COMPILER_HALT_OFFSET__"])', false],
    'duplicate literal unpack key' => ['', 'static fn () => constant(...[0 => "PHP_VERSION_ID", 0 => "__COMPILER_HALT_OFFSET__"])', false],
    'numeric string key with capture' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(...["0" => $name])', false],
    'nested unpack with capture' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(...[...[$name]])', false],
    'literal array member' => ['', 'static fn () => constant(["key" => "__COMPILER_HALT_OFFSET__"]["key"])', false],
    'arrow capture' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant($name)', false],
    'explicit capture' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static function () use ($name) { return constant($name); }', false],
    'captured prefix' => ['$prefix = "__COMPILER_"; ', 'static fn () => constant($prefix . "HALT_OFFSET__")', false],
    'interpolated prefix' => ['$prefix = "__COMPILER_"; ', 'static fn () => constant("{$prefix}HALT_OFFSET__")', false],
    'captured nested element' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant([["key" => $name]][0]["key"])', false],
    'computed element' => ['', 'static fn () => constant(["__COMPILER_" . "HALT_OFFSET__"][0])', false],
    'missing element' => ['', 'static fn () => constant([]["key"] ?? "__COMPILER_HALT_OFFSET__")', false],
    'overwritten element' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(...[0 => "PHP_INT_SIZE", 0 => $name])', false],
    'unpacked string key override' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(...["name" => "x", ...["name" => $name]])', false],
    'empty unpack before named lookup' => ['', 'static fn () => constant(...[], name: "__COMPILER_HALT_OFFSET__")', false],
    'empty unpack after argument' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(...[$name], ...[])', false],
    'empty capture before lookup' => ['$args = []; ', 'static fn () => constant(...$args, ...["__COMPILER_HALT_OFFSET__"])', false],
    'defined after empty unpack' => ['', 'static fn () => defined(...[], ...["constant_name" => "\\\\__COMPILER_HALT_OFFSET__"])', true],
    'captured array' => ['$names = ["__COMPILER_HALT_OFFSET__"]; ', 'static fn () => constant(...$names)', false],
    'captured array member' => ['$names = ["key" => "__COMPILER_HALT_OFFSET__"]; ', 'static fn () => constant($names["key"])', false],
    'nested capture' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => (static fn () => constant($name))()', false],
    'defined unpack' => ['', 'static fn () => defined(...["\\\\__COMPILER_HALT_OFFSET__"])', true],
    'defined captured name' => ['$name = "\\\\__COMPILER_HALT_OFFSET__"; ', 'static fn () => defined($name)', true],
    'defined captured named unpack' => ['$names = ["constant_name" => "\\\\__COMPILER_HALT_OFFSET__"]; ', 'static fn () => defined(...$names)', true],
    'boolean key with capture' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(...[true => $name])', false],
    'captured condition' => ['$flag = true; ', 'static fn () => constant($flag ? "__COMPILER_HALT_OFFSET__" : "PHP_VERSION_ID")', false],
    'captured null' => ['$name = null; ', 'static fn () => constant($name ?? "__COMPILER_HALT_OFFSET__")', false],
    'captured boolean array index' => ['$names = [1 => "__COMPILER_HALT_OFFSET__"]; $key = true; ', 'static fn () => constant($names[$key])', false],
    'known null array member' => ['$names = ["name" => null]; ', 'static fn () => constant($names["name"] ?? "__COMPILER_HALT_OFFSET__")', false],
    'capture after nested arrow scope' => [
        '$name = "__COMPILER_HALT_OFFSET__"; ',
        'static function () use ($name) { (static fn ($name) => constant($name))("PHP_VERSION_ID"); return constant($name); }',
        false,
    ],
    'capture after nested block scope' => [
        '$name = "__COMPILER_HALT_OFFSET__"; ',
        'static function () use ($name) { (static function ($name) { return constant($name); })("PHP_VERSION_ID"); return constant($name); }',
        false,
    ],
    'capture after sibling closure scopes' => [
        '$name = "__COMPILER_HALT_OFFSET__"; ',
        'static function () use ($name) { (static fn ($name) => constant($name))("PHP_VERSION_ID"); return (static fn () => constant($name))(); }',
        false,
    ],
]);

it('keeps superglobal names dynamic when they are absent at export', function (): void {
    $key = 'componenta' . bin2hex(random_bytes(8));
    $path = createTemporaryPhpFile(
        'componenta-env-name-',
        '<?php declare(strict_types=1); return static fn () => constant($_ENV['
            . var_export($key, true) . '] ?? "__COMPILER_HALT_OFFSET__");',
    );

    try {
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export(requireClosureFile($path)));
        $_ENV[$key] = 'PHP_VERSION_ID';
        expect($restored())->toBe(PHP_VERSION_ID);
    } finally {
        unset($_ENV[$key]);
        unlink($path);
    }
});

it('preserves ordinary captured and unpacked constant names', function (string $setup, string $body): void {
    $path = createTemporaryPhpFile(
        'componenta-portable-capture-name-',
        '<?php declare(strict_types=1); ' . $setup . 'return ' . $body . ';',
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        expect($original())->toBe(PHP_VERSION_ID)
            ->and($restored())->toBe($original());
    } finally {
        unlink($path);
    }
})->with([
    'literal unpack' => ['', 'static fn () => constant(...["PHP_VERSION_ID"])'],
    'ordinary duplicate key' => ['', 'static fn () => constant(...[0 => "__COMPILER_HALT_OFFSET__", 0 => "PHP_VERSION_ID"])'],
    'ordinary nested unpack' => ['$name = "PHP_VERSION_ID"; ', 'static fn () => constant(...[...[$name]])'],
    'reference to a runtime element' => [
        '$map = ["k" => "PHP_VERSION_ID"]; ',
        'static fn ($key = "k") => constant([&$map[$key]][0] ?? "__COMPILER_HALT_OFFSET__")',
    ],
    'ignored captured element' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant([$name, "PHP_VERSION_ID"][1])'],
    'overwritten captured name' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(...["name" => $name, ...["name" => "PHP_VERSION_ID"]])'],
    'empty unpack and ordinary name' => ['$args = []; ', 'static fn () => constant(...$args, name: "PHP_VERSION_ID")'],
    'interpolated ordinary name' => ['$prefix = "PHP_"; ', 'static fn () => constant("{$prefix}VERSION_ID")'],
    'coalescing with a present key' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant([0 => "PHP_VERSION_ID"][0] ?? $name)'],
    'assigned local is not missing' => [
        '',
        'static fn () => [($local = "PHP_VERSION_ID"), constant($local ?? "__COMPILER_HALT_OFFSET__")][1]',
    ],
    'a nested arrow can read a parameter of its parent' => [
        '',
        'static fn ($p = "PHP_VERSION_ID") => (static fn () => constant($p ?? "__COMPILER_HALT_OFFSET__"))()',
    ],
    'present string byte' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant(("x"[-1] ?? null) ? "PHP_VERSION_ID" : $name)'],
    'false condition' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant((true && false) ? $name : "PHP_VERSION_ID")'],
    'reference overwritten by a portable name' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => constant([0 => &$name, 0 => "PHP_VERSION_ID"][0])'],
    'unrelated nonliteral element' => ['', 'static fn () => constant(["k" => "PHP_VERSION_ID", "other" => PHP_INT_MAX]["k"])'],
    'ordinary literal array member' => ['', 'static fn () => constant(["key" => "PHP_VERSION_ID"]["key"])'],
    'capture' => ['$name = "PHP_VERSION_ID"; ', 'static fn () => constant($name)'],
    'captured unpack' => ['$names = ["name" => "PHP_VERSION_ID"]; ', 'static fn () => constant(...$names)'],
    'shadowed arrow parameter' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static fn () => (static fn ($name) => constant($name))("PHP_VERSION_ID")'],
    'shadowed closure parameter' => ['$name = "__COMPILER_HALT_OFFSET__"; ', 'static function () use ($name) { return (static function ($name) { return constant($name); })("PHP_VERSION_ID"); }'],
    'ordinary conditional' => ['', 'static fn () => constant(true ? "PHP_VERSION_ID" : "__COMPILER_HALT_OFFSET__")'],
    'ordinary false conditional' => ['', 'static fn () => constant(false ? "__COMPILER_HALT_OFFSET__" : "PHP_VERSION_ID")'],
    'ordinary shorthand conditional' => ['', 'static fn () => constant("PHP_VERSION_ID" ?: "__COMPILER_HALT_OFFSET__")'],
    'ordinary coalescing' => ['', 'static fn () => constant("PHP_VERSION_ID" ?? "__COMPILER_HALT_OFFSET__")'],
    'ordinary normalized index' => ['', 'static fn () => constant([1 => "PHP_VERSION_ID", 2 => "__COMPILER_HALT_OFFSET__"][true])'],
    'ordinary captured false condition' => ['$flag = false; ', 'static fn () => constant($flag ? "__COMPILER_HALT_OFFSET__" : "PHP_VERSION_ID")'],
    'ordinary captured false array key' => ['$names = [0 => "PHP_VERSION_ID", 1 => "__COMPILER_HALT_OFFSET__"]; $key = false; ', 'static fn () => constant($names[$key])'],
    'nested block local variable does not inherit an outer capture' => [
        '$name = "__COMPILER_HALT_OFFSET__"; ',
        'static function () use ($name) { return (static function () { $name = "PHP_VERSION_ID"; return constant($name); })(); }',
    ],
    'nested arrow inherits a shadowing parameter' => [
        '$name = "__COMPILER_HALT_OFFSET__"; ',
        'static function () use ($name) { return (static function ($name) { return (static fn () => constant($name))(); })("PHP_VERSION_ID"); }',
    ],
    'ordinary unpacked boolean key with capture' => [
        '$name = "PHP_VERSION_ID"; ',
        'static fn () => constant(...[false => $name])',
    ],
    'ordinary negative float array key' => [
        '$names = [-2 => "PHP_VERSION_ID"]; $key = -2.0; ',
        'static fn () => constant($names[$key])',
    ],
]);
