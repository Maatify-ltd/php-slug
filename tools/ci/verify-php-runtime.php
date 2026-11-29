<?php

declare(strict_types=1);

// Floors are bound to the pinned Composer Package Standard §15.1.1. A supported
// minor mapped to null has no canonical floor; its Stable patch is still verified,
// and its official security evidence is recorded with release qualification.
$floors = ['8.4' => 80427, '8.5' => 80512, '8.6' => null];
$expectedMinor = $argv[1] ?? '';
$actualMinor = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

printf("PHP_VERSION=%s PHP_VERSION_ID=%d\n", PHP_VERSION, PHP_VERSION_ID);

if (! array_key_exists($expectedMinor, $floors)) {
    fwrite(STDERR, 'Specify a supported PHP minor: ' . implode(', ', array_keys($floors)) . ".\n");
    exit(1);
}

if ($actualMinor !== $expectedMinor || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', PHP_VERSION) !== 1) {
    fwrite(STDERR, "Expected a Stable PHP $expectedMinor patch.\n");
    exit(1);
}

if ($floors[$expectedMinor] === null) {
    printf("PHP %s has no canonical security patch floor; the Stable patch %s was verified.\n", $expectedMinor, PHP_VERSION);
    exit(0);
}

if (PHP_VERSION_ID < $floors[$expectedMinor]) {
    fwrite(STDERR, "PHP $expectedMinor is below its required security patch floor ({$floors[$expectedMinor]}).\n");
    exit(1);
}

printf("PHP %s security patch floor verification passed.\n", $expectedMinor);
