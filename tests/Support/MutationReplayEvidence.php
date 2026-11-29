<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Support;

use DOMDocument;
use DOMElement;
use RuntimeException;

/** @internal Evidence from a completed PHPUnit JUnit report. */
final class MutationReplayEvidence
{
    /**
     * @return array<string, 'passed'|'failure'|'error'|'skipped'>|null
     */
    public static function read(string $xml): ?array
    {
        if ($xml === '') {
            return null;
        }

        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $document->doctype !== null
            || $document->documentElement?->tagName !== 'testsuites'
        ) {
            return null;
        }

        $root = $document->documentElement;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName !== 'testsuite') {
                return null;
            }
        }

        $cases = [];
        foreach ($document->getElementsByTagName('testcase') as $node) {
            if (!$node->parentNode instanceof DOMElement || $node->parentNode->tagName !== 'testsuite') {
                return null;
            }

            $class = $node->getAttribute('class');
            $name = $node->getAttribute('name');
            if ($class === '' || $name === '') {
                return null;
            }

            $id = $class . '::' . $name;
            if (isset($cases[$id])) {
                return null;
            }

            $status = 'passed';
            foreach ($node->childNodes as $child) {
                if (!$child instanceof DOMElement || !in_array($child->tagName, ['failure', 'error', 'skipped'], true)) {
                    continue;
                }

                if ($status !== 'passed') {
                    return null;
                }

                $status = $child->tagName;
            }

            $cases[$id] = $status;
        }

        if ($cases === []) {
            return null;
        }

        // PHPUnit's JUnit logger reports executed cases (including bail),
        // not the number originally scheduled. Every suite must agree with
        // all its descendant cases, including aggregated nested suites.
        foreach ($document->getElementsByTagName('testsuite') as $suite) {
            if (!$suite->parentNode instanceof DOMElement
                || !in_array($suite->parentNode->tagName, ['testsuites', 'testsuite'], true)
            ) {
                return null;
            }

            foreach ($suite->childNodes as $child) {
                if ($child instanceof DOMElement && !in_array($child->tagName, ['testsuite', 'testcase'], true)) {
                    return null;
                }
            }

            if (!self::countersMatch($suite, $cases, true)) {
                return null;
            }
        }

        // PHPUnit omits aggregate counters on the testsuites root. If another
        // compatible reporter supplies them, validate every supplied count.
        if (!self::countersMatch($root, $cases, false)) {
            return null;
        }

        ksort($cases);

        return $cases;
    }

    /** @param array<string, 'passed'|'failure'|'error'|'skipped'> $cases */
    private static function countersMatch(DOMElement $suite, array $cases, bool $required): bool
    {
        $counts = ['tests' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0];
        foreach ($suite->getElementsByTagName('testcase') as $node) {
            $id = $node->getAttribute('class') . '::' . $node->getAttribute('name');
            ++$counts['tests'];
            switch ($cases[$id]) {
                case 'failure':
                    ++$counts['failures'];
                    break;
                case 'error':
                    ++$counts['errors'];
                    break;
                case 'skipped':
                    ++$counts['skipped'];
                    break;
            }
        }

        foreach ($counts as $attribute => $count) {
            if (!$required && !$suite->hasAttribute($attribute)) {
                continue;
            }
            if ($suite->getAttribute($attribute) !== (string) $count) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, 'passed'|'failure'|'error'|'skipped'>|null $cases
     * @param array<string, 'passed'|'failure'|'error'|'skipped'>|null $baseline
     * @return 'passed'|'detected'|'unverified'
     */
    public static function classify(int $exitCode, ?array $cases, ?array $baseline = null): string
    {
        if ($cases === null || $cases === []) {
            return 'unverified';
        }

        if ($baseline === null) {
            return $exitCode === 0 && in_array('passed', $cases, true)
                && !in_array('failure', $cases, true) && !in_array('error', $cases, true)
                ? 'passed'
                : 'unverified';
        }

        $detected = false;
        foreach ($cases as $id => $status) {
            if (!isset($baseline[$id])) {
                return 'unverified';
            }

            if ($status === $baseline[$id]) {
                continue;
            }

            if ($baseline[$id] !== 'passed' || !in_array($status, ['failure', 'error'], true)) {
                return 'unverified';
            }

            $detected = true;
        }

        // Bail may produce a subset of the original test cases. A genuine
        // failed or errored baseline test is sufficient to kill a mutant.
        if ($detected && in_array($exitCode, [1, 2], true)) {
            return 'detected';
        }

        // Successful processes must report exactly the same test identities
        // and outcomes, not merely the same number of test cases.
        return $exitCode === 0 && !$detected && $cases === $baseline
            ? 'passed'
            : 'unverified';
    }

    /**
     * @param array<string, 'passed'|'failure'|'error'|'skipped'>|null $cases
     * @return list<string>
     */
    public static function failedTests(?array $cases): array
    {
        $failures = [];
        foreach ($cases ?? [] as $id => $status) {
            if ($status === 'failure' || $status === 'error') {
                $failures[] = $id;
            }
        }

        return $failures;
    }

    /**
     * @param 'passed'|'detected'|'timeout'|'unverified' $status
     * @param array<string, 'passed'|'failure'|'error'|'skipped'>|null $cases
     */
    public static function assertIdentityControl(string $source, string $status, ?array $cases): void
    {
        if ($status !== 'passed') {
            throw new RuntimeException(sprintf(
                'Mutation instrumentation changed an identical source replacement for %s (%s); failed tests: %s.',
                $source,
                $status,
                implode(', ', self::failedTests($cases)),
            ));
        }
    }

}
