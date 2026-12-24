<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$failures = [];

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 * @return array{int, string}
 */
$run = static function (array $command, string $directory, array $environment = [], string $input = ''): array {
    $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $directory, $environment + getenv());
    if (! is_resource($process)) {
        throw new RuntimeException('Unable to start: ' . implode(' ', $command));
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
};
/** @param list<string> $command */
$must = static function (array $command, string $directory) use ($run): string {
    [$exit, $output] = $run($command, $directory);
    if ($exit !== 0) {
        throw new RuntimeException(implode(' ', $command) . " failed:\n" . $output);
    }

    return $output;
};
/** @param list<string> $paths */
$classify = static function (array $paths) use ($root, $run): string {
    $input = $paths === [] ? '' : implode("\n", $paths) . "\n";
    [$exit, $output] = $run(['bash', $root . '/tools/ci/runtime-portability-relevance.sh'], $root, [], $input);

    return $exit === 0 ? trim($output) : "exit $exit";
};

// 1. Classification of path lists.
$cases = [
    'no paths' => [[], 'true'],
    'documentation' => [['README.md', 'docs/decisions/DECISIONS_INDEX.md'], 'false'],
    'new nested document' => [['docs/new-directory/NEW_DOCUMENT.md'], 'false'],
    'schema scripts' => [['schema/mysql/001_slug_rc1.sql'], 'false'],
    'mixed change' => [['README.md', 'src/Canonicalization/ValueObject/Slug.php', 'schema/mysql/001_slug_rc1.sql'], 'true'],
];
$relevant = [
    'src/Canonicalization/ValueObject/Slug.php',
    'src/Lifecycle/Repository/Pdo/Operation/PdoOperationRepository.php',
    'src/Lifecycle/NewRuntimeFeature.php',
    'src/Lifecycle/Consumer/Enum/InputFormCanonicalityEnum.php',
    'src/Lifecycle/consumer/enum/InputFormCanonicalityEnum.php',
    'src/README.md',
    'tests/Support/NewRuntimeFixture.php',
    'tests/System/Concurrency/CrossScopeContentionSystemTest.php',
    'tests/Unit/Canonicalization/UnicodeNfcClosureTest.php',
    'tools/ci/run-gate.sh',
    'tools/ci/unrelated-release-artifact-new.sh',
    'schema/mysql/004_new.sql',
    'docs/new-script.php',
    'Docs/guide.md',
    'readme.md',
    'NEW_DOCUMENT.md',
    'examples/canonicalization.php',
    'composer.json',
    'phpunit.xml.dist',
    '.github/workflows/ci.yml',
    'new-directory/file',
    '"docs/\\330\\247.md"',
];
foreach ($relevant as $path) {
    $cases[$path] = [[$path], 'true'];
    $cases["$path with documentation"] = [['README.md', $path], 'true'];
}
foreach ($cases as $name => [$paths, $expected]) {
    $actual = $classify($paths);
    if ($actual !== $expected) {
        $failures[] = "$name: expected $expected, got $actual";
    }
}

