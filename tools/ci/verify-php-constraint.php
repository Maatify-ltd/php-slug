<?php

declare(strict_types=1);

use Composer\Semver\Semver;

$root = dirname(__DIR__, 2);
$autoload = $root . '/vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "Install development dependencies before verifying PHP constraint boundaries.\n");
    exit(1);
}
require $autoload;

$manifestPath = $argv[1] ?? $root . '/composer.json';
$contents = file_get_contents($manifestPath);
if ($contents === false) {
    fwrite(STDERR, "Unable to read the Composer manifest.\n");
    exit(1);
}

$manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
$constraint = $manifest['require']['php'] ?? null;
if (! is_string($constraint) || $constraint === '') {
    fwrite(STDERR, "The Composer manifest must declare require.php.\n");
    exit(1);
}

// These are Composer-only probes of the technical range. 8.7.0 stands for a
// hypothetical forward minor in the range.
$expectations = [
    '8.3.99' => false,
    '8.4.0' => true,
    '8.4.1' => true,
    '8.5.0' => true,
    '8.6.0' => true,
    '8.7.0' => true,
    '9.0.0' => false,
];
$passed = true;

foreach ($expectations as $version => $expected) {
    $allowed = Semver::satisfies($version, $constraint);
    $matches = $allowed === $expected;
    printf("PHP %s: %s (expected %s) %s\n", $version, $allowed ? 'accepted' : 'rejected', $expected ? 'accepted' : 'rejected', $matches ? 'PASS' : 'FAIL');
    $passed = $passed && $matches;
}

if (($manifest['config']['platform']['php'] ?? null) !== '8.4.0') {
    fwrite(STDERR, "config.platform.php must match the lowest admitted version (8.4.0).\n");
    $passed = false;
}

exit($passed ? 0 : 1);
