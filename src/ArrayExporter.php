<?php

declare(strict_types=1);

namespace Componenta\VarExport;

use Componenta\VarExport\Exception\ExportException;
use Componenta\VarExport\Internal\ContextualExporterInterface;
use Componenta\VarExport\Internal\ExportContext;
use Error;
use ReflectionReference;

final class ArrayExporter implements ContextualExporterInterface, VarExportAwareInterface
{
    private const int MAX_DEPTH = 256;

    private ?VarExport $varExport = null;
    private readonly ScalarExporter $keyExporter;

    public function __construct()
    {
        $this->keyExporter = new ScalarExporter();
    }

    public function withVarExport(VarExport $varExport): static
    {
        $exporter = clone $this;
        $exporter->varExport = $varExport;

        return $exporter;
    }

    public function export(mixed $var): ?string
    {
        if (!is_array($var)) {
            return null;
        }

        $varExport = $this->varExport;
        if ($varExport === null) {
            throw ExportException::exporterIsNotBound(self::class);
        }

        return $varExport->exportUsing($this, $var);
    }

    /** @internal */
    public function exportInContext(mixed $var, ExportContext $context): ?string
    {
        if (!is_array($var)) {
            return null;
        }

        if ($this->varExport === null) {
            throw ExportException::exporterIsNotBound(self::class);
        }

        if ($context->depth >= self::MAX_DEPTH) {
            throw new ExportException(
                sprintf('Cannot export an array nested deeper than %d levels.', self::MAX_DEPTH),
                ['path' => $context->path, 'max_depth' => self::MAX_DEPTH],
            );
        }

        $array = $var;
        if (key($array) !== array_key_first($array)) {
            throw ExportException::arrayPointer($context->path);
        }

        $isList = array_is_list($array);
        $literalIndex = $isList ? count($array) : $this->literalAppendIndex($array);

        if ($this->nextAppendIndex($array) !== $literalIndex) {
            throw ExportException::arrayAppendIndex($context->path);
        }

        // With no integer keys, an immediate append at zero cannot distinguish
        // the native uninitialized index from an explicit zero left by a
        // removed integer key. A negative insertion exposes the difference.
        if ($literalIndex === 0 && !array_key_exists(-1, $array)) {
            $probe = $array;
            $probe[-2] = null;
            if ($this->nextAppendIndex($probe) !== -1) {
                throw ExportException::arrayAppendIndex($context->path);
            }
        }

        if ($array === []) {
            return '[]';
        }

        $itemIndent = str_repeat(' ', ($context->depth + 1) * 4);
        $closingIndent = str_repeat(' ', $context->depth * 4);
        $entries = [];

        foreach ($array as $key => $value) {
            if (ReflectionReference::fromArrayElement($array, $key) !== null) {
                throw ExportException::arrayReference([...$context->path, $key]);
            }

            $expression = $context->exportChild($value, $key);

            $keyExpression = $isList
                ? ''
                : $this->exportKey($key) . ' => ';
            $entries[] = $itemIndent . $keyExpression . $expression;
        }

        return "[\n"
            . implode(",\n", $entries)
            . ",\n"
            . $closingIndent
            . ']';
    }

    /** @param array<mixed> $array */
    private function nextAppendIndex(array $array): ?int
    {
        // The next free index depends on the array's mutation history.
        // Even an occupied PHP_INT_MAX key need not prevent an append.
        try {
            $array[] = null;
        } catch (Error) { // @phpstan-ignore catch.neverThrown (PHP throws when the next free index is occupied.)
            return null;
        }

        return (int) array_key_last($array);
    }

    /** @param array<mixed> $array */
    private function literalAppendIndex(array $array): ?int
    {
        $maximum = null;
        foreach ($array as $key => $_) {
            if (is_int($key) && ($maximum === null || $key > $maximum)) {
                $maximum = $key;
            }
        }

        if ($maximum === PHP_INT_MAX) {
            return null;
        }

        return $maximum === null ? 0 : $maximum + 1;
    }

    private function exportKey(int|string $key): string
    {
        return $this->keyExporter->export($key)
            ?? throw new \LogicException('Array keys are always supported by ScalarExporter.');
    }
}
