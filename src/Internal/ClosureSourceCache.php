<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

/**
 * Per-resolver bounded cache of parsed sources. A hit requires identical
 * source bytes, not merely the same filename or filesystem metadata.
 *
 * @internal
 */
final class ClosureSourceCache
{
    private const int MAX_CACHED_FILES = 4;
    private const int MAX_CACHED_SOURCE_BYTES = 262144;

    /** @var array<string, ClosureSourceSnapshot> */
    private array $snapshots = [];

    public function find(string $filename, string $source): ?ClosureSourceSnapshot
    {
        $snapshot = $this->snapshots[$filename] ?? null;
        unset($this->snapshots[$filename]);

        if ($snapshot === null || !$snapshot->matchesSource($source)) {
            return null;
        }

        // A successful lookup promotes the snapshot to most recently used.
        $this->snapshots[$filename] = $snapshot;

        return $snapshot;
    }

    public function store(string $filename, ClosureSourceSnapshot $snapshot): void
    {
        // Replacing a source invalidates its previous snapshot even if the
        // replacement exceeds the per-file retention limit.
        unset($this->snapshots[$filename]);

        if ($snapshot->sourceByteLength() > self::MAX_CACHED_SOURCE_BYTES) {
            return;
        }

        if (count($this->snapshots) >= self::MAX_CACHED_FILES) {
            array_shift($this->snapshots);
        }

        $this->snapshots[$filename] = $snapshot;
    }
}
