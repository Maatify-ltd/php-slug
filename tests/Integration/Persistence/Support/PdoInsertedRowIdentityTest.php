<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Integration\Persistence\Support;

use Maatify\Slug\Canonicalization\Service\SlugProfileRegistry;
use Maatify\Slug\Canonicalization\ValueObject\SlugProfileKey;
use Maatify\Slug\Facade\SlugEngine;
use Maatify\Slug\Factory\SlugEngineFactory;
use Maatify\Slug\Lifecycle\Command\AssignExactCommand;
use Maatify\Slug\Lifecycle\DTO\AuditContextDTO;
use Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO;
use Maatify\Slug\Lifecycle\Exception\SlugPersistenceInvariantException;
use Maatify\Slug\Lifecycle\ValueObject\EntityReference;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;
use Maatify\Slug\Tests\Integration\Schema\MySqlIntegrationTestCase;
use Maatify\Slug\Tests\Unit\Allocation\TestReservedSlugPolicy;
use Maatify\Slug\Tests\Unit\Allocation\TestSlugProfile;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies that lifecycle inserts accept only the identity of the row they inserted.
 *
 * After a warm-up mutation, the connection reports the identity of an existing row
 * for one selected insert, so the real server executes every lifecycle statement.
 */
final class PdoInsertedRowIdentityTest extends MySqlIntegrationTestCase
{
    /** @return iterable<string, array{0: string, 1: bool, 2: int, 3: string}> */
    public static function inserts(): iterable
    {
        yield 'operation reservation' => ['maa_slug_operations', true, 1, 'Operation insert did not return a valid id.'];
        yield 'registry claim' => ['maa_slug_registry', false, 1, 'Registry claim insert did not return a valid id.'];
        yield 'history append' => ['maa_slug_history', false, 2, 'History append did not return a valid id.'];
    }

    #[DataProvider('inserts')]
    public function testRejectsTheIdentityOfAnExistingRow(string $table, bool $withOperationKey, int $insert, string $failure): void
    {
        $pdo = $this->identityConnection();
        $engine = $this->engine($pdo);
        $scope = new ScopeProfileRequestDTO(new SlugScope('identity-scope', null, null), new SlugProfileKey('ascii-v1'));
        $engine->assignExact(new AssignExactCommand(
            new BindingIdentityDTO($scope, new EntityReference('article', 'existing')),
            'existing',
            null,
            new AuditContextDTO(idempotencyKey: 'existing-operation'),
        ));
        $foreign = $this->firstId($pdo, $table);
        $before = $this->rowCounts($pdo);

        $pdo->replaceIdentity($insert, (string) $foreign);
        try {
            $engine->assignExact(new AssignExactCommand(
                new BindingIdentityDTO($scope, new EntityReference('article', 'new')),
                'new',
                null,
                new AuditContextDTO(idempotencyKey: $withOperationKey ? 'new-operation' : null),
            ));
            self::fail('The insert must reject the identity of an existing row.');
        } catch (SlugPersistenceInvariantException $exception) {
            self::assertSame($failure, $exception->getMessage());
        } finally {
            $pdo->replaceIdentity(0, '');
        }

        self::assertFalse($pdo->inTransaction());
        self::assertSame($before, $this->rowCounts($pdo));
    }

    /** @return iterable<string, array{0: string, 1: bool, 2: string}> */
    public static function refusedInserts(): iterable
    {
        yield 'operation reservation' => ['maa_slug_operations', true, 'Operation insert was not executed.'];
        yield 'registry claim' => ['maa_slug_registry', false, 'Registry claim insert was not executed.'];
        yield 'history append' => ['maa_slug_history', false, 'History append was not executed.'];
    }

    #[DataProvider('refusedInserts')]
    public function testRejectsAnInsertThatReportsFailureWithoutAnException(string $table, bool $withOperationKey, string $failure): void
    {
        $pdo = $this->identityConnection();
        $engine = $this->engine($pdo);
        $scope = new ScopeProfileRequestDTO(new SlugScope('identity-scope', null, null), new SlugProfileKey('ascii-v1'));
        $engine->assignExact(new AssignExactCommand(
            new BindingIdentityDTO($scope, new EntityReference('article', 'existing')),
            'existing',
            null,
            new AuditContextDTO(idempotencyKey: 'existing-operation'),
        ));
        $before = $this->rowCounts($pdo);

        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RefusedInsertStatement::class, [$table]]);
        try {
            $engine->assignExact(new AssignExactCommand(
                new BindingIdentityDTO($scope, new EntityReference('article', 'new')),
                'new',
                null,
                new AuditContextDTO(idempotencyKey: $withOperationKey ? 'new-operation' : null),
            ));
            self::fail('The insert must be rejected when execution reports failure.');
        } catch (SlugPersistenceInvariantException $exception) {
            self::assertSame($failure, $exception->getMessage());
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }

        self::assertFalse($pdo->inTransaction());
        self::assertSame($before, $this->rowCounts($pdo));
    }

    private function engine(PDO $pdo): SlugEngine
    {
        $profiles = new SlugProfileRegistry();
        $profiles->register(new TestSlugProfile());

        return SlugEngineFactory::create($pdo, $profiles, new TestReservedSlugPolicy(), $this->clock());
    }

    private function firstId(PDO $pdo, string $table): int
    {
        $statement = $pdo->query('SELECT MIN(id) FROM ' . $table);
        self::assertNotFalse($statement);
        $id = filter_var($statement->fetchColumn(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        self::assertIsInt($id, $table . ' must contain a row from the warm-up mutation.');

        return $id;
    }

    /** @return array<string, int> */
    private function rowCounts(PDO $pdo): array
    {
        $counts = [];
        foreach (['maa_slug_bindings', 'maa_slug_registry', 'maa_slug_history', 'maa_slug_operations', 'maa_slug_operation_bindings'] as $table) {
            $statement = $pdo->query('SELECT COUNT(*) FROM ' . $table);
            self::assertNotFalse($statement);
            $counts[$table] = (int) $statement->fetchColumn();
        }

        return $counts;
    }

    private function identityConnection(): InsertedRowIdentityPdo
    {
        $configuration = $this->testConfiguration();
        $pdo = new InsertedRowIdentityPdo(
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

        return $pdo;
    }
}

/** Real PDO connection that can report a replacement identity for one selected insert. */
final class InsertedRowIdentityPdo extends PDO
{
    private int $remaining = 0;

    private string $identity = '';

    /** Reports the identity for the given later `lastInsertId()` call; 0 disables replacement. */
    public function replaceIdentity(int $call, string $identity): void
    {
        $this->remaining = $call;
        $this->identity = $identity;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        if ($this->remaining > 0 && --$this->remaining === 0) {
            return $this->identity;
        }

        return parent::lastInsertId($name);
    }
}

/** Real PDO statement that reports failure instead of inserting into one selected table. */
final class RefusedInsertStatement extends PDOStatement
{
    protected function __construct(private string $table) {}

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        if (str_starts_with($this->queryString, 'INSERT INTO ' . $this->table . ' ')) {
            return false;
        }

        return parent::execute($params);
    }
}
