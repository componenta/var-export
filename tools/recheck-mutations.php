<?php

declare(strict_types=1);

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Execute the unfiltered suite in a fresh PHP process. A nonzero exit alone
 * is not sufficient evidence: require a reported failed or errored test.
 *
 * @return array{status: 'passed'|'detected'|'timeout'|'unverified', tests: int}
 */
function runMutationSuite(string $junit, ?string $source = null, ?string $mutant = null): array
{
    if (is_file($junit)) {
        unlink($junit);
    }

    $process = new Process(
        [
            PHP_BINARY,
            'vendor/bin/pest',
            '--compact',
            '--bail',
            '--no-coverage',
            '--do-not-cache-result',
            '--order-by=random',
            '--random-order-seed=314159',
            '--log-junit=' . $junit,
        ],
        dirname(__DIR__),
        [
            'COMPONENTA_MUTATION_MANIFEST' => false,
            'PEST_MUTATION_TESTING' => $source ?? false,
            'PEST_MUTATION_FILE' => $mutant ?? false,
            'XDEBUG_MODE' => 'off',
        ],
        timeout: 90,
    );

    try {
        $status = $process->run();
    } catch (ProcessTimedOutException) {
        return ['status' => 'timeout', 'tests' => 0];
    }

    $document = new DOMDocument();
    if (!is_file($junit) || !$document->load($junit, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return ['status' => 'unverified', 'tests' => 0];
    }

    $xpath = new DOMXPath($document);
    $tests = $xpath->query('//testcase');
    $failures = $xpath->query('//testcase[failure or error]');
    if ($tests === false || $failures === false || $tests->length === 0) {
        return ['status' => 'unverified', 'tests' => 0];
    }

    if ($status !== 0 && $failures->length > 0) {
        return ['status' => 'detected', 'tests' => $tests->length];
    }

    return [
        'status' => $status === 0 && $failures->length === 0 ? 'passed' : 'unverified',
        'tests' => $tests->length,
    ];
}

function recheckMutations(string $manifestPath): int
{
    $contents = file_get_contents($manifestPath);
    if ($contents === false) {
        throw new RuntimeException('Cannot read the mutation inventory. Run Pest with COMPONENTA_MUTATION_MANIFEST first.');
    }

    $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || !is_array($manifest['mutations'] ?? null)
        || !is_int($manifest['total'] ?? null) || $manifest['total'] < 1
        || count($manifest['mutations']) !== $manifest['total']
    ) {
        throw new RuntimeException('Invalid or incomplete mutation inventory.');
    }

    $root = dirname(__DIR__);
    $sourceRoot = $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
    $mutantRoot = realpath($root . '/vendor/pestphp/pest-plugin-mutate/.temp/mutations');
    if ($mutantRoot === false) {
        throw new RuntimeException('Generated Pest mutations are unavailable.');
    }

    $junit = tempnam(sys_get_temp_dir(), 'componenta-mutation-recheck-');
    if ($junit === false) {
        throw new RuntimeException('Cannot allocate a temporary JUnit report.');
    }

    $pestDetected = 0;
    $replayedDetected = 0;
    $replayed = 0;
    $results = [];

    try {
        $baseline = runMutationSuite($junit);
        if ($baseline['status'] !== 'passed') {
            throw new RuntimeException('The unmutated full test suite must pass before rechecking mutations.');
        }

        foreach ($manifest['mutations'] as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null)
                || !is_string($entry['source'] ?? null) || !is_string($entry['mutant'] ?? null)
                || !is_string($entry['source_hash'] ?? null) || !is_string($entry['mutant_hash'] ?? null)
                || !is_string($entry['result'] ?? null)
                || !in_array($entry['result'], ['tested', 'untested', 'uncovered', 'timeout'], true)
            ) {
                throw new RuntimeException('Unexpected or incomplete mutation result.');
            }

            $source = realpath($entry['source']);
            $mutant = realpath($entry['mutant']);
            if ($source === false || $mutant === false
                || !str_starts_with($source, $sourceRoot)
                || !str_starts_with($mutant, $mutantRoot . DIRECTORY_SEPARATOR)
                || !is_file($source) || !is_file($mutant)
            ) {
                throw new RuntimeException('Mutation source paths are missing or outside the expected directories.');
            }

            if (hash_file('sha256', $source) !== $entry['source_hash']
                || hash_file('sha256', $mutant) !== $entry['mutant_hash']
            ) {
                throw new RuntimeException('The source or generated mutation changed after the Pest run.');
            }

            if ($entry['result'] === 'tested') {
                ++$pestDetected;

                continue;
            }

            $result = runMutationSuite($junit, $source, $mutant);
            if ($result['status'] === 'passed' && $result['tests'] !== $baseline['tests']) {
                $result['status'] = 'unverified';
            }

            ++$replayed;
            if ($result['status'] === 'detected') {
                ++$replayedDetected;
            }

            $results[] = [
                'id' => $entry['id'],
                'source' => $source,
                'pest_result' => $entry['result'],
                ...$result,
            ];
            printf("%s %s %s (%d tests)\n", $entry['id'], basename($source), $result['status'], $result['tests']);
        }
    } finally {
        if (is_file($junit)) {
            unlink($junit);
        }
    }

    $total = $manifest['total'];
    // Unlike Pest's built-in MSI, this conservative supplemental figure does
    // not count timeouts as detections. It never removes mutations.
    $score = 100 * ($pestDetected + $replayedDetected) / $total;
    $report = [
        'total' => $total,
        'pest_detected' => $pestDetected,
        'replayed' => $replayed,
        'replayed_detected' => $replayedDetected,
        'rechecked_score' => $score,
        'results' => $results,
    ];

    if (file_put_contents($manifestPath . '.recheck.json', json_encode(
        $report,
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT,
    )) === false) {
        throw new RuntimeException('Cannot write the replay report.');
    }

    printf(
        "\nPest detected: %d; rechecked: %d; additional detections: %d; total: %d\nRechecked score: %.2f%% (threshold: 90%%)\n",
        $pestDetected,
        $replayed,
        $replayedDetected,
        $total,
        $score,
    );

    return $score >= 90.0 ? 0 : 1;
}

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php tools/recheck-mutations.php <manifest.json>\n");
    exit(2);
}

exit(recheckMutations($argv[1]));
