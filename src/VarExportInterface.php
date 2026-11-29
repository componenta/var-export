<?php

declare(strict_types=1);

namespace Componenta\VarExport;

use Componenta\VarExport\Exception\ExceptionInterface;

interface VarExportInterface
{
    /**
     * Return a standalone PHP expression, or null when the value is unsupported.
     *
     * @throws ExceptionInterface When a recognized value cannot be exported safely.
     */
    public function export(mixed $var): ?string;
}
