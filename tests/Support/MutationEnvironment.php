<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Support;

use HashContext;
use RuntimeException;

/** @internal Fingerprint stable inputs to the mutation suite, excluding generated caches. */
final class MutationEnvironment
{
    public static function fingerprint(string $root): string
    {
        $context = hash_init('sha256');
        $extensions = [];
        foreach (get_loaded_extensions() as $extension) {
            $extensions[$extension] = phpversion($extension);
        }
        ksort($extensions);

        self::append($context, [
            'php' => PHP_VERSION,
            'binary' => PHP_BINARY,
            'sapi' => PHP_SAPI,
            'os' => PHP_OS_FAMILY,
            'int_size' => PHP_INT_SIZE,
            'zts' => PHP_ZTS,
            'debug' => PHP_DEBUG,
            'extensions' => $extensions,
        ]);

        foreach (['composer.json', 'composer.lock', 'phpunit.xml', 'vendor/composer/installed.json'] as $file) {
            self::addFile($context, $root . '/' . $file, $file);
        }
        foreach (['src', 'tests', 'tools', 'vendor'] as $directory) {
            self::addDirectory($context, $root, $directory);
        }

        $ini = php_ini_loaded_file();
        if ($ini !== false) {
            self::addFile($context, $ini, 'ini:' . $ini);
        }
        $scanned = php_ini_scanned_files();
        if ($scanned !== false && $scanned !== '') {
            foreach (explode(',', $scanned) as $file) {
                $file = trim($file);
                if ($file !== '') {
                    self::addFile($context, $file, 'ini:' . $file);
                }
            }
        }

        return hash_final($context);
    }

    public static function assertMatches(string $expected, string $root): void
    {
        if (!hash_equals($expected, self::fingerprint($root))) {
            throw new RuntimeException('Mutation inputs or PHP environment changed; generate a new mutation inventory.');
        }
    }

    private static function addDirectory(HashContext $context, string $root, string $relative): void
    {
        $directory = $root . '/' . $relative;
        if (is_link($directory) || !is_dir($directory)) {
            throw new RuntimeException('Cannot fingerprint mutation directory: ' . $relative);
        }

        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Cannot read mutation directory: ' . $relative);
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            // Pest creates and modifies its own cache and mutant files.
            // Do not exclude similarly named files in the project itself.
            if (($relative === 'vendor' || str_starts_with($relative, 'vendor/'))
                && in_array($entry, ['.git', '.temp', '.cache', '.phpunit.cache', '.pest.cache'], true)
            ) {
                continue;
            }

            $path = $relative . '/' . $entry;
            $absolute = $root . '/' . $path;
            if (is_dir($absolute)) {
                self::addDirectory($context, $root, $path);
            } else {
                self::addFile($context, $absolute, $path);
            }
        }
    }

    private static function addFile(HashContext $context, string $path, string $identity): void
    {
        if (!is_file($path)) {
            throw new RuntimeException('Cannot fingerprint mutation file: ' . $identity);
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException('Cannot hash mutation file: ' . $identity);
        }
        self::append($context, [$identity, $hash]);
    }

    /** @param array<mixed> $value */
    private static function append(HashContext $context, array $value): void
    {
        hash_update($context, json_encode($value, JSON_THROW_ON_ERROR) . "\n");
    }
}
