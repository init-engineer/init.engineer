<?php

use App\Helpers\PhpVersion;

// Composer's generated autoloader checks only the lowest PHP version.
// Check the full branch constraints before starting the web or queue process.
require __DIR__.'/../vendor/autoload.php';

$manifest = json_decode(file_get_contents(__DIR__.'/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
$constraint = $manifest['require']['php'];

if (!PhpVersion::satisfies(PHP_VERSION, $constraint)) {
    fwrite(STDERR, sprintf("PHP %s does not satisfy %s.\n", PHP_VERSION, $constraint));
    exit(1);
}
