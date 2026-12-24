<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\System\Transactions;

use Closure;
use Maatify\Slug\Canonicalization\Factory\SlugProfileRegistryFactory;
use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Canonicalization\ValueObject\SlugProfileKey;
use Maatify\Slug\Facade\SlugEngine;
use Maatify\Slug\Factory\SlugEngineFactory;
use Maatify\Slug\Lifecycle\Command\AddAliasCommand;
use Maatify\Slug\Lifecycle\Command\AdoptCurrentCommand;
use Maatify\Slug\Lifecycle\Command\AssignExactCommand;
use Maatify\Slug\Lifecycle\Command\AssignGeneratedCommand;
use Maatify\Slug\Lifecycle\Command\AtomicTransferCommand;
use Maatify\Slug\Lifecycle\Command\ChangeExactCommand;
use Maatify\Slug\Lifecycle\Command\ReleaseAllOwnershipCommand;
use Maatify\Slug\Lifecycle\Command\TransitionScopeCommand;
use Maatify\Slug\Lifecycle\Contract\ReservedSlugPolicyInterface;
use Maatify\Slug\Lifecycle\DTO\AuditContextDTO;
use Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeTransitionClaimIntentDTO;
use Maatify\Slug\Lifecycle\DTO\TransferReplacementIntentDTO;
use Maatify\Slug\Lifecycle\Enum\ClaimIntentModeEnum;
use Maatify\Slug\Lifecycle\Enum\ScopeTransitionModeEnum;
use Maatify\Slug\Lifecycle\Exception\SlugTransactionParticipationException;
use Maatify\Slug\Lifecycle\ValueObject\EntityReference;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Proves that a deadlock swallowed by a Host policy never leaves a partial lifecycle write. */
final class ReservedPolicyTransactionLossSystemTest extends MySqlIntegrationTestCase
{
    private const array SLUG_TABLES = [
        'maa_slug_scopes',
        'maa_slug_bindings',
        'maa_slug_registry',
        'maa_slug_registry_lock_keys',
        'maa_slug_operations',
        'maa_slug_operation_bindings',
        'maa_slug_history',
    ];

    private PDO $observer;
    private string $table;

    protected function setUp(): void
    {
        parent::setUp();
        $this->observer = $this->newTestConnection();
        $table = 'policy_loss_test_' . bin2hex(random_bytes(8));
        $this->observer->exec("CREATE TABLE $table (id INT PRIMARY KEY, marker INT NOT NULL) ENGINE=InnoDB");
        $this->table = $table;
        $rows = array_map(static fn(int $id): string => "($id, 0)", range(1, 66));
        self::assertSame(66, $this->observer->exec("INSERT INTO $table VALUES " . implode(', ', $rows)));
    }

    protected function tearDown(): void
    {
        if (isset($this->table)) {
            $this->observer->exec("DROP TABLE $this->table");
        }
        parent::tearDown();
    }

