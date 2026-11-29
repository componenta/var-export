<?php

declare(strict_types=1);

use Componenta\VarExport\Tests\Support\MutationEnvironment;
use Componenta\VarExport\Tests\Support\MutationManifest;
use Pest\Mutate\Event\Facade;

require_once __DIR__ . '/Fixture/ClosureFixtures.php';
require_once __DIR__ . '/Support/functions.php';

$mutationManifest = getenv('COMPONENTA_MUTATION_MANIFEST');
if ($mutationManifest !== false && $mutationManifest !== '' && getenv('PEST_MUTATION_TESTING') === false) {
    Facade::instance()->registerSubscriber(new MutationManifest(
        $mutationManifest,
        MutationEnvironment::fingerprint(dirname(__DIR__)),
    ));
}
