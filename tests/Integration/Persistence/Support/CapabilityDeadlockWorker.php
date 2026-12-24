<?php

declare(strict_types=1);

/**
 * Closes a lock cycle with a write probe. Its own inserts make it the heavier transaction,
 * so InnoDB chooses the probing transaction as the deadlock victim.
 */

require dirname(__DIR__, 4) . '/vendor/autoload.php';

$host = ($argv[1] ?? '') === 'host';
$select = static function (PDO $pdo, string $sql): array {
    $statement = $pdo->query($sql);
    if ($statement === false) {
        exit(2);
    }

    return $statement->fetchAll(PDO::FETCH_COLUMN);
};
$connect = static function (): PDO {
    $pdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            (string) getenv('SLUG_TEST_DB_HOST'),
            (int) getenv('SLUG_TEST_DB_PORT'),
            (string) getenv('SLUG_TEST_DB_NAME'),
        ),
        (string) getenv('SLUG_TEST_DB_USER'),
        (string) getenv('SLUG_TEST_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
    );
    $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_bin');
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');

    return $pdo;
};
$pdo = $connect();
$observer = $connect();
$observer->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED');

$pdo->beginTransaction();
$ballast = '(' . implode('), (', range(1000, 1999)) . ')';
$pdo->exec("INSERT INTO capability_deadlock_ballast (id) VALUES $ballast");
// The Host probe waits for the projection marker. The package probe waits to insert a Binding.
$held = $host
    ? "SELECT id FROM maa_slug_registry_lock_keys WHERE scope_id = 0 AND scope_end = 0 AND binding_partition = 0 AND key_kind = 2 AND slug = '' FOR UPDATE"
    : 'SELECT id FROM maa_slug_bindings FORCE INDEX (PRIMARY) FOR UPDATE';
$select($pdo, $held);
echo "READY\n";
fflush(STDOUT);

// Request the row that the probing transaction wrote, once it exists.
$written = $host
    ? 'SELECT id FROM capability_deadlock_ballast WHERE id = 1'
    : "SELECT id FROM maa_slug_scopes WHERE LEFT(namespace, 6) = '__cap_'";
for ($attempt = 0; $attempt < 400 && $select($observer, $written) === []; $attempt++) {
    usleep(10_000);
}
usleep(400_000);
$select($pdo, $written . ' FOR UPDATE');
$pdo->rollBack();
echo "DONE\n";
