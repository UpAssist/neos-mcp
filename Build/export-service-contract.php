<?php

declare(strict_types=1);

/**
 * Writes Tests/Fixtures/service-contract.json from the services of the Neos line this package is installed in.
 *
 * Run it with plain PHP from a dev install that has this package (it only needs the Composer autoloader, no Flow boot):
 *
 *   cd /Volumes/Projects/_tools/neos8-dev
 *   php Packages/Application/UpAssist.Neos.Mcp/Build/export-service-contract.php
 *
 * The autoloader is found in Packages/Libraries/autoload.php above the package; pass another path as the first
 * argument to override. The method list lives in Build/ServiceContract.php.
 */

$package = dirname(__DIR__);
$autoload = $argv[1] ?? null;
if ($autoload === null) {
    // The install root is the working directory, or three levels above the script when it was called through the
    // package's path in the install (<install>/Packages/Application/<package>/Build/..., the package may be a symlink).
    $called = ($_SERVER['SCRIPT_FILENAME'] ?? '') !== '' && $_SERVER['SCRIPT_FILENAME'][0] === '/' ? $_SERVER['SCRIPT_FILENAME'] : getcwd() . '/' . ($_SERVER['SCRIPT_FILENAME'] ?? '');
    $candidates = [
        getcwd() . '/Packages/Libraries/autoload.php',
        dirname($called, 5) . '/Packages/Libraries/autoload.php',
    ];
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            $autoload = $candidate;
            break;
        }
    }
}
if ($autoload === null || !is_file($autoload)) {
    fwrite(STDERR, "Composer autoloader not found; pass its path as the first argument.\n");
    exit(1);
}
require $autoload;
require __DIR__ . '/ServiceContract.php';

$target = $package . '/Tests/Fixtures/service-contract.json';
file_put_contents($target, \UpAssist\Neos\Mcp\Build\ServiceContract::toJson());
fwrite(STDOUT, "Wrote $target\n");
