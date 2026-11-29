<?php

declare(strict_types=1);

use Pest\Mutate\Support\StreamWrapper;

// Pest initializes the mutation stream wrapper in its own process only.
// A raw PHP subprocess needs the same source replacement before autoloading
// any code under test. Leave normal, unmutated subprocesses untouched.
$source = getenv('PEST_MUTATION_TESTING');
$mutation = getenv('PEST_MUTATION_FILE');

if ($source === false && $mutation === false) {
    return;
}

if ($source === false || $source === '' || $mutation === false || $mutation === '') {
    throw new RuntimeException('Incomplete subprocess mutation configuration.');
}

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
StreamWrapper::start($source, $mutation);
