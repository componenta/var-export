<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Unit;

use Componenta\VarExport\Tests\Support\MutationInventory;
use Componenta\VarExport\Tests\Support\MutationReplayEvidence;
use RuntimeException;

it('accepts a complete clean report regardless of the order of its test cases', function (): void {
    $baseline = MutationReplayEvidence::read(<<<'XML'
<testsuites><testsuite tests="3" failures="0" errors="0" skipped="1">
    <testcase class="FirstTest" name="one"/>
    <testcase class="SecondTest" name="two"/>
    <testcase class="SecondTest" name="optional"><skipped/></testcase>
</testsuite></testsuites>
XML);
    $reordered = MutationReplayEvidence::read(<<<'XML'
<testsuites><testsuite tests="3" failures="0" errors="0" skipped="1">
    <testcase class="SecondTest" name="optional"><skipped/></testcase>
    <testcase class="SecondTest" name="two"/>
    <testcase class="FirstTest" name="one"/>
</testsuite></testsuites>
XML);

    expect($baseline)->toBe([
        'FirstTest::one' => 'passed',
        'SecondTest::optional' => 'skipped',
        'SecondTest::two' => 'passed',
    ])->and(MutationReplayEvidence::classify(0, $baseline))->toBe('passed')
        ->and(MutationReplayEvidence::classify(0, $reordered, $baseline))->toBe('passed');
});

it('counts only a failure of a previously passing test as a confirmed detection', function (
    int $exitCode,
    string $report,
    string $expected,
): void {
    $baseline = MutationReplayEvidence::read(
        '<testsuites><testsuite tests="3" failures="0" errors="0" skipped="1"><testcase class="Example" name="one"/>'
        . '<testcase class="Example" name="two"/><testcase class="Example" name="optional"><skipped/></testcase>'
        . '</testsuite></testsuites>',
    );
    // Each fixture supplies complete executed-case totals, as PHPUnit does
    // after bail. Outcome classification is independent of counter parsing.
    $cases = MutationReplayEvidence::read(sprintf(
        '<testsuites><testsuite tests="%d" failures="%d" errors="%d" skipped="%d">%s</testsuite></testsuites>',
        substr_count($report, '<testcase '),
        substr_count($report, '<failure'),
        substr_count($report, '<error'),
        substr_count($report, '<skipped'),
        $report,
    ));

    expect($baseline)->not->toBeNull()
        ->and(MutationReplayEvidence::classify($exitCode, $cases, $baseline))->toBe($expected);
})->with([
    'known failed test with bail' => [1, '<testcase class="Example" name="one"><failure/></testcase>', 'detected'],
    'known errored test with bail' => [2, '<testcase class="Example" name="two"><error/></testcase>', 'detected'],
    'unknown failed test' => [1, '<testcase class="Other" name="one"><failure/></testcase>', 'unverified'],
    'previously skipped test fails' => [1, '<testcase class="Example" name="optional"><failure/></testcase>', 'unverified'],
    'passing test is now skipped' => [0, '<testcase class="Example" name="one"><skipped/></testcase>', 'unverified'],
    'process fails without failed tests' => [1, '<testcase class="Example" name="one"/>', 'unverified'],
    'process crashes' => [139, '<testcase class="Example" name="one"><failure/></testcase>', 'unverified'],
    'success despite failure' => [0, '<testcase class="Example" name="one"><failure/></testcase>', 'unverified'],
    'partial passing suite' => [0, '<testcase class="Example" name="one"/>', 'unverified'],
    'same count but different identities' => [
        0,
        '<testcase class="Example" name="one"/><testcase class="Example" name="other"/>'
        . '<testcase class="Example" name="optional"><skipped/></testcase>',
        'unverified',
    ],
]);

