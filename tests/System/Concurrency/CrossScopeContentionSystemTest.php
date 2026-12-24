<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\System\Concurrency;

use Maatify\Slug\Canonicalization\Factory\SlugProfileRegistryFactory;
use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Canonicalization\ValueObject\SlugProfileKey;
use Maatify\Slug\Facade\SlugEngine;
use Maatify\Slug\Factory\SlugEngineFactory;
use Maatify\Slug\Lifecycle\Command\AdoptCurrentCommand;
use Maatify\Slug\Lifecycle\Command\AssignExactCommand;
use Maatify\Slug\Lifecycle\Command\ChangeExactCommand;
use Maatify\Slug\Lifecycle\Command\TransitionScopeCommand;
use Maatify\Slug\Lifecycle\Contract\ReservedSlugPolicyInterface;
use Maatify\Slug\Lifecycle\DTO\AdoptionResultDTO;
use Maatify\Slug\Lifecycle\DTO\AuditContextDTO;
use Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeTransitionClaimIntentDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeTransitionResultDTO;
use Maatify\Slug\Lifecycle\DTO\SlugMutationResultDTO;
use Maatify\Slug\Lifecycle\Enum\ClaimIntentModeEnum;
use Maatify\Slug\Lifecycle\Enum\ScopeTransitionModeEnum;
use Maatify\Slug\Lifecycle\Exception\SlugIdempotencyConflictException;
use Maatify\Slug\Lifecycle\ValueObject\EntityReference;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;
use Maatify\Slug\Exception\SlugInvalidArgumentException;
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/** Proves that an open Host transaction in one initialized Scope does not block mutations in another. */
final class CrossScopeContentionSystemTest extends MySqlIntegrationTestCase
{
    private const array OPERATIONS = ['assign first', 'assign last', 'change', 'adopt', 'transition', 'replay'];

