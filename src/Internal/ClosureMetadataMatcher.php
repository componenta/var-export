<?php

declare(strict_types=1);

namespace Componenta\VarExport\Internal;

use Componenta\VarExport\Exception\ExportException;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure as ClosureNode;
use ReflectionFunction;

/** @internal */
final class ClosureMetadataMatcher
{
    public function matches(
        ClosureNode|ArrowFunction $node,
        ReflectionFunction $reflection,
    ): bool {
        $parameters = $reflection->getParameters();
        if (
            !ClosureSourceOwnerMatcher::matches($node, $reflection)
            || !ClosureSignatureMatcher::matchesShape($node, $reflection, $parameters)
        ) {
            return false;
        }

        // Check independent metadata even when one value is unverifiable.
        // A known mismatch rules this candidate out; an unverifiable but
        // otherwise matching candidate must remain a possible source.
        $deferredError = null;
        try {
            if (!ClosureBodyMetadataMatcher::matches($node, $reflection)) {
                return false;
            }
        } catch (ExportException $error) {
            $deferredError = $error;
        }

        foreach ($parameters as $index => $parameter) {
            try {
                if (!ClosureSignatureMatcher::matchesDefault($node->params[$index]->default, $parameter, $reflection)) {
                    return false;
                }
            } catch (ExportException $error) {
                $deferredError ??= $error;
            }

            try {
                if (!ClosureAttributeMatcher::matches(
                    $node->params[$index]->attrGroups,
                    $parameter->getAttributes(),
                    $reflection,
                )) {
                    return false;
                }
            } catch (ExportException $error) {
                $deferredError ??= $error;
            }
        }

        try {
            if (!ClosureAttributeMatcher::matches($node->attrGroups, $reflection->getAttributes(), $reflection)) {
                return false;
            }
        } catch (ExportException $error) {
            $deferredError ??= $error;
        }

        if ($deferredError !== null) {
            throw $deferredError;
        }

        return true;
    }
}