it('rejects malformed, duplicate or incomplete report entries', function (string $xml): void {
    expect(MutationReplayEvidence::read($xml))->toBeNull();
})->with([
    'empty' => [''],
    'truncated' => ['<testsuites><testsuite>'],
    'no cases' => ['<testsuites/>'],
    'unexpected root' => ['<anything><testcase class="A" name="one"/></anything>'],
    'doctype' => ['<!DOCTYPE testsuites><testsuites><testcase class="A" name="one"/></testsuites>'],
    'case outside suite' => ['<testsuites><testcase class="A" name="one"/></testsuites>'],
    'missing class' => ['<testsuites><testsuite tests="1" failures="0" errors="0" skipped="0"><testcase name="one"/></testsuite></testsuites>'],
    'duplicate' => ['<testsuites><testsuite tests="2" failures="0" errors="0" skipped="0"><testcase class="A" name="one"/><testcase class="A" name="one"/></testsuite></testsuites>'],
    'conflicting outcomes' => ['<testsuites><testsuite tests="1" failures="1" errors="0" skipped="1"><testcase class="A" name="one"><failure/><skipped/></testcase></testsuite></testsuites>'],
]);

it('does not accept a failed or entirely skipped baseline', function (): void {
    expect(MutationReplayEvidence::classify(1, ['Example::one' => 'failure']))->toBe('unverified')
        ->and(MutationReplayEvidence::classify(0, ['Example::one' => 'error']))->toBe('unverified')
        ->and(MutationReplayEvidence::classify(0, ['Example::one' => 'skipped']))->toBe('unverified');
});

/** @return array<string, string> */
function mutationInventoryEntry(string $id, string $result): array
{
    return [
        'id' => $id,
        'source' => '/repo/src/Example.php',
        'mutant' => '/repo/vendor/generated/' . $id,
        'source_hash' => str_repeat('a', 64),
        'mutant_hash' => str_repeat('b', 64),
        'result' => $result,
    ];
}

it('retains every original result in a valid inventory', function (): void {
    $entries = [
        mutationInventoryEntry('a', 'tested'),
        mutationInventoryEntry('b', 'untested'),
        mutationInventoryEntry('c', 'uncovered'),
        mutationInventoryEntry('d', 'timeout'),
    ];
    $manifest = ['environment_hash' => str_repeat('c', 64), 'total' => 4, 'mutations' => $entries];

    expect(MutationInventory::parse(json_encode($manifest, JSON_THROW_ON_ERROR)))->toBe($manifest);
});

it('rejects duplicate mutation identifiers instead of counting them twice', function (): void {
    $manifest = [
        'environment_hash' => str_repeat('c', 64),
        'total' => 2,
        'mutations' => [
            mutationInventoryEntry('duplicate', 'tested'),
            mutationInventoryEntry('duplicate', 'untested'),
        ],
    ];

    expect(fn (): array => MutationInventory::parse(json_encode($manifest, JSON_THROW_ON_ERROR)))
        ->toThrow(RuntimeException::class, 'Duplicate mutation identifier');
});

it('rejects an incomplete inventory even when its reported score is high', function (): void {
    $manifest = [
        'environment_hash' => str_repeat('c', 64),
        'total' => 2,
        'pest_score' => 100.0,
        'mutations' => [mutationInventoryEntry('only', 'tested')],
    ];

    expect(fn (): array => MutationInventory::parse(json_encode($manifest, JSON_THROW_ON_ERROR)))
        ->toThrow(RuntimeException::class, 'Invalid or incomplete mutation inventory');
});

it('rejects an invalid mutation status or file hash', function (string $field, string $value): void {
    $entry = mutationInventoryEntry('one', 'untested');
    $entry[$field] = $value;

    expect(fn (): array => MutationInventory::parse(json_encode([
        'environment_hash' => str_repeat('c', 64),
        'total' => 1,
        'mutations' => [$entry],
    ], JSON_THROW_ON_ERROR)))->toThrow(RuntimeException::class, 'Unexpected or incomplete mutation result');
})->with([
    ['result', 'none'],
    ['source_hash', 'invalid'],
    ['mutant_hash', str_repeat('z', 64)],
    ['source', ''],
    ['id', ''],
]);