    #[DataProvider('contention')]
    public function testMutationsInDifferentScopesDoNotWait(bool $warm, bool $keyed): void
    {
        $this->seed();
        $holder = $this->session();
        $other = $this->session();
        $holderEngine = $this->engine($holder);
        $otherEngine = $this->engine($other);
        if ($warm) {
            foreach ([[$holder, $holderEngine], [$other, $otherEngine]] as [$pdo, $engine]) {
                $pdo->beginTransaction();
                $this->mutate($engine, 'first', 'assign last', 'warm-up', null);
                $pdo->rollBack();
            }
        }

        foreach ([['first', 'second'], ['second', 'first']] as [$held, $free]) {
            foreach (self::OPERATIONS as $heldOperation) {
                foreach (self::OPERATIONS as $operation) {
                    if (! $warm) {
                        $holderEngine = $this->engine($holder);
                        $otherEngine = $this->engine($other);
                    }
                    $holder->beginTransaction();
                    $other->beginTransaction();
                    try {
                        $this->mutate($holderEngine, $held, $heldOperation, 'held', $keyed ? 'request' : null);
                        try {
                            $this->mutate($otherEngine, $free, $operation, 'free', $keyed ? 'request' : null);
                        } catch (PDOException $exception) {
                            self::fail(sprintf('"%s" in %s waited for "%s" in %s: %s', $operation, $free, $heldOperation, $held, $exception->getMessage()));
                        }
                    } finally {
                        $other->rollBack();
                        $holder->rollBack();
                    }
                }
            }
        }
        $this->addToAssertionCount(2 * count(self::OPERATIONS) ** 2);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function contention(): iterable
    {
        yield 'verified engines with idempotency keys' => [true, true];
        yield 'verified engines without keys' => [true, false];
        yield 'new engines with idempotency keys' => [false, true];
        yield 'new engines without keys' => [false, false];
    }

    #[DataProvider('replays')]
    public function testAReplayBlocksOtherScopesOnlyWithinTheAcceptedLimits(string $operation, string $held, string $free, bool $stale, bool $newest): void
    {
        $this->seed();
        $host = $this->session();
        $other = $this->session();
        $hostEngine = $this->engine($host);
        $otherEngine = $this->engine($other);
        foreach ([[$host, $hostEngine], [$other, $otherEngine]] as [$pdo, $engine]) {
            $pdo->beginTransaction();
            $this->mutate($engine, $free, 'assign last', 'warm-up', null);
            $pdo->rollBack();
        }

        try {
            $host->beginTransaction();
            $before = $stale ? $this->rowCounts($host) : [];
            $winner = $this->mutate($this->engine($this->session()), $held, $operation, 'raced', 'raced');
            self::assertFalse($winner->replayed);
            if (! $newest) {
                $this->mutate($this->engine($this->session()), $free, 'assign first', 'latest', 'latest');
            }
            $committed = $this->rowCounts($other);
            $participants = $this->participantRows($other);
            if ($stale) {
                self::assertSame($before, $this->rowCounts($host), 'The Host snapshot must not contain the winning operation.');
                self::assertNotSame($before, $committed);
            }

            $replay = $this->mutate($hostEngine, $held, $operation, 'raced', 'raced');
            self::assertTrue($replay->replayed);
            self::assertSame($winner->operationKey, $replay->operationKey);
            self::assertEquals($winner, $replay->withReplayed(false));

            $blocked = $this->blockedMutations($other, $otherEngine, $free);
            $accepted = $this->acceptedWaits($host, $operation, $stale, $newest);
            self::assertSame([], array_values(array_diff($blocked, $accepted)), 'The open Host transaction must not block other mutations.');
            self::assertSame($committed, $this->rowCounts($other), 'A timed-out mutation must not leave any row.');

            try {
                // The same Binding and key with a different expected revision is a different request.
                $this->mutate($hostEngine, $held, $operation, 'raced', 'raced', 7);
                self::fail('A different request must not reuse the idempotency key.');
            } catch (SlugIdempotencyConflictException) {
                self::assertTrue($host->inTransaction());
            }
            $host->rollBack();
            self::assertSame($committed, $this->rowCounts($other));

            $host->beginTransaction();
            $this->rowCounts($host);
            self::assertTrue($this->mutate($hostEngine, $held, $operation, 'raced', 'raced')->replayed);
            $host->commit();
            self::assertSame($committed, $this->rowCounts($other), 'A committed replay must not leave any row.');
            self::assertSame($participants, $this->participantRows($other), 'A replay must keep the stored participants unchanged.');
            self::assertSame([], $this->blockedMutations($other, $otherEngine, $free), 'Every wait must end with the Host transaction.');
        } finally {
            foreach ([$other, $host] as $pdo) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        }
    }

    /** @param class-string<Throwable> $expected */
    #[DataProvider('hiddenParticipants')]
    public function testReplayRejectsAHiddenExtraParticipant(string $operation, string $role, bool $newest, string $expected, string $message): void
    {
        $this->seed();
        $host = $this->session();
        $hostEngine = $this->engine($host);
        $writer = $this->session();
        $host->beginTransaction();
        try {
            $this->rowCounts($host);
            $this->mutate($this->engine($writer), 'first', $operation, 'raced', 'raced');
            // The constraints allow another Binding in an unused role, but no package operation stores one.
            $writer->exec(
                'INSERT INTO maa_slug_operation_bindings (idempotency_key, operation_id, binding_id, participant_role) '
                . "SELECT 'extra', MAX(o.id), (SELECT MIN(b.id) FROM maa_slug_bindings b), '$role' FROM maa_slug_operations o",
            );
            if (! $newest) {
                $this->mutate($this->engine($writer), 'second', 'assign first', 'later', 'later');
            }
            $participants = $this->participantRows($writer);

            try {
                $this->mutate($hostEngine, 'first', $operation, 'raced', 'raced');
                self::fail('An operation with an extra stored participant must not be replayed.');
            } catch (SlugIdempotencyConflictException|SlugInvalidArgumentException $exception) {
                self::assertSame($expected, $exception::class);
                self::assertSame($message, $exception->getMessage());
            }
            $host->commit();
            self::assertSame($participants, $this->participantRows($writer));
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }
    }

    /** @return iterable<string, array{string, string, bool, class-string<Throwable>, string}> */
    public static function hiddenParticipants(): iterable
    {
        $mismatch = [SlugIdempotencyConflictException::class, 'Idempotency participants do not match the requested operation.'];
        yield 'newest change' => ['change', 'SOURCE', true, ...$mismatch];
        yield 'older change' => ['change', 'TARGET', false, ...$mismatch];
        yield 'newest unchanged request' => ['unchanged', 'SOURCE', true, ...$mismatch];
        yield 'newest assignment' => ['assign last', 'TARGET', true, ...$mismatch];
        yield 'newest transition' => ['transition', 'SINGLE', true, ...$mismatch];
        // The role column accepts any 16 ASCII characters. This value sorts after every other role.
        $unknown = [SlugInvalidArgumentException::class, 'Unknown operation participant role.'];
        yield 'newest change with the last possible role' => ['change', str_repeat("\x7F", 16), true, ...$unknown];
        yield 'older change with the last possible role' => ['change', str_repeat("\x7F", 16), false, ...$unknown];
    }

    public function testRepeatedReplaysOfTheNewestOperationKeepTheAcceptedLimit(): void
    {
        $this->seed();
        $host = $this->session();
        $other = $this->session();
        $hostEngine = $this->engine($host);
        $otherEngine = $this->engine($other);
        $this->mutate($hostEngine, 'first', 'change', 'latest', 'latest');
        $participants = $this->participantRows($other);
        $accepted = $this->acceptedWaits($host, 'change', false, true);
        try {
            foreach ([1, 2] as $transaction) {
                $host->beginTransaction();
                foreach ([1, 2] as $attempt) {
                    self::assertTrue($this->mutate($hostEngine, 'first', 'change', 'latest', 'latest')->replayed);
                }
                self::assertSame([], array_values(array_diff($this->blockedMutations($other, $otherEngine, 'second'), $accepted)));
                $host->commit();
                self::assertSame([], $this->blockedMutations($other, $otherEngine, 'second'), "Transaction $transaction must release every lock.");
            }
            self::assertSame($participants, $this->participantRows($other));
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }
    }

    #[DataProvider('replaysOfTheNewestOperation')]
    public function testAReplayOfTheNewestOperationDoesNotWriteParticipants(string $operation, bool $stale): void
    {
        $this->seed();
        $host = $this->recordingSession();
        $hostEngine = $this->engine($host);
        $reader = $this->session();
        $host->beginTransaction();
        try {
            // The Host's own write runs the write probes and, for a stale replay, sets the snapshot.
            if ($stale) {
                $this->mutate($hostEngine, 'second', 'assign last', 'host', null);
            }
            $winner = $this->mutate($this->engine($this->session()), 'first', $operation, 'raced', 'raced');
            if (! $stale) {
                $host->commit();
                $host->beginTransaction();
                $this->mutate($hostEngine, 'second', 'assign last', 'host', null);
            }
            $participants = $this->participantRows($reader);
            $before = $this->rowWrites($host);

            $host->startRecording();
            $replay = $this->mutate($hostEngine, 'first', $operation, 'raced', 'raced');
            $statements = $host->recorded();
            $after = $this->rowWrites($host);

            self::assertTrue($replay->replayed);
            self::assertEquals($winner, $replay->withReplayed(false));
            self::assertSame($before, $after, 'The server must not update or delete any row.');
            $writes = array_values(array_filter(
                $statements,
                static fn(string $sql): bool => preg_match('/^\s*SELECT\b/i', $sql) !== 1 && str_contains($sql, 'maa_slug_operation_bindings'),
            ));
            if (! $stale || $operation === 'change') {
                self::assertSame([], $writes);
            } else {
                // Only the rejected insert of the replayed request can reveal this operation (DEC-020).
                foreach ($writes as $sql) {
                    self::assertStringStartsWith('INSERT INTO maa_slug_operation_bindings', $sql);
                }
            }
            $verification = array_filter(
                $statements,
                static fn(string $sql): bool => str_contains($sql, 'FROM maa_slug_operation_bindings WHERE operation_id = :operation_id') && str_ends_with($sql, 'LOCK IN SHARE MODE'),
            );
            self::assertCount(1, $verification, 'The replay must read the complete current participant set.');

            $host->commit();
            self::assertSame($participants, $this->participantRows($reader));
            $kept = $reader->query("SELECT COUNT(*) FROM maa_slug_bindings WHERE entity_key = 'z-host'");
            self::assertNotFalse($kept);
            self::assertSame(1, (int) $kept->fetchColumn(), 'The Host must keep its own write.');
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function replaysOfTheNewestOperation(): iterable
    {
        foreach (['assign last', 'change', 'unchanged', 'adopt', 'transition'] as $operation) {
            yield "$operation from a recent snapshot" => [$operation, false];
            yield "$operation from an older snapshot" => [$operation, true];
        }
    }

    public function testANewRequestFromAnOlderHostSnapshotDoesNotBlockOtherScopes(): void
    {
        $this->seed();
        $host = $this->session();
        $other = $this->session();
        $hostEngine = $this->engine($host);
        try {
            $host->beginTransaction();
            $this->rowCounts($host);
            $this->mutate($this->engine($this->session()), 'first', 'change', 'earlier', 'earlier');

            $result = $this->mutate($hostEngine, 'first', 'change', 'later', 'later', 2);
            self::assertFalse($result->replayed);
            self::assertSame([], $this->blockedMutations($other, $this->engine($other), 'second'));
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }
    }

    /** @return iterable<string, array{string, string, string, bool, bool}> */
    public static function replays(): iterable
    {
        foreach (['assign first', 'assign last', 'change', 'unchanged', 'adopt', 'transition'] as $operation) {
            yield "newest $operation from an older snapshot before the other Scope" => [$operation, 'first', 'second', true, true];
            yield "newest $operation from an older snapshot after the other Scope" => [$operation, 'second', 'first', true, true];
            yield "newest $operation from a recent snapshot" => [$operation, 'first', 'second', false, true];
            yield "older $operation from a recent snapshot" => [$operation, 'first', 'second', false, false];
        }
        yield 'older change from an older snapshot' => ['change', 'first', 'second', true, false];
    }

    #[DataProvider('transactionOwners')]
    public function testALockTimeoutDuringTheWriteProbeIsNotReportedAsASchemaFailure(bool $host): void
    {
        $this->seed();
        $holder = $this->session();
        $holder->beginTransaction();
        // The Host probe reads the projection marker. The package-owned probe inserts a Scope.
        $table = $host ? 'maa_slug_registry_lock_keys' : 'maa_slug_scopes';
        $locked = $holder->query("SELECT id FROM $table WHERE id > 0 FOR UPDATE");
        self::assertNotFalse($locked);
        self::assertNotSame([], $locked->fetchAll());

        $waiter = $this->session();
        if ($host) {
            $waiter->beginTransaction();
        }
        try {
            $this->mutate($this->engine($waiter), 'first', 'assign last', 'waiting', 'request');
            self::fail('The write probe must wait for the locked rows.');
        } catch (PDOException $exception) {
            self::assertSame(1205, $exception->errorInfo[1] ?? null);
            self::assertSame($host, $waiter->inTransaction());
        } finally {
            if ($waiter->inTransaction()) {
                $waiter->rollBack();
            }
            $holder->rollBack();
        }

        $this->mutate($this->engine($waiter), 'first', 'assign last', 'waiting', 'request');
        self::assertSame(0, $this->probeRows($waiter));
    }

    #[DataProvider('transactionOwners')]
    public function testALockTimeoutWhileCreatingABindingInANewScopeKeepsThePdoException(bool $host): void
    {
        $this->seed();
        $this->engine($this->pdo)->ensureScope($this->scope('new'));
        $holder = $this->session();
        $holder->beginTransaction();
        // Locks the end of the projection, where the first Binding of the newest Scope adds its boundaries.
        $locked = $holder->query('SELECT id FROM maa_slug_registry_lock_keys FORCE INDEX (uk_registry_lock_partition) WHERE scope_id > 1000000 FOR UPDATE');
        self::assertNotFalse($locked);
        self::assertSame([], $locked->fetchAll());

        $waiter = $this->session();
        $before = $this->rowCounts($waiter);
        if ($host) {
            $waiter->beginTransaction();
        }
        try {
            $this->mutate($this->engine($waiter), 'new', 'assign first', 'waiting', 'request');
            self::fail('The new Binding must wait for the locked end of the projection.');
        } catch (PDOException $exception) {
            self::assertSame(1205, $exception->errorInfo[1] ?? null);
            self::assertSame($host, $waiter->inTransaction());
        } finally {
            if ($waiter->inTransaction()) {
                $waiter->rollBack();
            }
            $holder->rollBack();
        }

        self::assertSame($before, $this->rowCounts($waiter));
        $this->mutate($this->engine($waiter), 'new', 'assign first', 'waiting', 'request');
    }

    /** @return iterable<string, array{bool}> */
    public static function transactionOwners(): iterable
    {
        yield 'Host transaction' => [true];
        yield 'package transaction' => [false];
    }

    /** Creates two Scopes with neighbouring index entries and one target Scope for each. */
    private function seed(): void
    {
        $engine = $this->engine($this->pdo);
        foreach (['first', 'first-target', 'second', 'second-target'] as $scope) {
            foreach (['m0', 'm1', 'm2'] as $entity) {
                if ($entity !== 'm1' || ! str_ends_with($scope, '-target')) {
                    $engine->assignExact(new AssignExactCommand($this->identity($scope, $entity), $entity, null, new AuditContextDTO(idempotencyKey: 'seed')));
                }
            }
        }
    }

    private function mutate(SlugEngine $engine, string $scope, string $operation, string $tag, ?string $key, ?int $revision = null): SlugMutationResultDTO|AdoptionResultDTO|ScopeTransitionResultDTO
    {
        $audit = new AuditContextDTO(idempotencyKey: $key);

        return match ($operation) {
            'assign first' => $engine->assignExact(new AssignExactCommand($this->identity($scope, "a-$tag"), "a-$tag", $revision, $audit)),
            'assign last' => $engine->assignExact(new AssignExactCommand($this->identity($scope, "z-$tag"), "z-$tag", $revision, $audit)),
            'change' => $engine->changeExact(new ChangeExactCommand($this->identity($scope, 'm1'), "c-$tag", $revision ?? 1, $audit)),
            'adopt' => $engine->adoptCurrent(new AdoptCurrentCommand($this->identity($scope, "d-$tag"), "d-$tag", null, $revision, $audit)),
            'transition' => $engine->transitionScope(new TransitionScopeCommand(
                $this->identity($scope, 'm1'),
                $this->scope("$scope-target"),
                ScopeTransitionModeEnum::Move,
                new ScopeTransitionClaimIntentDTO(ClaimIntentModeEnum::Exact, "t-$tag"),
                $revision ?? 1,
                $audit,
            )),
            'unchanged' => $engine->changeExact(new ChangeExactCommand($this->identity($scope, 'm1'), 'm1', $revision ?? 1, $audit)),
            'replay' => $engine->assignExact(new AssignExactCommand($this->identity($scope, 'm1'), 'm1', null, new AuditContextDTO(idempotencyKey: 'seed'))),
            default => self::fail("Unknown operation $operation."),
        };
    }

    /**
     * Lists the mutations that may wait while the Host transaction of a replay is open.
     *
     * DEC-021: after a replay of the newest keyed operation, new keyed mutations may wait on both engines.
     * DEC-020: on MySQL, a replay from an older snapshot may also block other mutations if the first
     * execution created the Binding or changed nothing. The tests run every listed mutation and permit the
     * wait without requiring it.
     *
     * @return list<string>
     */
    private function acceptedWaits(PDO $pdo, string $operation, bool $stale, bool $newest): array
    {
        $version = $pdo->query('SELECT VERSION()');
        self::assertNotFalse($version);
        $server = $version->fetchColumn();
        $version->closeCursor();
        self::assertIsString($server);
        $creating = ['assign first', 'assign last', 'adopt', 'transition'];
        $keyed = array_map(static fn(string $name): string => "$name with a key", [...$creating, 'change']);
        $accepted = $newest ? $keyed : [];
        if ($stale && $operation !== 'change' && ! str_contains($server, 'MariaDB')) {
            $accepted = [...$accepted, ...($operation === 'unchanged' ? $keyed : [...$creating, ...array_slice($keyed, 0, 4)])];
        }

        return array_values(array_unique($accepted));
    }

    /**
     * Runs every mutation in the given Scope and returns those that reached the lock wait timeout.
     *
     * @return list<string>
     */
    private function blockedMutations(PDO $pdo, SlugEngine $engine, string $scope): array
    {
        $blocked = [];
        foreach (self::OPERATIONS as $operation) {
            foreach (['request', null] as $key) {
                $name = $operation . ($key === null ? '' : ' with a key');
                $pdo->beginTransaction();
                try {
                    $this->mutate($engine, $scope, $operation, 'free', $key);
                } catch (PDOException $exception) {
                    self::assertSame(1205, $exception->errorInfo[1] ?? null);
                    $blocked[] = $name;
                } finally {
                    $pdo->rollBack();
                }
            }
        }

        return $blocked;
    }

    /** @return list<mixed> */
    private function participantRows(PDO $pdo): array
    {
        $statement = $pdo->query('SELECT * FROM maa_slug_operation_bindings ORDER BY id');
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, int> */
    private function rowCounts(PDO $pdo): array
    {
        $counts = [];
        foreach (['scopes', 'bindings', 'operations', 'operation_bindings', 'registry', 'registry_lock_keys', 'history'] as $table) {
            $statement = $pdo->query("SELECT COUNT(*) FROM maa_slug_$table");
            self::assertNotFalse($statement);
            $counts[$table] = (int) $statement->fetchColumn();
            $statement->closeCursor();
        }

        return $counts;
    }

    private function probeRows(PDO $pdo): int
    {
        $statement = $pdo->query("SELECT COUNT(*) FROM maa_slug_scopes WHERE LEFT(namespace, 6) = '__cap_'");
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    /** @return array<string, int> Rows this session has asked the server to update or delete. */
    private function rowWrites(PDO $pdo): array
    {
        $statement = $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_update', 'Handler_delete')");
        self::assertNotFalse($statement);
        $counters = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
            self::assertIsArray($row);
            self::assertIsString($row[0]);
            self::assertIsNumeric($row[1]);
            $counters[$row[0]] = (int) $row[1];
        }
        self::assertCount(2, $counters);

        return $counters;
    }

    private function recordingSession(): StatementRecordingPdo
    {
        $configuration = $this->testConfiguration();
        $pdo = new StatementRecordingPdo(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $configuration['SLUG_TEST_DB_HOST'],
                (int) $configuration['SLUG_TEST_DB_PORT'],
                $configuration['SLUG_TEST_DB_NAME'],
            ),
            $configuration['SLUG_TEST_DB_USER'],
            $configuration['SLUG_TEST_DB_PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
        );
        $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_bin');
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        return $pdo;
    }

    private function session(): PDO
    {
        $pdo = $this->newTestConnection();
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        return $pdo;
    }

    private function engine(PDO $pdo): SlugEngine
    {
        return SlugEngineFactory::create($pdo, SlugProfileRegistryFactory::createBuiltIn(), new class implements ReservedSlugPolicyInterface {
            public function isReserved(SlugScope $scope, Slug $slug): bool
            {
                return false;
            }
        }, $this->clock());
    }

    private function identity(string $scope, string $entity): BindingIdentityDTO
    {
        return new BindingIdentityDTO($this->scope($scope), new EntityReference('product', $entity));
    }

    private function scope(string $namespace): ScopeProfileRequestDTO
    {
        return new ScopeProfileRequestDTO(new SlugScope($namespace, null, null), new SlugProfileKey('ascii-v1'));
    }
}

/** Real PDO connection that records every statement text it receives. */
final class StatementRecordingPdo extends PDO
{
    /** @var list<string> */
    private array $statements = [];

    public function startRecording(): void
    {
        $this->statements = [];
    }

    /** @return list<string> */
    public function recorded(): array
    {
        return $this->statements;
    }

    /** @param array<array-key, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements[] = $query;

        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        $this->statements[] = $statement;

        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->statements[] = $query;

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
