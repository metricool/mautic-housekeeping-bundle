<?php

declare(strict_types=1);

$paths ??= [];
$infectionWorker = getenv('TEST_TOKEN');
if (false !== getenv('INFECTION') && false !== $infectionWorker && '' !== $infectionWorker) {
    $paths['local_config'] = '%kernel.project_dir%/config/local_'.$infectionWorker.'.php';
}
