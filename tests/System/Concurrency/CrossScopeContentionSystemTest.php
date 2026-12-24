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
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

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

    #[DataProvider('staleReplays')]
    public function testReplayFromAnOlderHostSnapshotDoesNotBlockOtherScopes(string $operation, string $held, string $free): void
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
            $before = $this->rowCounts($host);
            $winner = $this->mutate($this->engine($this->session()), $held, $operation, 'raced', 'raced');
            self::assertFalse($winner->replayed);
            $committed = $this->rowCounts($other);
            $participants = $this->participantRows($other);
            self::assertSame($before, $this->rowCounts($host), 'The Host snapshot must not contain the winning operation.');
            self::assertNotSame($before, $committed);

            $replay = $this->mutate($hostEngine, $held, $operation, 'raced', 'raced');
            self::assertTrue($replay->replayed);
            self::assertSame($winner->operationKey, $replay->operationKey);
            self::assertEquals($winner, $replay->withReplayed(false));

            $blocked = $this->blockedMutations($other, $otherEngine, $free, $this->acceptedWaits($host, $operation));
            self::assertSame([], $blocked, 'The open Host transaction must not block another Scope.');
            $this->exerciseAcceptedWait($other, $otherEngine, $free, $this->acceptedWaits($host, $operation));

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
        } finally {
            foreach ([$other, $host] as $pdo) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        }
    }

    #[DataProvider('hiddenParticipants')]
    public function testReplayRejectsAHiddenExtraParticipant(string $operation, string $role, bool $newest): void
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
            } catch (SlugIdempotencyConflictException $exception) {
                self::assertSame('Idempotency participants do not match the requested operation.', $exception->getMessage());
            }
            $host->commit();
            self::assertSame($participants, $this->participantRows($writer));
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function hiddenParticipants(): iterable
    {
        yield 'newest change' => ['change', 'SOURCE', true];
        yield 'older change' => ['change', 'TARGET', false];
        yield 'newest unchanged request' => ['unchanged', 'SOURCE', true];
        yield 'newest assignment' => ['assign last', 'TARGET', true];
        yield 'newest transition' => ['transition', 'SINGLE', true];
    }

    public function testRepeatedReplaysOfTheNewestOperationDoNotBlockOtherScopes(): void
    {
        $this->seed();
        $host = $this->session();
        $other = $this->session();
        $hostEngine = $this->engine($host);
        $this->mutate($hostEngine, 'first', 'change', 'latest', 'latest');
        $participants = $this->participantRows($other);
        try {
            foreach ([1, 2] as $transaction) {
                $host->beginTransaction();
                foreach ([1, 2] as $attempt) {
                    self::assertTrue($this->mutate($hostEngine, 'first', 'change', 'latest', 'latest')->replayed);
                }
                self::assertSame([], $this->blockedMutations($other, $this->engine($other), 'second', []), "Transaction $transaction must not block.");
                $host->commit();
            }
            self::assertSame($participants, $this->participantRows($other));
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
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
            self::assertSame([], $this->blockedMutations($other, $this->engine($other), 'second', []));
        } finally {
            if ($host->inTransaction()) {
                $host->rollBack();
            }
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function staleReplays(): iterable
    {
        foreach (['assign first', 'assign last', 'change', 'unchanged', 'adopt', 'transition'] as $operation) {
            yield "$operation before the other Scope" => [$operation, 'first', 'second'];
            yield "$operation after the other Scope" => [$operation, 'second', 'first'];
        }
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
     * Lists the mutations that may wait after a stale replay on MySQL, as accepted in DEC-020.
     *
     * MySQL keeps the locks of a duplicate insert that finds a Binding created after the Host snapshot,
     * or an earlier request that changed nothing. The tests permit this wait and do not require it. MariaDB
     * does not wait in any of these cases.
     *
     * @return list<string>
     */
    private function acceptedWaits(PDO $pdo, string $operation): array
    {
        $version = $pdo->query('SELECT VERSION()');
        self::assertNotFalse($version);
        $server = $version->fetchColumn();
        $version->closeCursor();
        if ($operation === 'change' || (is_string($server) && str_contains($server, 'MariaDB'))) {
            return [];
        }
        $inserting = ['assign first', 'assign last', 'adopt', 'transition'];
        $keyed = array_map(static fn(string $name): string => "$name with a key", $inserting);

        return $operation === 'unchanged' ? [...$keyed, 'change with a key'] : [...$inserting, ...$keyed];
    }

    /**
     * @param list<string> $excluded
     * @return list<string>
     */
    private function blockedMutations(PDO $pdo, SlugEngine $engine, string $scope, array $excluded): array
    {
        $blocked = [];
        foreach (self::OPERATIONS as $operation) {
            foreach (['request', null] as $key) {
                $name = $operation . ($key === null ? '' : ' with a key');
                if (in_array($name, $excluded, true)) {
                    continue;
                }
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

    /**
     * Runs one mutation that may wait. Only a lock timeout is acceptable, and success is equally valid.
     *
     * @param list<string> $accepted
     */
    private function exerciseAcceptedWait(PDO $pdo, SlugEngine $engine, string $scope, array $accepted): void
    {
        if ($accepted === []) {
            return;
        }
        $before = $this->rowCounts($pdo);
        $pdo->beginTransaction();
        try {
            $this->mutate($engine, $scope, str_replace(' with a key', '', $accepted[0]), 'accepted', str_ends_with($accepted[0], ' with a key') ? 'request' : null);
        } catch (PDOException $exception) {
            self::assertSame(1205, $exception->errorInfo[1] ?? null);
        } finally {
            $pdo->rollBack();
        }
        self::assertSame($before, $this->rowCounts($pdo));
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
