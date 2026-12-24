<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

/** @param list<string> $paths */
$classify = static function (array $paths) use ($root): string {
    $process = proc_open(
        ['bash', $root . '/tools/ci/runtime-portability-relevance.sh'],
        [['pipe', 'r'], ['pipe', 'w'], STDERR],
        $pipes,
    );
    if (! is_resource($process)) {
        throw new RuntimeException('Unable to start the relevance script.');
    }
    fwrite($pipes[0], $paths === [] ? '' : implode("\n", $paths) . "\n");
    fclose($pipes[0]);
    $output = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('The relevance script failed.');
    }

    return $output;
};

$cases = [
    'no paths' => [[], 'true'],
    'documentation' => [['README.md', 'docs/decisions/DECISIONS_INDEX.md'], 'false'],
    'persistence' => [['src/Lifecycle/Repository/Pdo/Operation/PdoOperationRepository.php', 'schema/mysql/001_slug_rc1.sql', 'tests/System/Concurrency/CrossScopeContentionSystemTest.php'], 'false'],
    'canonicalization' => [['src/Canonicalization/ValueObject/Slug.php'], 'true'],
    'one relevant path among others' => [['README.md', 'src/Canonicalization/ValueObject/Slug.php', 'schema/mysql/001_slug_rc1.sql'], 'true'],
    'suffix generation' => [['src/Lifecycle/Service/Allocation/SuffixCandidateGenerator.php'], 'true'],
    'dependencies' => [['composer.json'], 'true'],
    'workflow' => [['.github/workflows/ci.yml'], 'true'],
    'test runner configuration' => [['phpunit.xml.dist'], 'true'],
    'unit test' => [['tests/Unit/Canonicalization/UnicodeNfcClosureTest.php'], 'true'],
    'other unit test and tooling' => [['tests/Unit/Persistence/Scope/PdoTransactionCoordinatorTest.php', 'tools/ci/run-integration.sh', 'src/Factory/SlugEngineFactory.php'], 'false'],
    'gate script' => [['tools/ci/run-gate.sh'], 'true'],
    'unknown path' => [['new-directory/file'], 'true'],
    'quoted path' => [['"src/Lifecycle/\\330\\247.php"'], 'true'],
];
$failures = [];
foreach ($cases as $name => [$paths, $expected]) {
    $actual = $classify($paths);
    if ($actual !== $expected) {
        $failures[] = "$name: expected $expected, got $actual";
    }
}

// The check must not load a repository file that the script treats as irrelevant.
$listing = tempnam(sys_get_temp_dir(), 'slug-portability-');
$prepend = tempnam(sys_get_temp_dir(), 'slug-portability-');
if ($listing === false || $prepend === false) {
    throw new RuntimeException('Unable to create temporary files.');
}
try {
    $code = '<?php register_shutdown_function(static function (): void { file_put_contents(%s, implode("\n", get_included_files()) . "\n", FILE_APPEND); });';
    file_put_contents($prepend, sprintf($code, var_export($listing, true)));
    $gate = proc_open(
        ['bash', $root . '/tools/ci/run-gate.sh', 'runtime-portability-checks'],
        [['pipe', 'r'], ['pipe', 'w'], STDERR],
        $pipes,
        $root,
        ['SLUG_PORTABILITY_PREPEND' => $prepend] + getenv(),
    );
    if (! is_resource($gate)) {
        throw new RuntimeException('Unable to start the portability checks.');
    }
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($gate) !== 0) {
        throw new RuntimeException("The portability checks failed:\n$output");
    }
    $loaded = [];
    foreach (explode("\n", trim((string) file_get_contents($listing))) as $file) {
        $path = str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : '';
        if ($path !== '' && ! str_starts_with($path, 'vendor/')) {
            $loaded[$path] = true;
        }
    }
} finally {
    unlink($listing);
    unlink($prepend);
}
foreach (['src/Canonicalization/ValueObject/Slug.php', 'examples/canonicalization.php'] as $required) {
    if (! isset($loaded[$required])) {
        $failures[] = "the loaded file list does not contain $required";
    }
}
foreach (array_keys($loaded) as $path) {
    if ($classify([$path]) !== 'true') {
        $failures[] = "the portability checks load $path, but the script treats it as irrelevant";
    }
}

if ($failures !== []) {
    fwrite(STDERR, "Runtime portability relevance regression failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
printf("Runtime portability relevance regression passed (%d cases, %d loaded files).\n", count($cases), count($loaded));
