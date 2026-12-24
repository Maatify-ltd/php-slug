<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Repository\Pdo\Support;

use PDO;
use PDOException;
use PDOStatement;
use Maatify\Slug\Canonicalization\Exception\SlugRuntimeCompatibilityException;
use Maatify\Slug\Lifecycle\Exception\SlugUnsupportedDriverException;
use Maatify\Slug\Lifecycle\Exception\SlugPersistenceInvariantException;
use Maatify\Slug\Lifecycle\Exception\SlugTransactionParticipationException;
use Maatify\Slug\Lifecycle\Repository\CapabilityGuardInterface;
use Maatify\Slug\Lifecycle\Repository\Pdo\Schema\PdoSchemaVerifier;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoRowHydrator;
use Throwable;

/** Validates PDO driver, connection, and installed-schema capabilities. */
final class PdoCapabilityGuard implements CapabilityGuardInterface
{
    private ?string $verifiedDatabase = null;
    private bool $mutationCapabilitiesVerified = false;
    private bool $hostMutationVerified = false;
    private bool $snapshotIsolationAvailable = true;

    /** Stores the injected PDO connection without creating hidden connections. */
    public function __construct(private PDO $pdo) {}

    /**
     * Verifies connection capabilities that do not require the package schema.
     *
     * This method performs no DDL and does not mutate package tables. Runtime
     * callers must use assertMutationSupported() before package writes.
     */
    public function assertSupported(): void
    {
        $this->assertDriverAndConnectionAttributes();
        $this->assertTransactionAndSavepointCapabilities();
        $this->assertExactStringSemantics();
        $this->assertDatetimePrecision();
    }

    /** Verifies installed-schema metadata using only non-locking reads. */
    public function assertInstalledSchemaSupported(): void
    {
        $this->assertInstalledSchema(forMutation: false);
    }

    /** Verifies write capabilities without committing or rolling back the Host transaction. */
    public function assertMutationSupported(): void
    {
        $this->assertInstalledSchema(forMutation: true);
    }

    /** Keeps separate read and write verification for the database currently selected on the Host connection. */
    private function assertInstalledSchema(bool $forMutation): void
    {
        $database = $this->assertDriverAndConnectionAttributes();
        if ($this->verifiedDatabase !== $database) {
            $this->verifiedDatabase = null;
            $this->mutationCapabilitiesVerified = false;
            $this->hostMutationVerified = false;
        }
        if ($database === null) {
            throw new SlugRuntimeCompatibilityException('The Host PDO session must select a database.');
        }
        if ($this->verifiedDatabase === null) {
            $this->assertExactStringSemantics();
            $this->assertDatetimePrecision();
            $this->assertPackageTables();
            try {
                (new PdoSchemaVerifier($this->pdo))->assertRegistryLockProjection();
            } catch (Throwable $throwable) {
                if ($throwable instanceof PDOException && self::isTransactionFailure($throwable)) {
                    throw $throwable;
                }
                throw new SlugRuntimeCompatibilityException('The Registry lock projection is unavailable or incompatible.', 0, $throwable);
            }
            $this->verifiedDatabase = $database;
        }
        if ($forMutation) {
            $this->assertCurrentLockingReads();
            $this->assertForeignKeyChecksEnabled();
            $hostTransaction = $this->pdo->inTransaction();
            if (! $this->mutationCapabilitiesVerified && ! ($hostTransaction && $this->hostMutationVerified)) {
                try {
                    (new PdoSchemaVerifier($this->pdo))->assertMutationStructure();
                } catch (SlugPersistenceInvariantException $exception) {
                    throw new SlugRuntimeCompatibilityException('The installed Slug write schema is incompatible.', 0, $exception);
                }
                $this->assertTransactionAndSavepointCapabilities();
                if ($hostTransaction) {
                    $this->probeDuplicateRejection();
                    $this->hostMutationVerified = true;
                } else {
                    $this->probeInstalledSchemaCapabilities();
                    $this->mutationCapabilitiesVerified = true;
                }
            }
        }
    }

    /** Returns the active PDO driver name when it can be read. */
    public function driverName(): ?string
    {
        try {
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable) {
            return null;
        }

        return is_string($driver) ? $driver : null;
    }

