<?php

declare(strict_types=1);

$infectionWorker = getenv('TEST_TOKEN');
if (false !== getenv('INFECTION') && false !== $infectionWorker && '' !== $infectionWorker) {
    $baseDatabase = getenv('INFECTION_BASE_DB_NAME') ?: (getenv('DB_NAME') ?: 'mautictest');
    $workerDatabase = $baseDatabase.'_'.$infectionWorker;
    putenv('INFECTION_BASE_DB_NAME='.$baseDatabase);
    putenv('DB_NAME='.$workerDatabase);
    $_ENV['INFECTION_BASE_DB_NAME']    = $baseDatabase;
    $_SERVER['INFECTION_BASE_DB_NAME'] = $baseDatabase;
    $_ENV['DB_NAME']                   = $workerDatabase;
    $_SERVER['DB_NAME']                = $workerDatabase;
}

require __DIR__.'/../../../vendor/autoload.php';
