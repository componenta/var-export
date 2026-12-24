<?php

declare(strict_types=1);

use Componenta\VarExport\Tests\Support\MutationEnvironment;
use Componenta\VarExport\Tests\Support\MutationInventory;
use Componenta\VarExport\Tests\Support\MutationReplayEvidence;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Execute the unfiltered suite in a fresh PHP process. A nonzero exit alone
 * is not sufficient evidence: require a reported failed or errored test.
 *
 * @param array<string, 'passed'|'failure'|'error'|'skipped'>|null $baseline
 * @return array{
 *     status: 'passed'|'detected'|'timeout'|'unverified',
 *     tests: int,
 *     cases: array<string, 'passed'|'failure'|'error'|'skipped'>|null
 * }
 */
function runMutationSuite(
    string $junit,
    ?string $source = null,
    ?string $mutant = null,
    ?array $baseline = null,
): array {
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
        return ['status' => 'timeout', 'tests' => 0, 'cases' => null];
    }

    $xml = is_file($junit) ? file_get_contents($junit) : false;
    $cases = $xml === false ? null : MutationReplayEvidence::read($xml);

    return [
        'status' => MutationReplayEvidence::classify($status, $cases, $baseline),
        'tests' => $cases === null ? 0 : count($cases),
        'cases' => $cases,
    ];
}

function recheckMutations(string $manifestPath): int
{
    $reportPath = $manifestPath . '.recheck.json';
    if (is_file($reportPath) && !unlink($reportPath)) {
        throw new RuntimeException('Cannot remove the previous replay report.');
    }

    $contents = file_get_contents($manifestPath);
    if ($contents === false) {
        throw new RuntimeException('Cannot read the mutation inventory. Run Pest with COMPONENTA_MUTATION_MANIFEST first.');
    }

    $manifest = MutationInventory::parse($contents);

    $root = dirname(__DIR__);
    MutationEnvironment::assertMatches($manifest['environment_hash'], $root);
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
    $controls = [];

    try {
        $baseline = runMutationSuite($junit);
        if ($baseline['status'] !== 'passed' || $baseline['cases'] === null) {
            throw new RuntimeException('The unmutated full test suite must pass before rechecking mutations.');
        }

        foreach ($manifest['mutations'] as $entry) {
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

            // A clean ordinary run is insufficient: the mutation stream
            // wrapper can itself change warning locations or filesystem
            // behavior. Validate an identical-byte replacement for each
            // distinct source before trusting detections from that file.
            if (!isset($controls[$source])) {
                $identity = tempnam($mutantRoot, 'componenta-identity-');
                if ($identity === false) {
                    throw new RuntimeException('Cannot allocate an identity mutation.');
                }

                try {
                    if (!copy($source, $identity) || hash_file('sha256', $identity) !== $entry['source_hash']) {
                        throw new RuntimeException('Cannot create an identical source replacement.');
                    }
                    $control = runMutationSuite($junit, $source, $identity, $baseline['cases']);
                    MutationReplayEvidence::assertIdentityControl($source, $control['status'], $control['cases']);
                    $controls[$source] = true;
                    printf("Identity control: %s passed (%d tests)\n", basename($source), $control['tests']);
                } finally {
                    unlink($identity);
                }
            }

            if ($entry['result'] === 'tested') {
                ++$pestDetected;

                continue;
            }

            $result = runMutationSuite($junit, $source, $mutant, $baseline['cases']);

            ++$replayed;
            if ($result['status'] === 'detected') {
                ++$replayedDetected;
            }

            $results[] = [
                'id' => $entry['id'],
                'source' => $source,
                'pest_result' => $entry['result'],
                'status' => $result['status'],
                'tests' => $result['tests'],
                'failed_tests' => MutationReplayEvidence::failedTests($result['cases']),
            ];
            printf("%s %s %s (%d tests)\n", $entry['id'], basename($source), $result['status'], $result['tests']);
            if ($result['status'] === 'detected') {
                printf("  Detection evidence: %s\n", implode(', ', MutationReplayEvidence::failedTests($result['cases'])));
            }
        }
    } finally {
        if (is_file($junit)) {
            unlink($junit);
        }
    }

    MutationEnvironment::assertMatches($manifest['environment_hash'], $root);
    $total = $manifest['total'];
    // Unlike Pest's built-in MSI, this conservative supplemental figure does
    // not count timeouts as detections. It never removes mutations.
    $score = 100 * ($pestDetected + $replayedDetected) / $total;
    $report = [
        'environment_hash' => $manifest['environment_hash'],
        'total' => $total,
        'pest_detected' => $pestDetected,
        'identity_controls' => array_keys($controls),
        'replayed' => $replayed,
        'replayed_detected' => $replayedDetected,
        'rechecked_score' => $score,
        'results' => $results,
    ];

    if (file_put_contents($reportPath, json_encode(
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

if (!isset($argv) || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php tools/recheck-mutations.php <manifest.json>\n");
    exit(2);
}

exit(recheckMutations($argv[1]));
