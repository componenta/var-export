<?php

declare(strict_types=1);

namespace Componenta\VarExport\Tests\Support;

use Pest\Mutate\Event\Events\TestSuite\FinishMutationSuite;
use Pest\Mutate\Event\Events\TestSuite\FinishMutationSuiteSubscriber;
use RuntimeException;

/** @internal Development-only adapter for Pest's generated mutation inventory. */
final readonly class MutationManifest implements FinishMutationSuiteSubscriber
{
    public function __construct(
        private string $path,
        private string $environmentHash,
    ) {
    }

    public function notify(FinishMutationSuite $event): void
    {
        MutationEnvironment::assertMatches($this->environmentHash, dirname(__DIR__, 2));
        $repository = $event->mutationSuite->repository;
        $entries = [];
        foreach ($repository->all() as $collection) {
            foreach ($collection->tests() as $test) {
                $mutation = $test->mutation;
                $source = $mutation->file->getRealPath();
                $mutant = realpath($mutation->modifiedSourcePath);
                if ($source === false || $mutant === false) {
                    throw new RuntimeException('A generated mutation file is unavailable.');
                }

                $sourceHash = hash_file('sha256', $source);
                $mutantHash = hash_file('sha256', $mutant);
                if ($sourceHash === false || $mutantHash === false) {
                    throw new RuntimeException('Cannot verify the generated mutation files.');
                }

                $entries[] = [
                    'id' => $mutation->id,
                    'source' => $source,
                    'mutant' => $mutant,
                    'source_hash' => $sourceHash,
                    'mutant_hash' => $mutantHash,
                    'mutator' => $mutation->mutator,
                    'line' => $mutation->startLine,
                    'result' => $test->result()->value,
                ];
            }
        }

        if ($entries === [] || count($entries) !== $repository->total()) {
            throw new RuntimeException('Pest did not supply a complete mutation inventory.');
        }

        if (file_put_contents($this->path, json_encode([
            'environment_hash' => $this->environmentHash,
            'total' => $repository->total(),
            'pest_score' => $repository->score(),
            'mutations' => $entries,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) === false) {
            throw new RuntimeException('Cannot write the mutation inventory.');
        }
    }
}
