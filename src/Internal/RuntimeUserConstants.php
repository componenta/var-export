<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

/** @internal */
final class RuntimeUserConstants
{
    /** @return array<string, true> */
    public static function names(): array
    {
        $names = [];
        foreach (array_keys(get_defined_constants(true)['user'] ?? []) as $name) {
            if (is_string($name)) {
                $names[self::normalize($name)] = true;
            }
        }

        return $names;
    }

    /**
     * PHP resolves the namespace part case-insensitively, but not the
     * constant's final identifier.
     *
     * @param array<string, true> $names
     */
    public static function contains(array $names, string $name): bool
    {
        return isset($names[self::normalize($name)]);
    }

    /**
     * Reflection's string representation does not identify namespace fallback
     * flags. A qualified-looking name may resolve to its global last segment.
     *
     * @param array<string, true> $names
     */
    public static function mayResolveToUserConstant(array $names, string $name): bool
    {
        if (self::contains($names, $name)) {
            return true;
        }

        $separator = strrpos($name, '\\');

        return $separator !== false && self::contains($names, substr($name, $separator + 1));
    }

    private static function normalize(string $name): string
    {
        $name = ltrim($name, '\\');
        $separator = strrpos($name, '\\');

        return $separator === false
            ? $name
            : strtolower(substr($name, 0, $separator)) . substr($name, $separator);
    }
}
