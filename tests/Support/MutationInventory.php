<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Support;

use RuntimeException;

/** @internal Validate the complete mutation inventory before executing it. */
final class MutationInventory
{
    /**
     * @return array{
     *     environment_hash: string,
     *     total: int,
     *     mutations: list<array{
     *         id: string,
     *         source: string,
     *         mutant: string,
     *         source_hash: string,
     *         mutant_hash: string,
     *         result: 'tested'|'untested'|'uncovered'|'timeout'
     *     }>
     * }
     */
    public static function parse(string $json): array
    {
        $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || !self::validHash($manifest['environment_hash'] ?? null)
            || !is_array($manifest['mutations'] ?? null)
            || !array_is_list($manifest['mutations'])
            || !is_int($manifest['total'] ?? null) || $manifest['total'] < 1
            || count($manifest['mutations']) !== $manifest['total']
        ) {
            throw new RuntimeException('Invalid or incomplete mutation inventory.');
        }

        $ids = [];
        $mutations = [];
        foreach ($manifest['mutations'] as $entry) {
            if (!is_array($entry)
                || !is_string($entry['id'] ?? null) || $entry['id'] === ''
                || !is_string($entry['source'] ?? null) || $entry['source'] === ''
                || !is_string($entry['mutant'] ?? null) || $entry['mutant'] === ''
                || !self::validHash($entry['source_hash'] ?? null)
                || !self::validHash($entry['mutant_hash'] ?? null)
                || !is_string($entry['result'] ?? null)
                || !in_array($entry['result'], ['tested', 'untested', 'uncovered', 'timeout'], true)
            ) {
                throw new RuntimeException('Unexpected or incomplete mutation result.');
            }

            if (isset($ids[$entry['id']])) {
                throw new RuntimeException('Duplicate mutation identifier: ' . $entry['id']);
            }

            $ids[$entry['id']] = true;
            $mutations[] = [
                'id' => $entry['id'],
                'source' => $entry['source'],
                'mutant' => $entry['mutant'],
                'source_hash' => $entry['source_hash'],
                'mutant_hash' => $entry['mutant_hash'],
                'result' => $entry['result'],
            ];
        }

        return [
            'environment_hash' => $manifest['environment_hash'],
            'total' => $manifest['total'],
            'mutations' => $mutations,
        ];
    }

    /** @phpstan-assert-if-true string $hash */
    private static function validHash(mixed $hash): bool
    {
        return is_string($hash) && strlen($hash) === 64 && strspn($hash, '0123456789abcdef') === 64;
    }
}