it('identifies the exact failing test cases without treating skipped or passed tests as detections', function (): void {
    expect(MutationReplayEvidence::failedTests([
        'Example::one' => 'passed',
        'Example::two' => 'failure',
        'Example::three' => 'skipped',
        'Example::four' => 'error',
    ]))->toBe(['Example::two', 'Example::four'])
        ->and(MutationReplayEvidence::failedTests(null))->toBe([]);
});

it('rejects an identical source replacement when mutation instrumentation alone changes the test outcome', function (): void {
    $baseline = ['Example::one' => 'passed', 'Example::two' => 'passed'];
    $control = ['Example::one' => 'failure'];
    $status = MutationReplayEvidence::classify(1, $control, $baseline);

    expect($status)->toBe('detected')
        ->and(fn () => MutationReplayEvidence::assertIdentityControl('/repo/src/Example.php', $status, $control))
        ->toThrow(RuntimeException::class, 'failed tests: Example::one');

    MutationReplayEvidence::assertIdentityControl(
        '/repo/src/Example.php',
        MutationReplayEvidence::classify(0, $baseline, $baseline),
        $baseline,
    );
});

it('rejects identity controls without complete passing evidence', function (): void {
    foreach (['timeout', 'unverified'] as $status) {
        expect(fn () => MutationReplayEvidence::assertIdentityControl('/repo/src/Example.php', $status, null))
            ->toThrow(RuntimeException::class, 'Mutation instrumentation changed an identical source replacement');
    }
});

it('rejects old inventories and invalid environment hashes', function (?string $hash): void {
    $manifest = ['total' => 1, 'mutations' => [mutationInventoryEntry('one', 'tested')]];
    if ($hash !== null) {
        $manifest['environment_hash'] = $hash;
    }

    expect(fn (): array => MutationInventory::parse(json_encode($manifest, JSON_THROW_ON_ERROR)))
        ->toThrow(RuntimeException::class, 'Invalid or incomplete mutation inventory');
})->with([null, '', str_repeat('z', 64), str_repeat('a', 63)]);

it('validates the actual executed counts in nested JUnit suites', function (): void {
    $report = <<<'XML'
<testsuites>
  <testsuite tests="3" failures="1" errors="0" skipped="1">
    <testsuite tests="1" failures="0" errors="0" skipped="0">
      <testcase class="FirstTest" name="pass"/>
    </testsuite>
    <testsuite tests="2" failures="1" errors="0" skipped="1">
      <testcase class="SecondTest" name="failure"><failure/></testcase>
      <testcase class="SecondTest" name="optional"><skipped/></testcase>
    </testsuite>
  </testsuite>
</testsuites>
XML;

    expect(MutationReplayEvidence::read($report))->toBe([
        'FirstTest::pass' => 'passed',
        'SecondTest::failure' => 'failure',
        'SecondTest::optional' => 'skipped',
    ])->and(MutationReplayEvidence::read(str_replace('tests="3"', 'tests="4"', $report)))->toBeNull()
        ->and(MutationReplayEvidence::read(str_replace('tests="2"', 'tests="1"', $report)))->toBeNull()
        ->and(MutationReplayEvidence::read(str_replace('failures="1"', 'failures="0"', $report)))->toBeNull()
        ->and(MutationReplayEvidence::read(str_replace('errors="0"', 'errors="1"', $report)))->toBeNull()
        ->and(MutationReplayEvidence::read(str_replace('skipped="1"', 'skipped="0"', $report)))->toBeNull()
        ->and(MutationReplayEvidence::read(str_replace(' errors="0"', '', $report)))->toBeNull()
        ->and(MutationReplayEvidence::read(str_replace('<testsuites>', '<testsuites tests="2">', $report)))->toBeNull();
});

it('does not accept a report claiming an absent failed test as evidence', function (): void {
    $report = '<testsuites><testsuite tests="2" failures="1" errors="0" skipped="0">'
        . '<testcase class="Example" name="one"><failure/></testcase></testsuite></testsuites>';

    expect(MutationReplayEvidence::read($report))->toBeNull()
        ->and(MutationReplayEvidence::classify(1, MutationReplayEvidence::read($report), [
            'Example::one' => 'passed',
            'Example::two' => 'passed',
        ]))->toBe('unverified');
});