$workspace = sys_get_temp_dir() . '/slug-portability-' . bin2hex(random_bytes(8));
if (! mkdir($workspace, 0700)) {
    throw new RuntimeException('Unable to create the temporary workspace.');
}
try {
    // 2. Committed changes: additions, deletions, and both sides of a rename.
    $history = $workspace . '/history';
    mkdir($history . '/tools/ci', 0700, true);
    foreach (['run-gate.sh', 'runtime-portability-relevance.sh'] as $script) {
        copy($root . '/tools/ci/' . $script, $history . '/tools/ci/' . $script);
    }
    foreach (['docs/a.md', 'src/A.php'] as $file) {
        mkdir(dirname($history . '/' . $file), 0700, true);
        file_put_contents($history . '/' . $file, str_repeat("content of $file\n", 20));
    }
    $git = ['git', '-c', 'user.name=test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null'];
    $must([...$git, 'init', '--quiet'], $history);
    $must([...$git, 'add', '--all'], $history);
    $must([...$git, 'commit', '--quiet', '-m', 'base'], $history);
    $base = trim($must(['git', 'rev-parse', 'HEAD'], $history));
    $changes = [
        'added document' => ['touch docs/b.md', 'false'],
        'added source' => ['touch src/B.php', 'true'],
        'deleted document' => ['rm docs/a.md', 'false'],
        'deleted source' => ['rm src/A.php', 'true'],
        'renamed document' => ['mv docs/a.md docs/c.md', 'false'],
        'source renamed to a document' => ['mv src/A.php docs/A.md', 'true'],
        'document renamed to a source' => ['mv docs/a.md src/a.php', 'true'],
    ];
    foreach ($changes as $name => [$command, $expected]) {
        $must(['git', 'reset', '--hard', '--quiet', $base], $history);
        $must(['bash', '-c', $command], $history);
        $must([...$git, 'add', '--all'], $history);
        $must([...$git, 'commit', '--quiet', '-m', $name], $history);
        [$exit, $output] = $run(['bash', 'tools/ci/run-gate.sh', 'runtime-portability-relevance', "$base...HEAD"], $history);
        if ($exit !== 0 || trim($output) !== $expected) {
            $failures[] = "$name: expected $expected, got exit $exit and " . trim($output);
        }
    }
    [$exit] = $run(['bash', 'tools/ci/run-gate.sh', 'runtime-portability-relevance', str_repeat('0', 40) . '...HEAD'], $history);
    if ($exit === 0) {
        $failures[] = 'an unknown base commit must fail the detector';
    }

    // 3. The actual script of the stable gate in the workflow.
    $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
    if (preg_match('/- name: Fail closed on every required upstream result\n        env:\n((?: {10}.+\n)+)        run: \|\n((?: {10}.*\n|\n)+)/', $workflow, $step) !== 1) {
        throw new RuntimeException('The stable gate step was not found in the workflow.');
    }
    preg_match_all('/^ {10}([A-Z0-9_]+):/m', $step[1], $names);
    $script = (string) preg_replace('/^ {10}/m', '', $step[2]);
    $gate = static function (array $values) use ($names, $script, $run, $root): bool {
        return $run(['bash', '-c', $script], $root, $values + array_fill_keys($names[1], 'success'))[0] === 0;
    };
    $results = ['success', 'failure', 'cancelled', 'abandoned', 'skipped', ''];
    $outputs = ['true', 'false', '', 'maybe', 'TRUE'];
    $gateCases = 0;
    foreach ($results as $detector) {
        foreach ($outputs as $output) {
            foreach ($results as $portability) {
                $expected = $detector === 'success' && in_array([$output, $portability], [['true', 'success'], ['false', 'skipped']], true);
                $values = ['PORTABILITY_RELEVANCE' => $detector, 'PORTABILITY_RELEVANT' => $output, 'RUNTIME_PORTABILITY' => $portability];
                $gateCases++;
                if ($gate($values) !== $expected) {
                    $failures[] = "gate: detector '$detector', output '$output', macOS '$portability' must " . ($expected ? 'pass' : 'fail');
                }
            }
        }
    }
    foreach (array_diff($names[1], ['PORTABILITY_RELEVANCE', 'PORTABILITY_RELEVANT', 'RUNTIME_PORTABILITY']) as $name) {
        $gateCases++;
        if ($gate(['PORTABILITY_RELEVANT' => 'false', 'RUNTIME_PORTABILITY' => 'skipped', $name => 'failure'])) {
            $failures[] = "gate: a skipped macOS job must not hide a failure of $name";
        }
    }

    // 4. Every stage of the check must pass in a tree without the files listed as irrelevant.
    $tree = $workspace . '/tree';
    mkdir($tree, 0700);
    $removed = 0;
    foreach (explode("\0", rtrim($must(['git', 'ls-files', '-z'], $root), "\0")) as $path) {
        if ($classify([$path]) === 'false') {
            $removed++;
            continue;
        }
        if (! is_file($root . '/' . $path)) {
            continue;
        }
        if (! is_dir(dirname($tree . '/' . $path))) {
            mkdir(dirname($tree . '/' . $path), 0700, true);
        }
        copy($root . '/' . $path, $tree . '/' . $path);
    }
    if ($removed === 0) {
        $failures[] = 'the tree must omit at least one file';
    }
    // Supporting evidence only: files that PHP loads during the focused tests and the example.
    $listing = $workspace . '/loaded';
    $prepend = $workspace . '/prepend.php';
    $code = '<?php register_shutdown_function(static function (): void { file_put_contents(%s, implode("\n", get_included_files()) . "\n", FILE_APPEND); });';
    file_put_contents($prepend, sprintf($code, var_export($listing, true)));
    [$exit, $output] = $run(['bash', 'tools/ci/run-gate.sh', 'runtime-portability'], $tree, ['SLUG_PORTABILITY_PREPEND' => $prepend]);
    if ($exit !== 0) {
        $failures[] = "the check fails without the files listed as irrelevant:\n" . $output;
    }
    $loaded = is_file($listing) ? (string) file_get_contents($listing) : '';
    foreach (['/src/Canonicalization/ValueObject/Slug.php', '/examples/canonicalization.php'] as $required) {
        if (! str_contains($loaded, $required . "\n")) {
            $failures[] = "the loaded file list does not contain $required";
        }
    }
} finally {
    $must(['rm', '-rf', '--', $workspace], $root);
}

if ($failures !== []) {
    fwrite(STDERR, "Runtime portability relevance regression failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
printf(
    "Runtime portability relevance regression passed (%d path cases, %d committed changes, %d gate cases, check passed without %d files).\n",
    count($cases),
    count($changes),
    $gateCases,
    $removed,
);