    /** Verifies driver and PDO session attributes and returns the selected database, if there is one. */
    private function assertDriverAndConnectionAttributes(): ?string
    {
        $driver = $this->driverName();
        if ($driver !== 'mysql') {
            throw new SlugUnsupportedDriverException(sprintf('Slug requires the pdo_mysql driver; got %s.', $driver ?? 'unknown'));
        }

        if (! extension_loaded('pdo_mysql')) {
            throw new SlugRuntimeCompatibilityException('The pdo_mysql extension is unavailable.');
        }

        try {
            if ($this->pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
                throw new SlugRuntimeCompatibilityException('PDO ERRMODE_EXCEPTION is required.');
            }
            $emulatePrepares = $this->pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
            if ($emulatePrepares !== false && $emulatePrepares !== 0 && $emulatePrepares !== '0') {
                throw new SlugRuntimeCompatibilityException('Native PDO prepares are required.');
            }
            if ($this->pdo->getAttribute(PDO::ATTR_CASE) !== PDO::CASE_NATURAL) {
                throw new SlugRuntimeCompatibilityException('PDO::ATTR_CASE must be PDO::CASE_NATURAL.');
            }
        } catch (SlugRuntimeCompatibilityException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            throw new SlugRuntimeCompatibilityException('Required PDO connection attributes are unavailable.', 0, $throwable);
        }

        return $this->assertSessionSettings();
    }

    /** Checks session charsets and transaction mode and returns the selected database. */
    private function assertSessionSettings(): ?string
    {
        $statement = $this->pdo->query('SELECT @@SESSION.character_set_client, @@SESSION.character_set_connection, @@SESSION.character_set_results, DATABASE(), @@SESSION.autocommit');
        if ($statement === false) {
            throw new SlugRuntimeCompatibilityException('Unable to inspect PDO session settings.');
        }
        try {
            $settings = $statement->fetch(PDO::FETCH_NUM);
        } finally {
            $statement->closeCursor();
        }

        if (! is_array($settings) || $settings[0] !== 'utf8mb4') {
            throw new SlugRuntimeCompatibilityException('PDO character_set_client must be utf8mb4.');
        }
        if ($settings[1] !== 'utf8mb4') {
            throw new SlugRuntimeCompatibilityException('PDO character_set_connection must be utf8mb4.');
        }
        if ($settings[2] !== 'utf8mb4' && $settings[2] !== null) {
            throw new SlugRuntimeCompatibilityException('PDO character_set_results must be utf8mb4 or NULL.');
        }

        $autocommit = $settings[4];
        if (! in_array($autocommit, [0, 1, '0', '1'], true)) {
            throw new SlugRuntimeCompatibilityException('Unable to inspect PDO session autocommit.');
        }
        if (in_array($autocommit, [0, '0'], true) && ! $this->pdo->inTransaction()) {
            throw new SlugRuntimeCompatibilityException('PDO autocommit must be enabled when the Host has no active transaction.');
        }

        $database = $settings[3];
        if ($database !== null && ! is_string($database)) {
            throw new SlugRuntimeCompatibilityException('Unable to identify the database selected by the Host PDO session.');
        }

        return $database;
    }

