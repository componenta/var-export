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
    'runtime conditional' => ['constant($name ? "PHP_VERSION_ID" : "__COMPILER_HALT_OFFSET__")', ['yes']],
    'runtime coalescing' => ['constant($name ?? "__COMPILER_HALT_OFFSET__")', ['PHP_VERSION_ID']],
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
