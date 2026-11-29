<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Fixture;

use ArrayAccess;
use LogicException;

/** @implements ArrayAccess<array-key, string> */
final class InterpolationOffsetProbe implements ArrayAccess
{
    /** @var list<array-key> */
    public array $offsets = [];

    public function offsetExists(mixed $offset): bool
    {
        throw new LogicException('Interpolation must only read an offset.');
    }

    public function offsetGet(mixed $offset): string
    {
        if (!is_int($offset) && !is_string($offset)) {
            throw new LogicException('Expected an integer or string offset.');
        }

        $this->offsets[] = $offset;

        return get_debug_type($offset) . ':' . $offset;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Unexpected write.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Unexpected removal.');
    }
}