    #[DataProvider('mutations')]
    public function testSwallowedDeadlockLeavesNoPartialWrite(string $mutation, int $policyCall, bool $host): void
    {
        $calls = 0;
        $lossesSeen = 0;
        $policy = $this->policy(function () use (&$calls, &$lossesSeen, $policyCall): bool {
            if (++$calls === $policyCall) {
                $this->loseTransactionToDeadlock();
                $lossesSeen++;
            }

            return false;
        });
        $this->prepare($mutation);
        $before = $this->slugRows();
        $engine = $this->engine($policy);

        if ($host) {
            self::assertTrue($this->pdo->beginTransaction());
            self::assertSame(1, $this->pdo->exec("UPDATE $this->table SET marker=3 WHERE id=66"));
        }
        try {
            $this->mutate($engine, $mutation);
            self::fail('The mutation reported success after losing its transaction.');
        } catch (SlugTransactionParticipationException $exception) {
            $loss = $exception;
            if ($host) {
                self::assertStringStartsWith('Package savepoint cleanup failed after the original failure', $exception->getMessage());
                $loss = $exception->getPrevious();
                self::assertInstanceOf(SlugTransactionParticipationException::class, $loss);
            }
            self::assertSame('Unable to confirm the transaction after a Host callback.', $loss->getMessage());
            $cause = $loss->getPrevious();
            self::assertInstanceOf(PDOException::class, $cause);
            self::assertSame(1305, $cause->errorInfo[1] ?? null);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }

        self::assertSame(1, $lossesSeen);
        self::assertSame($policyCall, $calls);
        self::assertSame($before, $this->slugRows());
        self::assertSame(0, $this->marker($this->observer, 66));

        // The same mutation succeeds afterwards, including reuse of its idempotency key.
        $this->mutate($this->engine($this->policy(static fn(): bool => false)), $mutation);
        self::assertNotSame($before, $this->slugRows());
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function mutations(): iterable
    {
        foreach ([
            'assign exact' => ['assignExact', 1],
            'assign generated' => ['assignGenerated', 1],
            'change exact' => ['changeExact', 1],
            'add alias' => ['addAlias', 1],
            'adopt current' => ['adoptCurrent', 1],
            'transition' => ['transition', 1],
            'transfer' => ['transfer', 1],
            'transfer replacement' => ['transfer', 2],
        ] as $name => [$mutation, $policyCall]) {
            yield $name . ', package transaction' => [$mutation, $policyCall, false];
            yield $name . ', Host transaction' => [$mutation, $policyCall, true];
        }
    }

    #[DataProvider('ownership')]
    public function testPolicyMayQueryTheSameConnection(bool $host): void
    {
        $this->prepare('changeExact');
        $engine = $this->engine($this->policy(fn(): bool => $this->marker($this->pdo, 1) !== 0));

        if ($host) {
            self::assertTrue($this->pdo->beginTransaction());
            self::assertSame(1, $this->pdo->exec("UPDATE $this->table SET marker=3 WHERE id=66"));
        }
        $this->mutate($engine, 'changeExact');
        self::assertSame($host, $this->pdo->inTransaction());
        if ($host) {
            self::assertTrue($this->pdo->commit());
            self::assertSame(3, $this->marker($this->observer, 66));
        }

        $statement = $this->observer->query("SELECT slug FROM maa_slug_registry WHERE claim_role = 'CURRENT_CANONICAL' ORDER BY slug");
        self::assertNotFalse($statement);
        self::assertSame(['new'], $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    #[DataProvider('ownership')]
    public function testPolicyExceptionPropagatesUnchanged(bool $host): void
    {
        $this->prepare('changeExact');
        $before = $this->slugRows();
        $failure = new RuntimeException('Host policy failure.');
        $engine = $this->engine($this->policy(static fn(): never => throw $failure));

        if ($host) {
            self::assertTrue($this->pdo->beginTransaction());
            self::assertSame(1, $this->pdo->exec("UPDATE $this->table SET marker=3 WHERE id=66"));
        }
        try {
            $this->mutate($engine, 'changeExact');
            self::fail('The policy exception was not reported.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertSame($host, $this->pdo->inTransaction());
        if ($host) {
            self::assertTrue($this->pdo->commit());
            self::assertSame(3, $this->marker($this->observer, 66));
        }
        self::assertSame($before, $this->slugRows());
    }

    /** @return iterable<string, array{bool}> */
    public static function ownership(): iterable
    {
        yield 'package transaction' => [false];
        yield 'Host transaction' => [true];
    }

    /** Commits the state each mutation starts from, using a policy that never touches the database. */
    private function prepare(string $mutation): void
    {
        if (in_array($mutation, ['assignExact', 'assignGenerated', 'adoptCurrent'], true)) {
            return;
        }
        $engine = $this->engine($this->policy(static fn(): bool => false));
        $engine->assignExact(new AssignExactCommand($this->identity('source'), 'old', null, new AuditContextDTO()));
        if ($mutation === 'transfer') {
            $engine->assignExact(new AssignExactCommand($this->identity('target'), 'target-old', null, new AuditContextDTO()));
            $engine->releaseAllOwnership(new ReleaseAllOwnershipCommand($this->identity('target'), 1, new AuditContextDTO()));
        }
    }

    private function mutate(SlugEngine $engine, string $mutation): void
    {
        $source = $this->identity('source');
        $audit = new AuditContextDTO(idempotencyKey: 'policy-loss');
        match ($mutation) {
            'assignExact' => $engine->assignExact(new AssignExactCommand($source, 'new', null, $audit)),
            'assignGenerated' => $engine->assignGenerated(new AssignGeneratedCommand($source, 'new', null, $audit)),
            'changeExact' => $engine->changeExact(new ChangeExactCommand($source, 'new', 1, $audit)),
            'addAlias' => $engine->addAlias(new AddAliasCommand($source, 'new', 1, $audit)),
            'adoptCurrent' => $engine->adoptCurrent(new AdoptCurrentCommand($source, 'new', null, null, $audit)),
            'transition' => $engine->transitionScope(new TransitionScopeCommand(
                $source,
                $this->scope('policy-loss-target'),
                ScopeTransitionModeEnum::Move,
                new ScopeTransitionClaimIntentDTO(ClaimIntentModeEnum::Exact, 'new'),
                1,
                $audit,
            )),
            'transfer' => $engine->atomicTransfer(new AtomicTransferCommand(
                $source,
                $this->identity('target'),
                'old',
                new TransferReplacementIntentDTO(ClaimIntentModeEnum::Exact, 'new'),
                1,
                2,
                $audit,
            )),
            default => throw new RuntimeException("Unknown mutation: $mutation."),
        };
    }

    /** Makes the mutation's own connection the victim of a real deadlock and swallows the error. */
    private function loseTransactionToDeadlock(): void
    {
        $worker = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Integration/Persistence/Transactions/PdoRollbackDeadlockWorker.php', $this->table],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
        );
        self::assertIsResource($worker);
        $completed = false;
        try {
            self::assertSame('LOCKED', $this->readWorkerLine($pipes[1]));
            self::assertSame(1, $this->pdo->exec("UPDATE $this->table SET marker=7 WHERE id=1"));
            self::assertSame(6, fwrite($pipes[0], "CROSS\n"));
            self::assertSame('CROSSING', $this->readWorkerLine($pipes[1]));
            $driverCode = null;
            try {
                $this->pdo->exec("UPDATE $this->table SET marker=7 WHERE id=2");
            } catch (PDOException $exception) {
                $driverCode = $exception->errorInfo[1] ?? null;
            }
            self::assertSame(1213, $driverCode, 'Expected InnoDB to choose the lifecycle transaction as the deadlock victim.');
            self::assertSame('WON', $this->readWorkerLine($pipes[1]));
            self::assertSame(7, fwrite($pipes[0], "FINISH\n"));
            self::assertSame('DONE', $this->readWorkerLine($pipes[1]));
            $completed = true;
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            if (! $completed) {
                proc_terminate($worker, 9);
            }
            $exitCode = proc_close($worker);
        }
        self::assertSame(0, $exitCode);
    }

    /** @param resource $pipe */
    private function readWorkerLine($pipe): string
    {
        $read = [$pipe];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 10), 'Timed out waiting for the deadlock worker.');
        $line = fgets($pipe);
        self::assertIsString($line, 'The deadlock worker closed its output early.');

        return trim($line);
    }

    /** @return array<string, array<mixed>> Every committed package row, as seen by an independent connection. */
    private function slugRows(): array
    {
        $rows = [];
        foreach (self::SLUG_TABLES as $table) {
            $statement = $this->observer->query("SELECT * FROM $table ORDER BY 1, 2, 3");
            self::assertNotFalse($statement);
            $rows[$table] = $statement->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }

    private function marker(PDO $pdo, int $id): int
    {
        $statement = $pdo->query("SELECT marker FROM $this->table WHERE id=$id");
        self::assertNotFalse($statement);
        $value = $statement->fetchColumn();
        self::assertNotFalse($value);
        self::assertTrue($statement->closeCursor());

        return (int) $value;
    }

    /** @param Closure(): bool $decision */
    private function policy(Closure $decision): ReservedSlugPolicyInterface
    {
        return new readonly class ($decision) implements ReservedSlugPolicyInterface {
            /** @param Closure(): bool $decision */
            public function __construct(private Closure $decision) {}

            public function isReserved(SlugScope $scope, Slug $slug): bool
            {
                return ($this->decision)();
            }
        };
    }

    private function engine(ReservedSlugPolicyInterface $policy): SlugEngine
    {
        return SlugEngineFactory::create($this->pdo, SlugProfileRegistryFactory::createBuiltIn(), $policy, $this->clock());
    }

    private function scope(string $namespace): ScopeProfileRequestDTO
    {
        return new ScopeProfileRequestDTO(new SlugScope($namespace, null, null), new SlugProfileKey('ascii-v1'));
    }

    private function identity(string $entityKey): BindingIdentityDTO
    {
        return new BindingIdentityDTO($this->scope('policy-loss'), new EntityReference('product', $entityKey));
    }
}
