<?php

declare(strict_types=1);

namespace Componenta\VarExport;

final readonly class ScalarExporter implements VarExportInterface
{
    public function export(mixed $var): ?string
    {
        return match (true) {
            $var === null => 'null',
            is_bool($var) => $var ? 'true' : 'false',
            is_int($var) => self::exportInt($var),
            is_float($var) => self::exportFloat($var),
            is_string($var) => self::exportString($var),
            default => null,
        };
    }

    private static function exportInt(int $value): string
    {
        return $value === PHP_INT_MIN
            ? (string) ($value + 1) . ' - 1'
            : (string) $value;
    }

    private static function exportFloat(float $value): string
    {
        if ($value === INF) {
            return '\\INF';
        }

        if ($value === -INF) {
            return '-\\INF';
        }

        if (is_nan($value)) {
            return '\\NAN';
        }

        $formatted = sprintf('%.16H', $value);
        if ($value !== (float) $formatted) {
            $formatted = sprintf('%.17H', $value);
        }

        return strpbrk($formatted, '.eE') === false
            ? $formatted . '.0'
            : $formatted;
    }

    private static function exportString(string $value): string
    {
        /** @var array<string, string>|null $textEscapes */
        static $textEscapes = null;
        $textEscapes ??= self::createTextEscapes();

        if (self::isValidUtf8($value)) {
            return '"' . strtr($value, $textEscapes) . '"';
        }

        /** @var array<string, string>|null $binaryEscapes */
        static $binaryEscapes = null;
        if (!is_array($binaryEscapes)) {
            $binaryEscapes = $textEscapes;
            for ($byte = 128; $byte <= 255; ++$byte) {
                $binaryEscapes[chr($byte)] = sprintf('\\x%02X', $byte);
            }
        }

        return '"' . strtr($value, $binaryEscapes) . '"';
    }

    /** @return array<string, string> */
    private static function createTextEscapes(): array
    {
        $escapes = [
            '"' => '\\"',
            '
    {
        if (preg_match('//u', $value) === 1) {
            return true;
        }

        if (preg_last_error() === PREG_BAD_UTF8_ERROR) {
            return false;
        }

        // A PCRE resource limit is not evidence of invalid UTF-8.
        // Use the native JSON encoder as an independent validation fallback.
        try {
            json_encode($value, JSON_THROW_ON_ERROR);

            return true;
        } catch (\JsonException) {
            return false;
        }
    }
}
 => '\\
    {
        if (preg_match('//u', $value) === 1) {
            return true;
        }

        if (preg_last_error() === PREG_BAD_UTF8_ERROR) {
            return false;
        }

        // A PCRE resource limit is not evidence of invalid UTF-8.
        // Use the native JSON encoder as an independent validation fallback.
        try {
            json_encode($value, JSON_THROW_ON_ERROR);

            return true;
        } catch (\JsonException) {
            return false;
        }
    }
}
,
            "\\" => '\\\\',
            "\x7F" => '\\x7F',
        ];
        for ($byte = 0; $byte < 32; ++$byte) {
            $escapes[chr($byte)] = match ($byte) {
                9 => '\\t',
                10 => '\\n',
                11 => '\\v',
                12 => '\\f',
                13 => '\\r',
                27 => '\\e',
                default => sprintf('\\x%02X', $byte),
            };
        }

        return $escapes;
    }

    private static function isValidUtf8(string $value): bool
    {
        if (preg_match('//u', $value) === 1) {
            return true;
        }

        if (preg_last_error() === PREG_BAD_UTF8_ERROR) {
            return false;
        }

        // A PCRE resource limit is not evidence of invalid UTF-8.
        // Use the native JSON encoder as an independent validation fallback.
        try {
            json_encode($value, JSON_THROW_ON_ERROR);

            return true;
        } catch (\JsonException) {
            return false;
        }
    }
}
