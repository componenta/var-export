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
