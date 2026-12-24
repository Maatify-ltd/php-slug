<?php

declare(strict_types=1);

// Verifies the interpreter that runs a package-qualifying lane (CI Workflow Standard §7.1).
// The recorded patch identifies the tested interpreter. It is not a security condition.
$supportedMinors = ['8.4', '8.5', '8.6'];
$expectedMinor = $argv[1] ?? '';
$actualMinor = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

printf("PHP_VERSION=%s PHP_VERSION_ID=%d\n", PHP_VERSION, PHP_VERSION_ID);
// Diagnostic evidence of runtime diversity between lanes (DEC-023), not a support condition.
printf(
    "INTL_ICU_VERSION=%s UNICODE_VERSION=%s\n",
    defined('INTL_ICU_VERSION') ? INTL_ICU_VERSION : 'UNAVAILABLE',
    class_exists(IntlChar::class) ? implode('.', IntlChar::getUnicodeVersion()) : 'UNAVAILABLE',
);

if (! in_array($expectedMinor, $supportedMinors, true)) {
    fwrite(STDERR, 'Specify a supported PHP minor: ' . implode(', ', $supportedMinors) . ".\n");
    exit(1);
}

if ($actualMinor !== $expectedMinor || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', PHP_VERSION) !== 1) {
    fwrite(STDERR, "Expected a Stable PHP $expectedMinor patch.\n");
    exit(1);
}

printf("PHP %s Stable interpreter verification passed.\n", $expectedMinor);
