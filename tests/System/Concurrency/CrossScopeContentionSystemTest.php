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
use Maatify\Slug\Lifecycle\DTO\AuditContextDTO;
use Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeTransitionClaimIntentDTO;
use Maatify\Slug\Lifecycle\Enum\ClaimIntentModeEnum;
use Maatify\Slug\Lifecycle\Enum\ScopeTransitionModeEnum;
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

    private function mutate(SlugEngine $engine, string $scope, string $operation, string $tag, ?string $key): void
    {
        $audit = new AuditContextDTO(idempotencyKey: $key);
        match ($operation) {
            'assign first' => $engine->assignExact(new AssignExactCommand($this->identity($scope, "a-$tag"), "a-$tag", null, $audit)),
            'assign last' => $engine->assignExact(new AssignExactCommand($this->identity($scope, "z-$tag"), "z-$tag", null, $audit)),
            'change' => $engine->changeExact(new ChangeExactCommand($this->identity($scope, 'm1'), "c-$tag", 1, $audit)),
            'adopt' => $engine->adoptCurrent(new AdoptCurrentCommand($this->identity($scope, "d-$tag"), "d-$tag", null, null, $audit)),
            'transition' => $engine->transitionScope(new TransitionScopeCommand(
                $this->identity($scope, 'm1'),
                $this->scope("$scope-target"),
                ScopeTransitionModeEnum::Move,
                new ScopeTransitionClaimIntentDTO(ClaimIntentModeEnum::Exact, "t-$tag"),
                1,
                $audit,
            )),
            'replay' => self::assertTrue($engine->assignExact(new AssignExactCommand($this->identity($scope, 'm1'), 'm1', null, new AuditContextDTO(idempotencyKey: 'seed')))->replayed),
            default => self::fail("Unknown operation $operation."),
        };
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
