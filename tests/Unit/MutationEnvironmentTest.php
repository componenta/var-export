<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Tests\Support\MutationEnvironment;
use RuntimeException;

it('binds the mutation inventory to source, test, configuration and dependency contents', function (): void {
    $root = sys_get_temp_dir() . '/componenta-mutation-environment-' . bin2hex(random_bytes(8));
    $files = [
        'composer.json',
        'composer.lock',
        'phpunit.xml',
        'src/Exporter.php',
        'tests/ExporterTest.php',
        'tools/recheck.php',
        'vendor/composer/installed.json',
        'vendor/dependency/library/Code.php',
        'vendor/pestphp/pest-plugin-mutate/.temp/mutations/example.php',
    ];
    try {
        foreach ($files as $file) {
            $directory = dirname($root . '/' . $file);
            if (!is_dir($directory)) {
                mkdir($directory, 0700, true);
            }
            file_put_contents($root . '/' . $file, 'original');
        }

        $original = MutationEnvironment::fingerprint($root);
        foreach (array_slice($files, 0, -1) as $file) {
            file_put_contents($root . '/' . $file, 'changed');
            expect(MutationEnvironment::fingerprint($root))->not->toBe($original)
                ->and(fn () => MutationEnvironment::assertMatches($original, $root))
                ->toThrow(RuntimeException::class, 'Mutation inputs or PHP environment changed');
            file_put_contents($root . '/' . $file, 'original');
            expect(MutationEnvironment::fingerprint($root))->toBe($original);
        }

        $extra = $root . '/tests/AdditionalTest.php';
        file_put_contents($extra, 'new test');
        try {
            expect(MutationEnvironment::fingerprint($root))->not->toBe($original);
        } finally {
            unlink($extra);
        }

        $mutant = $files[count($files) - 1];
        file_put_contents($root . '/' . $mutant, 'new mutant');
        expect(MutationEnvironment::fingerprint($root))->toBe($original);
        MutationEnvironment::assertMatches($original, $root);
    } finally {
        if (is_dir($root)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $entry) {
                if (!$entry instanceof \SplFileInfo) {
                    throw new RuntimeException('Unexpected filesystem iterator entry.');
                }
                if ($entry->isDir()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($root);
        }
    }
});