    /** Probes transactions and savepoints while cleaning up the probe state. */
    private function assertTransactionAndSavepointCapabilities(): void
    {
        $outerTransaction = $this->pdo->inTransaction();
        $startedTransaction = false;
        $savepoint = $this->savepointName('connection');
        $failure = null;

        try {
            if ($outerTransaction) {
                $this->exec($this->pdo, sprintf('SAVEPOINT %s', $savepoint), 'Savepoints are required for caller-owned transactions.');
            } else {
                if (! $this->pdo->beginTransaction()) {
                    throw new SlugRuntimeCompatibilityException('Transactions are required.');
                }
                $startedTransaction = true;
                $this->exec($this->pdo, sprintf('SAVEPOINT %s', $savepoint), 'Savepoints are required.');
            }

            if (! $this->pdo->inTransaction()) {
                throw new SlugRuntimeCompatibilityException('The connection ended the transaction during capability probing.');
            }
            $statement = $this->pdo->query('SELECT 1');
            if ($statement === false || self::fetchColumnAndClose($statement) !== '1') {
                throw new SlugRuntimeCompatibilityException('Transactional SELECT is required.');
            }
        } catch (SlugRuntimeCompatibilityException $exception) {
            $failure = $exception;
        } catch (Throwable $throwable) {
            $failure = new SlugRuntimeCompatibilityException('The PDO connection does not support transactions/savepoints.', 0, $throwable);
        }

        try {
            $this->cleanupProbeTransaction($outerTransaction, $startedTransaction, $savepoint);
        } catch (Throwable $cleanupFailure) {
            if ($failure !== null) {
                throw new SlugRuntimeCompatibilityException(
                    'Capability probing failed and its transaction cleanup also failed: ' . $cleanupFailure->getMessage(),
                    0,
                    $failure,
                );
            }
            throw $cleanupFailure;
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Requires current locking reads when the server exposes a session setting that can disable them. */
    private function assertCurrentLockingReads(): void
    {
        if (! $this->snapshotIsolationAvailable) {
            return;
        }

        $statement = $this->pdo->query("SHOW SESSION VARIABLES WHERE Variable_name = 'innodb_snapshot_isolation'");
        if ($statement === false) {
            throw new SlugRuntimeCompatibilityException('Unable to inspect the session snapshot isolation setting.');
        }

        $setting = self::fetchColumnAndClose($statement, 1);
        if ($setting === false) {
            $this->snapshotIsolationAvailable = false;
            return;
        }
        if ($setting !== 'OFF') {
            throw new SlugRuntimeCompatibilityException(
                'Slug lifecycle writes require innodb_snapshot_isolation=OFF on the Host PDO session. Configure it before starting the transaction.',
            );
        }
    }

    /** Checks live FK enforcement even after a successful probe, leaving session settings to the Host. */
    private function assertForeignKeyChecksEnabled(): void
    {
        $statement = $this->pdo->query('SELECT @@SESSION.foreign_key_checks');
        if ($statement === false || self::fetchColumnAndClose($statement) !== '1') {
            throw new SlugRuntimeCompatibilityException('Slug lifecycle writes require foreign_key_checks=ON on the Host PDO session.');
        }
    }

    /** Probes binary equality semantics required for case-sensitive slugs. */
    private function assertExactStringSemantics(): void
    {
        $statement = $this->pdo->prepare(
            'SELECT CASE WHEN CAST(:exact_a AS BINARY) = CAST(:exact_b AS BINARY) '
            . 'AND CAST(:different_a AS BINARY) <> CAST(:different_b AS BINARY) '
            . 'THEN 1 ELSE 0 END',
        );
        if ($statement === false) {
            throw new SlugRuntimeCompatibilityException('Exact-safe prepared string comparison is required.');
        }
        $statement->execute([
            'exact_a' => 'Aa',
            'exact_b' => 'Aa',
            'different_a' => 'Aa',
            'different_b' => 'aa',
        ]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new SlugRuntimeCompatibilityException('Exact-safe binary string comparison is required.');
        }
    }

    /** Probes DATETIME(6) support required for lifecycle timestamps. */
    private function assertDatetimePrecision(): void
    {
        $statement = $this->pdo->prepare(
            "SELECT DATE_FORMAT(CAST(:datetime_value AS DATETIME(6)), '%Y-%m-%dT%H:%i:%s.%f')",
        );
        if ($statement === false || ! $statement->execute(['datetime_value' => '2026-01-01 01:02:03.123456'])) {
            throw new SlugRuntimeCompatibilityException('DATETIME(6) is required.');
        }
        if ($statement->fetchColumn() !== '2026-01-01T01:02:03.123456') {
            throw new SlugRuntimeCompatibilityException('Microsecond precision (DATETIME(6)) is required.');
        }
    }

    /** Confirms that the exact package table set is installed. */
    private function assertPackageTables(): void
    {
        $expected = [
            'maa_slug_scopes',
            'maa_slug_bindings',
            'maa_slug_operations',
            'maa_slug_operation_bindings',
            'maa_slug_registry',
            'maa_slug_registry_lock_keys',
            'maa_slug_history',
        ];
        $statement = $this->pdo->query(
            "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES "
            . "WHERE TABLE_SCHEMA = DATABASE() AND LEFT(CAST(TABLE_NAME AS BINARY), 9) = 'maa_slug_' ORDER BY TABLE_NAME",
        );
        if ($statement === false) {
            throw new SlugRuntimeCompatibilityException('Package schema metadata is unavailable.');
        }

        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $rows = PdoRowHydrator::many($rawRows);
        $actual = array_map(static function (array $row): string {
            $name = $row['TABLE_NAME'] ?? null;
            if (! is_string($name)) {
                throw new SlugRuntimeCompatibilityException('Package schema metadata has an invalid table name.');
            }

            return $name;
        }, $rows);
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new SlugRuntimeCompatibilityException('The installed package table set is not exact.');
        }
        foreach ($rows as $row) {
            if (($row['ENGINE'] ?? null) !== 'InnoDB' || ($row['TABLE_COLLATION'] ?? null) !== 'utf8mb4_bin') {
                throw new SlugRuntimeCompatibilityException('Package tables require InnoDB and utf8mb4_bin.');
            }
        }
    }

    /**
     * Proves duplicate rejection inside a Host transaction without rolling back an inserted row.
     *
     * InnoDB keeps the locks of an insert rolled back to a savepoint, including the end of the
     * index where other sessions insert, until the Host transaction ends. Duplicating the primary
     * key of the permanent projection marker inserts nothing and takes only a shared row lock.
     * A savepoint discards the row if the server accepts it, so the Host cannot commit it.
     */
    private function probeDuplicateRejection(): void
    {
        $marker = $this->pdo->query(
            'SELECT id FROM maa_slug_registry_lock_keys WHERE scope_id = 0 AND scope_end = 0 '
            . "AND binding_partition = 0 AND key_kind = 2 AND slug = ''",
        );
        $markerId = $marker === false ? false : self::fetchColumnAndClose($marker);
        $insert = $markerId === false ? false : $this->pdo->prepare(
            'INSERT INTO maa_slug_registry_lock_keys (id, scope_id, scope_end, binding_partition, key_kind, slug) '
            . "VALUES (:id, 0, 0, 0, 2, '')",
        );
        if ($insert === false) {
            throw new SlugRuntimeCompatibilityException('Package schema is not writable with native prepares.');
        }
        $savepoint = $this->savepointName('duplicate');
        $this->exec($this->pdo, sprintf('SAVEPOINT %s', $savepoint), 'Savepoints are required for caller-owned transactions.');
        $rejected = false;
        $failure = null;
        try {
            $insert->execute(['id' => $markerId]);
        } catch (PDOException $exception) {
            if (self::errorNumberIs($exception, 1213)) {
                // The server has already rolled back the Host transaction together with this savepoint.
                throw $exception;
            }
            $rejected = PdoDuplicateClassifier::matches($exception, 'maa_slug_registry_lock_keys', 'PRIMARY');
            $failure = $exception;
        } catch (Throwable $throwable) {
            // A wrapped statement can write the row and then throw its own exception type.
            $failure = $throwable;
        }

        try {
            if (! $rejected) {
                // The insert was accepted or failed for another reason, so discard anything it wrote.
                $this->exec($this->pdo, sprintf('ROLLBACK TO SAVEPOINT %s', $savepoint), 'Capability probe rollback to savepoint failed.');
            }
            $this->exec($this->pdo, sprintf('RELEASE SAVEPOINT %s', $savepoint), 'Capability probe savepoint release failed.');
        } catch (SlugRuntimeCompatibilityException $cleanupFailure) {
            throw new SlugTransactionParticipationException(
                'Unable to confirm rollback of the schema capability probe.',
                0,
                $rejected || $failure === null ? $cleanupFailure : $failure,
            );
        }

        if ($rejected) {
            return;
        }
        if ($failure !== null && (! $failure instanceof PDOException || self::isTransactionFailure($failure))) {
            throw $failure;
        }
        throw new SlugRuntimeCompatibilityException('Package unique-key evidence is unavailable.', 0, $failure);
    }

    /** Probes installed-table constraints in a package-owned transaction that is always rolled back. */
    private function probeInstalledSchemaCapabilities(): void
    {
        $startedTransaction = false;
        $namespace = '__cap_' . strtolower(bin2hex(random_bytes(8)));
        $now = '2026-01-01 00:00:00.123456';
        $failure = null;

        try {
            if (! $this->pdo->beginTransaction()) {
                throw new SlugRuntimeCompatibilityException('Unable to begin schema capability probe.');
            }
            $startedTransaction = true;

            $insert = $this->pdo->prepare(
                'INSERT INTO maa_slug_scopes (namespace, locale_key, context_key, profile_key, created_at, updated_at) '
                . 'VALUES (:namespace, \'\', \'\', \'ascii-v1\', :created_at, :updated_at)',
            );
            if ($insert === false) {
                throw new SlugRuntimeCompatibilityException('Package schema is not writable with native prepares.');
            }
            if (! $insert->execute(['namespace' => $namespace, 'created_at' => $now, 'updated_at' => $now])) {
                throw new SlugRuntimeCompatibilityException('Package schema is not writable with native prepares.');
            }
            // Validate the reported identity before use and bind it to the probe's own unique
            // key, so an invalid, out-of-range, or foreign identity cannot supply the evidence.
            $scopeId = filter_var($this->pdo->lastInsertId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $identity = $scopeId === false ? false : $this->pdo->prepare(
                'SELECT id FROM maa_slug_scopes '
                . 'WHERE id = :id AND namespace = :namespace AND locale_key = \'\' AND context_key = \'\'',
            );
            if (
                $scopeId === false
                || $identity === false
                || ! $identity->execute(['id' => $scopeId, 'namespace' => $namespace])
                || self::fetchColumnAndClose($identity) !== (string) $scopeId
            ) {
                throw new SlugRuntimeCompatibilityException('Package schema did not return a valid scope identity.');
            }

            $lock = $this->pdo->prepare(
                'SELECT id FROM maa_slug_scopes '
                . 'WHERE id = :id AND namespace = :namespace AND locale_key = \'\' AND context_key = \'\' FOR UPDATE',
            );
            if (
                $lock === false
                || ! $lock->execute(['id' => $scopeId, 'namespace' => $namespace])
                || self::fetchColumnAndClose($lock) !== (string) $scopeId
            ) {
                throw new SlugRuntimeCompatibilityException('Package row-lock semantics are unavailable.');
            }

            try {
                $insert->execute(['namespace' => $namespace, 'created_at' => $now, 'updated_at' => $now]);
                throw new SlugRuntimeCompatibilityException('Package unique-key evidence is unavailable.');
            } catch (PDOException $exception) {
                if (self::isTransactionFailure($exception)) {
                    throw $exception;
                }
                if (! PdoDuplicateClassifier::matches($exception, 'maa_slug_scopes', 'uk_scope_identity')) {
                    throw new SlugRuntimeCompatibilityException('Package unique-key evidence is unavailable.', 0, $exception);
                }
            }

            $foreignKeyProbe = $this->pdo->prepare(
                'INSERT INTO maa_slug_bindings '
                . '(scope_id, entity_type, entity_key, current_registry_id, status, revision, history_sequence, created_at, updated_at) '
                . 'VALUES (:scope_id, \'capability\', :entity_key, NULL, \'RELEASED\', 0, 0, :created_at, :updated_at)',
            );
            if ($foreignKeyProbe === false) {
                throw new SlugRuntimeCompatibilityException('Package foreign-key probe could not be prepared.');
            }
            try {
                $foreignKeyProbe->execute([
                    'scope_id' => '9223372036854775807',
                    'entity_key' => $namespace,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                throw new SlugRuntimeCompatibilityException('Package foreign-key enforcement is unavailable.');
            } catch (PDOException $exception) {
                if (self::isTransactionFailure($exception)) {
                    throw $exception;
                }
                if (! self::errorNumberIs($exception, 1452) || ! self::errorMentions($exception, 'fk_binding_scope')) {
                    throw new SlugRuntimeCompatibilityException('Package foreign-key enforcement is unavailable.', 0, $exception);
                }
            }
        } catch (SlugRuntimeCompatibilityException $exception) {
            $failure = $exception;
        } catch (Throwable $throwable) {
            $failure = $throwable instanceof PDOException && self::isTransactionFailure($throwable)
                ? $throwable
                : new SlugRuntimeCompatibilityException('The installed package schema does not satisfy the Slug capability contract.', 0, $throwable);
        }

        try {
            $this->cleanupProbeTransaction(false, $startedTransaction, '');
        } catch (Throwable $cleanupFailure) {
            if ($failure instanceof PDOException) {
                throw new SlugTransactionParticipationException('Unable to confirm rollback of the schema capability probe.', 0, $failure);
            }
            if ($failure !== null) {
                throw new SlugRuntimeCompatibilityException(
                    'Schema capability probing failed and its transaction cleanup also failed: ' . $cleanupFailure->getMessage(),
                    0,
                    $failure,
                );
            }
            throw $cleanupFailure;
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /** Releases a scalar result before another command uses the injected PDO. */
    private static function fetchColumnAndClose(PDOStatement $statement, int $column = 0): string|false
    {
        try {
            $value = $statement->fetchColumn($column);
        } finally {
            $statement->closeCursor();
        }

        if (is_int($value)) {
            return (string) $value;
        }
        if (is_string($value) || $value === false) {
            return $value;
        }

        throw new SlugRuntimeCompatibilityException('Unexpected column value from a PDO capability probe.');
    }

    /** Rolls back capability probes while preserving a caller-owned transaction. */
    private function cleanupProbeTransaction(bool $outerTransaction, bool $startedTransaction, string $savepoint): void
    {
        if ($startedTransaction) {
            if (! $this->pdo->inTransaction()) {
                throw new SlugRuntimeCompatibilityException('Capability probe transaction disappeared before rollback.');
            }
            try {
                // A probe must not chain a new transaction or close the Host's PDO session.
                if ($this->pdo->exec('ROLLBACK AND NO CHAIN NO RELEASE') === false) {
                    throw new SlugRuntimeCompatibilityException('Capability probe rollback failed.');
                }
            } catch (SlugRuntimeCompatibilityException $exception) {
                throw $exception;
            } catch (Throwable $throwable) {
                throw new SlugRuntimeCompatibilityException('Capability probe rollback failed.', 0, $throwable);
            }
            return;
        }

        if (! $outerTransaction) {
            return;
        }
        if (! $this->pdo->inTransaction()) {
            throw new SlugRuntimeCompatibilityException('Caller transaction disappeared during capability probe cleanup.');
        }
        $this->exec($this->pdo, sprintf('ROLLBACK TO SAVEPOINT %s', $savepoint), 'Capability probe rollback to savepoint failed.');
        $this->exec($this->pdo, sprintf('RELEASE SAVEPOINT %s', $savepoint), 'Capability probe savepoint release failed.');
        if (! $this->pdo->inTransaction()) {
            throw new SlugRuntimeCompatibilityException('Caller transaction was lost during capability probe cleanup.');
        }
    }

    /** Builds a random savepoint name that is safe in SQL for capability probes. */
    private function savepointName(string $prefix): string
    {
        try {
            return 'maa_slug_cap_' . $prefix . '_' . strtoupper(bin2hex(random_bytes(8)));
        } catch (Throwable $throwable) {
            throw new SlugRuntimeCompatibilityException('Unable to allocate a capability probe savepoint.', 0, $throwable);
        }
    }

    /** Reports a lock timeout or deadlock, which says nothing about the installed schema. */
    private static function isTransactionFailure(PDOException $exception): bool
    {
        return self::errorNumberIs($exception, 1205) || self::errorNumberIs($exception, 1213);
    }

    /** Checks the numeric driver code of the given exception. */
    private static function errorNumberIs(PDOException $exception, int $expected): bool
    {
        $errorInfo = $exception->errorInfo;
        if (! is_array($errorInfo) || ! array_key_exists(1, $errorInfo)) {
            return false;
        }
        $actual = $errorInfo[1];
        return (is_int($actual) && $actual === $expected) || (is_string($actual) && $actual === (string) $expected);
    }

    /** Checks the message of the given exception without regard to case. */
    private static function errorMentions(PDOException $exception, string $needle): bool
    {
        return str_contains(strtolower($exception->getMessage()), strtolower($needle));
    }

    /** Executes a capability probe statement and maps driver failure to a package error. */
    private function exec(PDO $pdo, string $sql, string $message): void
    {
        try {
            if ($pdo->exec($sql) === false) {
                throw new SlugRuntimeCompatibilityException($message);
            }
        } catch (SlugRuntimeCompatibilityException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            throw new SlugRuntimeCompatibilityException($message, 0, $throwable);
        }
    }
}
