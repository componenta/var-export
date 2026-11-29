<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Tests\Fixture\ClosureMarker;
use Componenta\VarExport\VarExport;
use ReflectionFunction;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('distinguishes closures with the same end line and different keyword lines', function (string $source): void {
    $path = createTemporaryPhpFile('componenta-shared-end-line-', '<?php declare(strict_types=1); ' . $source);

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($original())->toBe(2)
            ->and($restored())->toBe(2);
    } finally {
        unlink($path);
    }
})->with([
    'block' => ['$first = static function (): int {' . "\n" . 'return 1; }; return static function (): int { return 2; };'],
    'arrow' => ['$first = static fn (): int =>' . "\n" . '1; return static fn (): int => 2;'],
]);

it('uses the function keyword line after multiline attributes and a static modifier', function (string $expression): void {
    $path = createTemporaryPhpFile(
        'componenta-closure-keyword-',
        '<?php declare(strict_types=1); return #[\\' . ClosureMarker::class . '("marker")]'
        . "\nstatic\n/* comment */ " . $expression,
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($restored())->toBe(42)
            ->and((new ReflectionFunction($restored))->getAttributes(ClosureMarker::class)[0]->getArguments())
            ->toBe(['marker']);
    } finally {
        unlink($path);
    }
})->with([
    'block' => ['function (): int { return 42; };'],
    'arrow' => ['fn (): int => 42;'],
]);

it('matches arrow functions when Zend records the following delimiter line', function (string $source): void {
    $path = createTemporaryPhpFile('componenta-arrow-end-line-', '<?php declare(strict_types=1); ' . $source);

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));

        expect($original())->toBe(42)
            ->and($restored())->toBe(42);
    } finally {
        unlink($path);
    }
})->with([
    'semicolon on next line' => ["return static fn (): int => 42\n;"],
    'comments before semicolon' => ["return static fn (): int => 42 /* a\nb */\n// c\n;"],
    'doc comment before delimiter' => ["return static fn (): int => 42\n/** delimiter comment */\n;"],
    'outer parentheses' => ["return (static fn (): int => 42\n)\n;"],
    'parenthesized body' => ["return static fn (): int => (\n42\n)\n;"],
    'array delimiter' => ["return [static fn (): int => 42\n][0];"],
    'array comma' => ["return [static fn (): int => 42\n, null][0];"],
    'PHP closing tag' => ["return static fn (): int => 42\n?>\n"],
    'match body' => ["return static fn (): int => match (42) {\n42 => 42,\n}\n;"],
]);

it('locates the closure keyword directly after attributes and intervening documentation', function (
    string $separator,
    string $expression,
    string|false $comment,
): void {
    $path = createTemporaryPhpFile(
        'componenta-adjacent-attribute-',
        '<?php declare(strict_types=1); return #[\\' . ClosureMarker::class . '("marker")]'
        . $separator . $expression,
    );

    try {
        $original = requireClosureFile($path);
        $restored = evaluateClosureExpression(VarExport::withDefaults()->export($original));
        $reflection = new ReflectionFunction($restored);

        expect($original())->toBe(42)
            ->and($restored())->toBe(42)
            ->and($reflection->isStatic())->toBeFalse()
            ->and($reflection->getAttributes(ClosureMarker::class)[0]->getArguments())->toBe(['marker'])
            ->and($reflection->getDocComment())->toBe($comment);
    } finally {
        unlink($path);
    }
})->with([
    'adjacent arrow' => ['', 'fn (): int => 42;', false],
    'adjacent block' => ['', 'function (): int { return 42; };', false],
    'documented arrow' => ["/** adjacent */\n", 'fn (): int => 42;', '/** adjacent */'],
    'documented block' => ["/** adjacent */\n", 'function (): int { return 42; };', '/** adjacent */'],
]);
