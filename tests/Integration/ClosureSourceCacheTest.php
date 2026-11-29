<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Integration;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\VarExport;

use function Componenta\VarExport\Tests\Support\createTemporaryPhpFile;
use function Componenta\VarExport\Tests\Support\evaluateClosureExpression;
use function Componenta\VarExport\Tests\Support\overwriteFile;
use function Componenta\VarExport\Tests\Support\requireClosureFile;

it('reuses source metadata without sharing captured values or mutating the cached syntax tree', function (): void {
    $source = '<?php declare(strict_types=1); $value = $GLOBALS["componenta_test_capture"]; return static fn (): string => strtoupper($value);';
    $path = createTemporaryPhpFile('componenta-source-cache-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $GLOBALS['componenta_test_capture'] = 'first';
        $first = requireClosureFile($path);
        $GLOBALS['componenta_test_capture'] = 'second';
        $second = requireClosureFile($path);

        $firstExpression = $exporter->export($first);
        $secondExpression = $exporter->export($second);

        expect(evaluateClosureExpression($firstExpression)())->toBe('FIRST')
            ->and(evaluateClosureExpression($secondExpression)())->toBe('SECOND')
            ->and($exporter->export($first))->toBe($firstExpression);

        overwriteFile($path, '<?php declare(strict_types=1); return static fn (): string => "replacement";');
        expect(fn (): string => $exporter->export($first))->toThrow(ExportException::class, 'no longer matches');

        $replacement = requireClosureFile($path);
        expect(evaluateClosureExpression($exporter->export($replacement))())->toBe('replacement');
    } finally {
        unset($GLOBALS['componenta_test_capture']);
        unlink($path);
    }
});

it('does not share generated strict-mode guards between strict and coercive source files', function (): void {
    $strict = createTemporaryPhpFile('componenta-strict-cache-', '<?php declare(strict_types=1); return static fn (): int => 42;');
    $coercive = createTemporaryPhpFile('componenta-coercive-cache-', '<?php declare(strict_types=0); return static fn (): int => "42";');
    $target = null;
    $exporter = VarExport::withDefaults();

    try {
        $strictClosure = requireClosureFile($strict);
        $coerciveClosure = requireClosureFile($coercive);
        $strictExpression = $exporter->export($strictClosure);
        $coerciveExpression = $exporter->export($coerciveClosure);
        $target = createTemporaryPhpFile('componenta-coercive-target-', '<?php declare(strict_types=0); return ' . $coerciveExpression . ';');

        expect(evaluateClosureExpression($strictExpression)())->toBe(42)
            ->and(requireClosureFile($target)())->toBe(42)
            ->and($exporter->export($strictClosure))->toBe($strictExpression)
            ->and(fn (): \Closure => evaluateClosureExpression($coerciveExpression))->toThrow(ExportException::class, 'strict_types');
    } finally {
        unlink($strict);
        unlink($coercive);
        if ($target !== null) {
            unlink($target);
        }
    }
});

it('reports name resolution failures after a provider changes without reusing a stale source snapshot', function (): void {
    $source = '<?php declare(strict_types=1); use DateTime as Alias; return static fn (): string => Alias::class;';
    $path = createTemporaryPhpFile('componenta-invalid-alias-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $closure = requireClosureFile($path);
        $expression = $exporter->export($closure);
        expect(evaluateClosureExpression($expression)())->toBe(\DateTime::class);

        overwriteFile(
            $path,
            '<?php declare(strict_types=1); use DateTime as Alias; use DateTimeImmutable as Alias; return static fn (): string => Alias::class;',
        );

        try {
            $exporter->export($closure);
            throw new \LogicException('Expected conflicting imports to be rejected.');
        } catch (ExportException $error) {
            expect($error->getMessage())->toContain('Cannot resolve names')
                ->and($error->getPrevious())->toBeInstanceOf(\PhpParser\Error::class)
                ->and($error->context['filename'])->toBe($path)
                ->and($error->getFile())->toBe($path);
        }

        overwriteFile($path, $source);
        expect($exporter->export($closure))->toBe($expression);
    } finally {
        unlink($path);
    }
});

