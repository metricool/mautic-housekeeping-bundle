<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

$composer = __DIR__.'/../../../vendor/composer';
$psr4     = require $composer.'/autoload_psr4.php';
$classMap = require $composer.'/autoload_classmap.php';
if (!is_array($psr4) || !is_array($classMap)) {
    throw new RuntimeException('Composer\'s class maps were not found in the Mautic install.');
}

$loader = new ClassLoader();
foreach ($psr4 as $prefix => $paths) {
    if (is_string($prefix) && is_array($paths)) {
        $loader->setPsr4($prefix, array_values(array_filter($paths, 'is_string')));
    }
}
$classPaths = [];
foreach ($classMap as $class => $path) {
    if (is_string($class) && is_string($path)) {
        $classPaths[$class] = $path;
    }
}
$loader->addClassMap($classPaths);
$loader->addPsr4('MauticPlugin\\HousekeepingBundle\\', dirname(__DIR__).'/', true);
$loader->register(false);
