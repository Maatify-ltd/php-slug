<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Integration\Persistence\Support;

use Maatify\Slug\Canonicalization\Exception\SlugRuntimeCompatibilityException;
use Maatify\Slug\Canonicalization\Factory\SlugProfileRegistryFactory;
use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Canonicalization\ValueObject\SlugProfileKey;
use Maatify\Slug\Facade\SlugEngine;
use Maatify\Slug\Factory\SlugEngineFactory;
use Maatify\Slug\Lifecycle\Command\AssignExactCommand;
use Maatify\Slug\Lifecycle\Contract\ReservedSlugPolicyInterface;
use Maatify\Slug\Lifecycle\DTO\AuditContextDTO;
use Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO;
use Maatify\Slug\Lifecycle\Exception\SlugTransactionParticipationException;
use Maatify\Slug\Lifecycle\ValueObject\EntityReference;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Verifies what the first mutation leaves behind and reports when its write probe fails on a real server. */
final class PdoCapabilityProbeFailureTest extends MySqlIntegrationTestCase
{
    /** @var list<CapabilityFaultPdo> */
    private array $faultConnections = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo->exec('DROP TABLE IF EXISTS capability_deadlock_ballast');
        $this->pdo->exec('CREATE TABLE capability_deadlock_ballast (id INT PRIMARY KEY) ENGINE=InnoDB');
    }

    protected function tearDown(): void
    {
        // A failed assertion must not leave a transaction that blocks the schema cleanup.
        foreach ([...$this->faultConnections, $this->pdo] as $pdo) {
            if ($pdo instanceof CapabilityFaultPdo) {
                $pdo->failingCommand = null;
            }
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $this->pdo->exec('DROP TABLE IF EXISTS capability_deadlock_ballast');
        parent::tearDown();
    }

    public function testAnAcceptedHostProbeInsertCannotBeCommitted(): void
    {
        $pdo = $this->faultConnection();
        $pdo->acceptDuplicate = true;
        $before = $this->projection();
        $pdo->beginTransaction();
        $pdo->exec('INSERT INTO capability_deadlock_ballast (id) VALUES (1)');

        try {
            $this->assign($pdo);
            self::fail('An accepted duplicate must be reported.');
        } catch (SlugRuntimeCompatibilityException $exception) {
            self::assertSame('Package unique-key evidence is unavailable.', $exception->getMessage());
        }

        self::assertSame(1, $pdo->acceptedInserts, 'The fault must write a real row.');
        self::assertTrue($pdo->inTransaction());
        $pdo->commit();
        self::assertSame($before, $this->projection());
        self::assertSame(1, $this->rowCount('capability_deadlock_ballast'), 'The earlier Host write must be committed.');
        self::assertSame(0, $this->rowCount('maa_slug_scopes'));

        $pdo->acceptDuplicate = false;
        $pdo->beginTransaction();
        $this->assign($pdo);
        $pdo->commit();
        self::assertSame(1, $this->rowCount('maa_slug_bindings'));
    }

    #[DataProvider('cleanupOutcomes')]
    public function testAProbeThatWritesAndThenThrowsCannotBeCommitted(bool $cleanupFails): void
    {
        $pdo = $this->faultConnection();
        $pdo->acceptDuplicate = true;
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ThrowingProbeStatement::class, []]);
        if ($cleanupFails) {
            $pdo->failingCommand = 'ROLLBACK TO SAVEPOINT maa_slug_cap_duplicate_';
        }
        $before = $this->projection();
        $pdo->beginTransaction();
        $pdo->exec('INSERT INTO capability_deadlock_ballast (id) VALUES (1)');
        $failure = null;
        try {
            $this->assign($pdo);
        } catch (RuntimeException $exception) {
            $failure = $exception;
        }

        self::assertSame(1, $pdo->acceptedInserts, 'The fault must write a real row.');
        self::assertTrue($pdo->inTransaction());
        if ($cleanupFails) {
            self::assertInstanceOf(SlugTransactionParticipationException::class, $failure);
            $failure = $failure->getPrevious();
            $pdo->rollBack();
        } else {
            $pdo->commit();
        }
        self::assertInstanceOf(RuntimeException::class, $failure);
        self::assertSame('Injected after the write.', $failure->getMessage());
        self::assertSame($before, $this->projection());
        self::assertSame($cleanupFails ? 0 : 1, $this->rowCount('capability_deadlock_ballast'));
    }

    /** @return iterable<string, array{bool}> */
    public static function cleanupOutcomes(): iterable
    {
        yield 'confirmed cleanup' => [false];
        yield 'unconfirmed cleanup' => [true];
    }

    public function testAnUnconfirmedHostProbeCleanupIsReported(): void
    {
        $pdo = $this->faultConnection();
        $pdo->acceptDuplicate = true;
        $pdo->failingCommand = 'ROLLBACK TO SAVEPOINT maa_slug_cap_duplicate_';
        $pdo->beginTransaction();
        try {
            $this->assign($pdo);
            self::fail('An unconfirmed cleanup must be reported.');
        } catch (SlugTransactionParticipationException $exception) {
            self::assertSame('Unable to confirm rollback of the schema capability probe.', $exception->getMessage());
            self::assertInstanceOf(SlugRuntimeCompatibilityException::class, $exception->getPrevious());
        }
        self::assertTrue($pdo->inTransaction());
        $pdo->rollBack();
    }

    public function testAnUnconfirmedHostCleanupKeepsTheLockTimeoutAsPrevious(): void
    {
        $this->pdo->beginTransaction();
        $marker = $this->pdo->query('SELECT id FROM maa_slug_registry_lock_keys FOR UPDATE');
        self::assertNotFalse($marker);
        self::assertNotSame([], $marker->fetchAll());
        $pdo = $this->faultConnection();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $pdo->failingCommand = 'RELEASE SAVEPOINT maa_slug_cap_duplicate_';
        $pdo->beginTransaction();
        try {
            $this->assign($pdo);
            self::fail('An unconfirmed cleanup must be reported.');
        } catch (SlugTransactionParticipationException $exception) {
            self::assertSame(1205, self::driverCode($exception->getPrevious()));
        } finally {
            $pdo->rollBack();
            $this->pdo->rollBack();
        }
    }

    #[DataProvider('deadlocks')]
    public function testADeadlockKeepsItsOriginalException(bool $host, bool $rollbackFails): void
    {
        $pdo = $this->faultConnection();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');
        if ($rollbackFails) {
            $pdo->failingCommand = 'ROLLBACK AND NO CHAIN NO RELEASE';
            $pdo->failOnlyAfterProbe = true;
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/CapabilityDeadlockWorker.php', $host ? 'host' : 'package'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            dirname(__DIR__, 4),
        );
        self::assertIsResource($process);
        self::assertSame("READY\n", fgets($pipes[1]));

        if ($host) {
            $pdo->beginTransaction();
            $pdo->exec('INSERT INTO capability_deadlock_ballast (id) VALUES (1)');
        }
        $failure = null;
        try {
            $this->assign($pdo);
        } catch (PDOException|SlugTransactionParticipationException $exception) {
            $failure = $exception;
        }
        self::assertSame("DONE\n", fgets($pipes[1]));
        array_map(fclose(...), $pipes);
        self::assertSame(0, proc_close($process));

        self::assertNotNull($failure);
        if ($rollbackFails) {
            self::assertInstanceOf(SlugTransactionParticipationException::class, $failure);
            self::assertSame('Unable to confirm rollback of the schema capability probe.', $failure->getMessage());
            $failure = $failure->getPrevious();
        }
        self::assertInstanceOf(PDOException::class, $failure);
        self::assertSame(1213, self::driverCode($failure));
        self::assertSame(1, $pdo->probeInserts, 'The package must not retry the probe.');

        $pdo->failingCommand = null;
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        self::assertSame(0, $this->rowCount('capability_deadlock_ballast'), 'The server ended the whole transaction.');
        self::assertSame(0, $this->rowCount('maa_slug_scopes'));

        $this->assign($pdo);
        self::assertSame(1, $this->rowCount('maa_slug_bindings'));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function deadlocks(): iterable
    {
        yield 'Host transaction' => [true, false];
        yield 'package transaction' => [false, false];
        yield 'package transaction with an unconfirmed rollback' => [false, true];
    }

    private function assign(PDO $pdo): void
    {
        $this->engine($pdo)->assignExact(new AssignExactCommand(
            new BindingIdentityDTO(
                new ScopeProfileRequestDTO(new SlugScope('probe-failure', null, null), new SlugProfileKey('ascii-v1')),
                new EntityReference('product', '1'),
            ),
            'product',
            null,
            new AuditContextDTO(),
        ));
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

    /** @return list<mixed> */
    private function projection(): array
    {
        $statement = $this->pdo->query('SELECT * FROM maa_slug_registry_lock_keys ORDER BY id');
        self::assertNotFalse($statement);

        return array_values($statement->fetchAll(PDO::FETCH_ASSOC));
    }

    private function rowCount(string $table): int
    {
        $statement = $this->pdo->query("SELECT COUNT(*) FROM $table");
        self::assertNotFalse($statement);

        return (int) $statement->fetchColumn();
    }

    private static function driverCode(mixed $exception): ?int
    {
        $code = $exception instanceof PDOException ? ($exception->errorInfo[1] ?? null) : null;

        return is_int($code) ? $code : null;
    }

    private function faultConnection(): CapabilityFaultPdo
    {
        $configuration = $this->testConfiguration();
        $pdo = new CapabilityFaultPdo(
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
        $this->faultConnections[] = $pdo;

        return $pdo;
    }
}

/** Executes the Host probe insert on the server and then fails as an interceptor would. */
final class ThrowingProbeStatement extends PDOStatement
{
    protected function __construct() {}

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $executed = parent::execute($params);
        if (str_starts_with($this->queryString, 'INSERT INTO maa_slug_registry_lock_keys (id,')) {
            throw new RuntimeException('Injected after the write.');
        }

        return $executed;
    }
}

/** Real PDO connection that can store the Host probe row or fail one cleanup command. */
final class CapabilityFaultPdo extends PDO
{
    public bool $acceptDuplicate = false;
    public int $acceptedInserts = 0;
    public int $probeInserts = 0;
    public ?string $failingCommand = null;
    public bool $failOnlyAfterProbe = false;

    /** @param array<array-key, mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (str_starts_with($query, 'INSERT INTO maa_slug_registry_lock_keys (id,')) {
            $this->probeInserts++;
            if ($this->acceptDuplicate) {
                // Keep the server's insert but give the row a free identity, as an incompatible trigger could.
                $query = str_replace("(:id, 0, 0, 0, 2, '')", "(:id + 1000000, 0, 0, 0, 2, 'accepted')", $query);
                $this->acceptedInserts++;
            }
        } elseif (str_starts_with($query, 'INSERT INTO maa_slug_bindings') && str_contains($query, "'capability'")) {
            $this->probeInserts++;
        }

        return parent::prepare($query, $options);
    }

    public function exec(string $statement): int|false
    {
        if (
            $this->failingCommand !== null
            && str_starts_with($statement, $this->failingCommand)
            && (! $this->failOnlyAfterProbe || $this->probeInserts > 0)
        ) {
            throw new PDOException('Injected cleanup failure.');
        }

        return parent::exec($statement);
    }
}