it('invalidates a cached source even when the file size and modification time are unchanged', function (): void {
    $source = '<?php declare(strict_types=1); return static fn (int $value = 1): int => $value;';
    $replacement = '<?php declare(strict_types=1); return static fn (int $value = 2): int => $value;';
    $path = createTemporaryPhpFile('componenta-same-stat-cache-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $timestamp = 1700000000;
        expect(touch($path, $timestamp))->toBeTrue();
        clearstatcache(true, $path);
        $originalStat = stat($path);
        if ($originalStat === false) {
            throw new \LogicException('Unable to stat the original source.');
        }

        $original = requireClosureFile($path);
        $expression = $exporter->export($original);
        expect(evaluateClosureExpression($expression)())->toBe(1);

        overwriteFile($path, $replacement);
        expect(touch($path, $timestamp))->toBeTrue();
        clearstatcache(true, $path);
        $replacementStat = stat($path);
        if ($replacementStat === false) {
            throw new \LogicException('Unable to stat the replacement source.');
        }

        expect($replacementStat['size'])->toBe($originalStat['size'])
            ->and($replacementStat['mtime'])->toBe($originalStat['mtime'])
            ->and(fn (): string => $exporter->export($original))
            ->toThrow(ExportException::class, 'no longer matches');

        $current = requireClosureFile($path);
        expect(evaluateClosureExpression($exporter->export($current))())->toBe(2);

        overwriteFile($path, $source);
        expect(touch($path, $timestamp))->toBeTrue();
        clearstatcache(true, $path);
        expect($exporter->export($original))->toBe($expression);
    } finally {
        unlink($path);
    }
});

it('keeps exports independent across many providers including oversized source files', function (): void {
    $exporter = VarExport::withDefaults();
    $paths = [];
    $closures = [];
    $expressions = [];
    $source = static fn (int $value, int $padding): string => '<?php declare(strict_types=1); /*'
        . str_repeat('x', $padding) . '*/ return static fn (int $value = ' . $value . '): int => $value;';

    try {
        foreach ([0, 0, 262000, 262144, 262145, 0, 0] as $value => $padding) {
            $path = createTemporaryPhpFile('componenta-multiple-snapshots-', $source($value, $padding));
            $paths[$value] = $path;
            $closures[$value] = requireClosureFile($path);
            $expressions[$value] = $exporter->export($closures[$value]);

            expect(evaluateClosureExpression($expressions[$value])())->toBe($value);
        }

        // Revisit older and newer files across cache eviction and bypass.
        foreach ([6, 0, 4, 2, 1, 5, 3, 0] as $value) {
            expect($exporter->export($closures[$value]))->toBe($expressions[$value]);
        }

        overwriteFile($paths[0], $source(77, 0));
        expect(fn (): string => $exporter->export($closures[0]))
            ->toThrow(ExportException::class, 'no longer matches');
        expect(evaluateClosureExpression($exporter->export(requireClosureFile($paths[0])))())->toBe(77);

        // The changed provider must not corrupt another file's snapshot.
        expect($exporter->export($closures[4]))->toBe($expressions[4]);
    } finally {
        foreach ($paths as $path) {
            unlink($path);
        }
    }
});

it('reports the conflicting import line rather than the location of the runtime closure', function (): void {
    $source = "<?php use DateTime as Alias;\n\n\nreturn static fn (): string => Alias::class;";
    $path = createTemporaryPhpFile('componenta-import-line-', $source);
    $exporter = VarExport::withDefaults();

    try {
        $closure = requireClosureFile($path);
        $before = $exporter->export($closure);
        overwriteFile(
            $path,
            "<?php use DateTime as Alias; use DateTimeImmutable as Alias;\n\n\nreturn static fn (): string => Alias::class;",
        );

        $caught = null;
        try {
            $exporter->export($closure);
        } catch (ExportException $error) {
            $caught = $error;
        }

        if (!$caught instanceof ExportException) {
            throw new \LogicException('Expected conflicting imports to be rejected.');
        }

        expect($caught->getMessage())->toContain('Cannot resolve names')
            ->and($caught->context)->toBe(['filename' => $path])
            ->and($caught->getPrevious())->toBeInstanceOf(\PhpParser\Error::class)
            ->and($caught->getFile())->toBe($path)
            ->and($caught->getLine())->toBe(1);

        overwriteFile($path, $source);
        expect($exporter->export($closure))->toBe($before);
    } finally {
        unlink($path);
    }
});
